<?php

namespace Plugin\Komoju42\Service;

use Doctrine\ORM\EntityManagerInterface;
use Eccube\Entity\Master\OrderStatus;
use Eccube\Service\PurchaseFlow\Processor\PointProcessor;
use Eccube\Service\PurchaseFlow\Processor\StockReduceProcessor;
use Eccube\Service\PurchaseFlow\PurchaseContext;
use Eccube\Service\PurchaseFlow\PurchaseFlow;
use Plugin\Komoju42\Entity\KomojuOrder;

/**
 * Releases the stock and points that KomojuPayment::apply() reserves for a
 * 決済処理中 order, once KOMOJU shows that nothing on the session can still be paid.
 * Shared by the customer return/status pages and the admin order page.
 */
class PendingReservationService
{
    use PaymentAttemptTransitionTrait;

    /** Payment states that can never move money again. */
    const DEAD_PAYMENT_STATUSES = ['failed', 'cancelled', 'expired'];

    protected $entityManager;
    /** @var \Closure(): PurchaseFlow */
    private $shoppingPurchaseFlowFactory;
    protected $point_processor;
    protected $stock_reduce_processor;
    protected $log_service;
    protected $config_service;
    protected $client_factory;

    public function __construct(
        EntityManagerInterface $entityManager,
        \Closure $shoppingPurchaseFlowFactory,
        PointProcessor $pointProcessor,
        StockReduceProcessor $stockReduceProcessor,
        LogService $logService,
        ConfigService $configService,
        KomojuClientFactory $clientFactory
    ){
        $this->entityManager = $entityManager;
        $this->shoppingPurchaseFlowFactory = $shoppingPurchaseFlowFactory;
        $this->point_processor = $pointProcessor;
        $this->stock_reduce_processor = $stockReduceProcessor;
        $this->log_service = $logService;
        $this->config_service = $configService;
        $this->client_factory = $clientFactory;
    }

    /** Authoritative session state from KOMOJU, using the order's shop credentials. */
    public function sessionFor($Order, string $sessionId): array
    {
        $config = $this->config_service->getConfigData($Order);
        return $this->fetchSession($this->client_factory->create($config['secret_key']), $sessionId);
    }

    /** Fetch a session, throwing unless KOMOJU returned this exact session. */
    public function fetchSession($komojuClient, string $sessionId): array
    {
        $session = $komojuClient->getSession($sessionId);
        if ($komojuClient->getStatusCode() != 200 || !is_array($session)
            || (isset($session['id']) && $session['id'] !== $sessionId)) {
            throw new \RuntimeException('KOMOJU session lookup failed: code=' . $komojuClient->getStatusCode());
        }
        return $session;
    }

    /**
     * True when nothing can still move money on this payment: it is absent, or in
     * a terminal dead status. 'pending' (including mid-3DS or a wallet app the
     * customer hasn't confirmed yet) is deliberately NOT dead. An explicit cancel
     * request may close its session, but the reservation must remain held until
     * the payment can no longer succeed.
     */
    public function paymentDeadOrAbsent(array $session): bool
    {
        if (!array_key_exists('payment', $session)) {
            return false;
        }
        $payment = $session['payment'];
        return $payment === null
            || (is_array($payment) && in_array($payment['status'] ?? null, self::DEAD_PAYMENT_STATUSES, true));
    }

    /**
     * True when nothing on this session can still take money: the session is
     * closed (cancelled, completed, or expired) and its payment is absent or dead.
     * KOMOJU only ever replaces a session payment, so a null payment means none exists.
     */
    public function isReleasable(array $session): bool
    {
        $status = $session['status'] ?? null;
        $closed = in_array($status, ['cancelled', 'completed'], true)
            || ($status === 'pending' && ($session['expired'] ?? false) === true);
        return $closed && $this->paymentDeadOrAbsent($session);
    }

    /**
     * Ask KOMOJU to close the session, which also queues cancellation of any
     * payment on it. Returns the closed session, or null if not confirmed.
     */
    public function closeSession($komojuClient, string $sessionId, int $orderId): ?array
    {
        try {
            $closed = $komojuClient->cancelSession($sessionId);
        } catch (\Throwable $e) {
            log_error($e);
            $closed = null;
        }
        if ($komojuClient->getStatusCode() != 200 || !is_array($closed) || ($closed['status'] ?? null) !== 'cancelled') {
            // Usually the session completed or closed meanwhile; the status check decides.
            $this->log_service->writeLog("cancelSession", $orderId, "session cancel not confirmed: code=" . $komojuClient->getStatusCode());
            return null;
        }
        return $closed;
    }

    /**
     * Customer-side release: undo the whole purchase flow apply() prepared and
     * reopen the order for checkout. Must run in the customer's session, because
     * the shopping flow validates the order against the current cart.
     */
    public function reopenForCheckout(KomojuOrder $attempt, $Order): bool
    {
        return $this->release($attempt, $Order, OrderStatus::PROCESSING, function () use ($Order) {
            // Some shopping validators require a customer session even during construction.
            ($this->shoppingPurchaseFlowFactory)()->rollback($Order, new PurchaseContext());
        });
    }

    /**
     * Shop-side release (no customer cart): restore stock and points and cancel
     * the order, as WebhookService::cancelOrder() does for terminal payments.
     */
    public function cancel(KomojuOrder $attempt, $Order): bool
    {
        return $this->release($attempt, $Order, OrderStatus::CANCEL, function () use ($Order) {
            $context = new PurchaseContext();
            $this->point_processor->rollback($Order, $context);
            $this->stock_reduce_processor->rollback($Order, $context);
        });
    }

    /**
     * Restore the reservation of a 決済処理中 order exactly once. Marking the
     * attempt cancelled makes late webhooks for it inert. Callers must first
     * establish isReleasable() for this attempt's session.
     */
    private function release(KomojuOrder $attempt, $Order, int $targetStatusId, callable $restore): bool
    {
        return $this->transactional(function () use ($attempt, $Order, $targetStatusId, $restore) {
            $this->entityManager->lock($Order, \Doctrine\DBAL\LockMode::PESSIMISTIC_WRITE);
            $this->entityManager->lock($attempt, \Doctrine\DBAL\LockMode::PESSIMISTIC_WRITE);
            $this->entityManager->refresh($Order);
            $this->entityManager->refresh($attempt);
            if (!$this->isOpen($attempt, $Order) || !$this->claimCancellation($attempt)) {
                return false;
            }
            $restore();
            $Order->setOrderStatus($this->entityManager->find(OrderStatus::class, $targetStatusId));
            $this->entityManager->persist($attempt);
            $this->entityManager->flush();
            return true;
        });
    }

    /**
     * Release reservations of 決済処理中 orders whose KOMOJU session can no longer
     * take money, for customers who never come back. Only observes KOMOJU: it never
     * closes a session, so a customer still paying is never interrupted. One lookup
     * failing does not stop the run; each record is visited at most once per run.
     *
     * @return array{checked: int, released: int, failed: int}
     */
    public function reconcileOpen(\DateTimeInterface $createdBefore, int $batchSize, int $max): array
    {
        $result = ['checked' => 0, 'released' => 0, 'failed' => 0];
        $afterId = 0;
        while ($result['checked'] < $max) {
            $batch = $this->entityManager->getRepository(KomojuOrder::class)
                ->findOpenPendingAttempts($afterId, min($batchSize, $max - $result['checked']), $createdBefore);
            if (empty($batch)) {
                break;
            }
            foreach ($batch as $attempt) {
                $afterId = (int) $attempt->getId();
                $result['checked']++;
                $Order = $attempt->getOrder();
                try {
                    if (!$this->isOpen($attempt, $Order)) {
                        continue;
                    }
                    $session = $this->sessionFor($Order, (string) $attempt->getKomojuSessionId());
                    if ($this->isReleasable($session) && $this->cancel($attempt, $Order)) {
                        $result['released']++;
                        $this->log_service->writeLog("reconcile", $Order->getId(), "payment not completed; released by reconciliation: stock and points restored (session_id=" . $attempt->getKomojuSessionId() . ")", true);
                    }
                } catch (\Throwable $e) {
                    $result['failed']++;
                    log_error($e);
                    $this->log_service->writeLog("reconcile", $Order->getId(), "failed: " . $e->getMessage());
                    // A failed transaction clears the EntityManager; reload from the cursor.
                    continue 2;
                }
            }
        }
        return $result;
    }

    /** The order is still 決済処理中 and this unsettled KOMOJU attempt holds its reservation. */
    public function isOpen(KomojuOrder $attempt, $Order): bool
    {
        return $Order->getOrderStatus()->getId() == OrderStatus::PENDING
            && !empty($attempt->getKomojuSessionId())
            && !$attempt->getCanceledAt() && !$attempt->isCaptured()
            && $this->isCurrentAttempt($attempt, $Order);
    }

    private function isCurrentAttempt(KomojuOrder $attempt, $Order): bool
    {
        $current = $this->entityManager->getRepository(KomojuOrder::class)
            ->findOneBy(['Order' => $Order], ['id' => 'DESC']);
        if ($current === $attempt) {
            return true;
        }
        return $current && $current->getId() && $current->getId() === $attempt->getId();
    }
}
