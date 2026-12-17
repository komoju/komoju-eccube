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
        return $this->fetchSession($this->sessionClient($Order), $sessionId);
    }

    private function sessionClient($Order)
    {
        $config = $this->config_service->getConfigData($Order);
        return $this->client_factory->create($config['secret_key']);
    }

    /** Fetch a session, throwing unless KOMOJU returned this exact session. */
    public function fetchSession($komojuClient, string $sessionId, ?int $timeoutMs = null): array
    {
        $session = $komojuClient->getSession($sessionId, $timeoutMs);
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
     * @return array|null Null if another worker already owns the sweep.
     */
    public function reconcileOpen(\DateTimeInterface $createdBefore, int $batchSize, int $max, int $maxRuntime = 50): ?array
    {
        $deadline = $this->now() + $maxRuntime;
        $state = new ReconciliationState($this->entityManager->getConnection());
        if (!$state->acquire()) {
            return null;
        }
        try {
            return $this->runSweep($state, $createdBefore, $batchSize, $max, $deadline);
        } finally {
            $state->release();
        }
    }

    protected function now(): float
    {
        return hrtime(true) / 1e9;
    }

    private function runSweep(ReconciliationState $state, \DateTimeInterface $createdBefore, int $batchSize, int $max, float $deadline): array
    {
        [$cursor, $upperId] = $state->load();
        $repo = $this->entityManager->getRepository(KomojuOrder::class);
        $result = ['checked' => 0, 'released' => 0, 'failed' => 0, 'held' => 0, 'expired_pending' => 0, 'skipped' => 0];
        do {
            $size = min($batchSize, $max - $result['checked']);
            // One lookahead distinguishes an exact-limit finish from a backlog.
            $batch = $repo->findOpenPendingAttempts($cursor, $upperId, $size + 1, $createdBefore);
            $visited = 0;
            foreach ($batch as $attempt) {
                if ($visited === $size || $deadline - $this->now() < 0.001) {
                    break;
                }
                try {
                    $outcome = $this->checkAttempt($attempt, $deadline);
                    if ($outcome === null) {
                        break;
                    }
                } catch (\Throwable $e) {
                    $outcome = 'failed';
                    log_error($e);
                    $this->log_service->writeLog('reconcile', $attempt->getOrder()->getId(), 'failed: ' . $e->getMessage());
                }
                $cursor = (int) $attempt->getId();
                ++$visited;
                ++$result['checked'];
                ++$result[$outcome];
                // Reload detached attempts after a rollback, not after every HTTP error.
                if ($outcome === 'failed' && !$this->entityManager->contains($attempt)) {
                    break;
                }
            }
            $more = $visited < count($batch);
            $state->checkpoint($more ? $cursor : 0, $more ? $upperId : 0);
        } while ($more && $result['checked'] < $max && $deadline - $this->now() >= 0.001);

        $result['held'] += $result['expired_pending'];
        $result['cursor'] = $more ? $cursor : 0;
        $result['upper_id'] = $upperId;
        $result['stop_reason'] = !$more ? 'complete' : ($result['checked'] >= $max ? 'limit' : 'runtime');
        return $result;
    }

    /** Null means the budget expired during preparation: do not checkpoint this attempt. */
    private function checkAttempt(KomojuOrder $attempt, float $deadline): ?string
    {
        $Order = $attempt->getOrder();
        if (!$this->isOpen($attempt, $Order)) {
            return 'skipped';
        }
        $client = $this->sessionClient($Order);
        $remainingMs = (int) (($deadline - $this->now()) * 1000);
        if ($remainingMs < 1) {
            return null;
        }
        $session = $this->fetchSession($client, (string) $attempt->getKomojuSessionId(), $remainingMs);
        if (!$this->isReleasable($session)) {
            return ($session['expired'] ?? false) === true && ($session['payment']['status'] ?? null) === 'pending'
                ? 'expired_pending' : 'held';
        }
        if (!$this->cancel($attempt, $Order)) {
            return 'skipped';
        }
        $this->log_service->writeLog('reconcile', $Order->getId(), 'payment not completed; released by reconciliation: stock and points restored (session_id=' . $attempt->getKomojuSessionId() . ')', true);
        return 'released';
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
