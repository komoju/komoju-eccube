<?php

namespace Plugin\Komoju42\Service;

use Doctrine\ORM\EntityManagerInterface;
use Plugin\Komoju42\Entity\KomojuLog;
use Plugin\Komoju42\Entity\KomojuOrder;
use Eccube\Entity\Master\OrderStatus;
use Eccube\Service\OrderStateMachine;
use Eccube\Service\MailService;
use Eccube\Service\PurchaseFlow\Processor\PointProcessor;
use Eccube\Service\PurchaseFlow\Processor\StockReduceProcessor;
use Eccube\Service\PurchaseFlow\PurchaseContext;
use Eccube\Entity\Order;
class WebhookService{
    use PaymentAttemptTransitionTrait;

    protected $entityManager;
    protected $log_service;
    protected $komoju_order_repo;
    protected $order_state_machine;
    protected $purchase_flow;
    protected $point_processor;
    protected $stock_reduce_processor;
    protected $mailService;
    protected $reservations;
    protected $mailExService;


    public function __construct(
        EntityManagerInterface $entityManager,
        OrderStateMachine $orderStateMachine,
        LogService $logService,
        \Eccube\Service\PurchaseFlow\PurchaseFlow $shoppingPurchaseFlow,
        PointProcessor $pointProcessor,
        StockReduceProcessor $stockReduceProcessor,
        MailService $mailService,
        PendingReservationService $pendingReservationService,
        MailExService $mailExService
    ){
        $this->entityManager = $entityManager;
        $this->komoju_order_repo = $this->entityManager->getRepository(KomojuOrder::class);
        $this->log_service = $logService;
        $this->order_state_machine = $orderStateMachine;
        $this->purchase_flow = $shoppingPurchaseFlow;
        $this->point_processor = $pointProcessor;
        $this->stock_reduce_processor = $stockReduceProcessor;
        $this->mailService = $mailService;
        $this->reservations = $pendingReservationService;
        $this->mailExService = $mailExService;
    }

    private function commitPurchaseFlow($order){
        $this->purchase_flow->commit(
            $order,
            new \Eccube\Service\PurchaseFlow\PurchaseContext()
        );
    }
    private function rejectAttempt($tag, $orderId, $reason){
        $this->log_service->writeLog("webhook[$tag]", $orderId, "rejected: $reason mismatch");
        return false;
    }

    /**
     * $sessionRetry admits a payment other than the bound one when the event names
     * this attempt's session: KOMOJU accepts a new payment on the same session after
     * an earlier one failed or was cancelled. Only money-taking events may use it.
     */
    private function validateAttempt($komoju_order, $object, $tag, $sessionRetry = false){
        $data = $object->data;
        $order = $komoju_order->getOrder();
        $orderId = $order ? $order->getId() : 0;
        $storedSession = $komoju_order->getKomojuSessionId();
        $storedPayment = $komoju_order->getKomojuPaymentId();
        $eventPayment = isset($data->id) ? (string)$data->id : '';

        if(!empty($storedPayment) && !hash_equals((string)$storedPayment, $eventPayment)
            && !($sessionRetry && !empty($storedSession) && isset($data->session)
                && hash_equals((string)$storedSession, (string)$data->session))){
            return $this->rejectAttempt($tag, $orderId, 'payment');
        }

        if(isset($data->session) && $storedSession !== (string)$data->session){
            return $this->rejectAttempt($tag, $orderId, 'session');
        }
        if($komoju_order->getExpectedAmount() !== null
            && (!isset($data->amount) || (int)$data->amount !== (int)$komoju_order->getExpectedAmount())){
            return $this->rejectAttempt($tag, $orderId, 'amount');
        }
        if($komoju_order->getExpectedCurrency() !== null
            && (!isset($data->currency) || strtoupper((string)$data->currency) !== strtoupper((string)$komoju_order->getExpectedCurrency()))){
            return $this->rejectAttempt($tag, $orderId, 'currency');
        }
        if(isset($data->metadata->eccube_order_id)
            && $order
            && (string)$data->metadata->eccube_order_id !== (string)$order->getId()){
            return $this->rejectAttempt($tag, $orderId, 'order');
        }
        return true;
    }

    private function isCurrentAttempt($komoju_order){
        $order = $komoju_order->getOrder();
        if(!$order){
            return false;
        }
        $current = $this->komoju_order_repo->findOneBy(['Order' => $order], ['id' => 'DESC']);
        if($current === $komoju_order){
            return true;
        }
        if($current && $current->getId() && $current->getId() === $komoju_order->getId()){
            return true;
        }
        return $current
            && $komoju_order->getKomojuSessionId()
            && $current->getKomojuSessionId() === $komoju_order->getKomojuSessionId();
    }

    private function capturedBasis($attempt, $data){
        // Signed payment data preserves the original amount on legacy, edited orders.
        return (int)($attempt->getCapturedAmount() ?? $data->amount
            ?? $attempt->getExpectedAmount() ?? $attempt->getOrder()->getPaymentTotal());
    }

    /**
     * Check the refunds[] list of a refund event against the payment it names.
     * Returns [refund IDs, refund total], or null after logging the rejection.
     */
    private function validateRefunds($attempt, $data){
        $order = $attempt->getOrder();
        $orderId = $order->getId();
        $paymentId = (string)$data->id;
        $currency = isset($data->currency) && is_string($data->currency) ? strtoupper($data->currency) : '';
        $refundIds = [];
        $seen = [];
        $total = 0;
        $uncaptured = 0;
        foreach($data->refunds as $refund){
            if(!is_object($refund)
                || !isset($refund->id) || !is_string($refund->id) || $refund->id === ''
                || isset($seen[$refund->id])
                || !isset($refund->amount) || !is_int($refund->amount) || $refund->amount < 0){
                $this->log_service->writeLog("webhook[refund]", $orderId, "rejected: invalid refund entry");
                return null;
            }
            if(!isset($refund->payment) || !is_string($refund->payment) || !hash_equals($paymentId, $refund->payment)){
                $this->rejectAttempt('refund', $orderId, 'refund payment');
                return null;
            }
            if(!isset($refund->currency) || !is_string($refund->currency) || strtoupper($refund->currency) !== $currency){
                $this->rejectAttempt('refund', $orderId, 'refund currency');
                return null;
            }
            $seen[$refund->id] = true;
            $refundIds[] = $refund->id;
            $total += $refund->amount;
            // API 2024-07-15 includes uncaptured funds as CA<id> refunds, but
            // excludes them from amount_refunded. Keep them in our legacy total.
            if(preg_match('/\ACA[0-9]+\z/', $refund->id)){
                $uncaptured += $refund->amount;
            }
        }
        if(!isset($data->amount_refunded) || !is_int($data->amount_refunded) || $data->amount_refunded !== $total - $uncaptured){
            $this->rejectAttempt('refund', $orderId, 'amount_refunded');
            return null;
        }
        $captured = $this->capturedBasis($attempt, $data);
        if($total > $captured){
            $this->log_service->writeLog("webhook[refund]", $orderId, "rejected: refund total $total exceeds captured amount $captured");
            return null;
        }
        return [$refundIds, $total];
    }

    public function paymentRefunded($object){
        $paymentId = $object->data->id;
        $refunds = $object->data->refunds ?? null;
        if(empty($refunds) || !is_array($refunds)){
            $this->log_service->writeLog("webhook[refund]", 0, "no refunds in payload for payment: $paymentId");
            return;
        }

        $attempt = $this->komoju_order_repo->findOneBy(['komoju_payment_id' => $paymentId]);
        if(!$attempt || !$attempt->getOrder()){
            $this->log_service->writeLog("webhook[refund]", 0, "no order found for payment: $paymentId");
            return;
        }
        $order = $attempt->getOrder();
        if(!$this->validateAttempt($attempt, $object, 'refund')){
            return;
        }
        $validated = $this->validateRefunds($attempt, $object->data);
        if($validated === null){
            return;
        }
        [$refundIds, $refundAmount] = $validated;
        $refundIdSet = KomojuOrder::canonicalRefundIds($refundIds);

        $cancelled = false;
        $newAmount = $this->transactional(function () use ($attempt, $order, $object, $refundIdSet, $refundAmount, &$cancelled) {
            $this->entityManager->lock($order, \Doctrine\DBAL\LockMode::PESSIMISTIC_WRITE);
            $this->entityManager->lock($attempt, \Doctrine\DBAL\LockMode::PESSIMISTIC_WRITE);
            $this->entityManager->refresh($order);
            $this->entityManager->refresh($attempt);
            $previousAmount = (float)$attempt->getRefundedAmount();
            if($refundAmount <= $previousAmount){
                return 0;
            }

            $affected = $this->entityManager->getConnection()->executeStatement(
                'UPDATE plg_komoju_order SET refund_id = ?, refunded_amount = ? '
                . 'WHERE id = ? AND COALESCE(refunded_amount, 0) < ?',
                [$refundIdSet, $refundAmount, $attempt->getId(), $refundAmount]
            );
            if((int)$affected < 1){
                return 0;
            }

            $attempt->setRefundId($refundIdSet);
            $attempt->setRefundedAmount($refundAmount);
            $this->entityManager->persist($attempt);
            $capturedAmount = $this->capturedBasis($attempt, $object->data);
            if($refundAmount >= $capturedAmount){
                $cancelStatus = $this->entityManager->getRepository(OrderStatus::class)->find(OrderStatus::CANCEL);
                if($this->order_state_machine->can($order, $cancelStatus)){
                    $this->order_state_machine->apply($order, $cancelStatus);
                    $cancelled = true;
                }
            }
            $this->entityManager->flush();
            return $refundAmount - $previousAmount;
        });

        if($newAmount > 0){
            $this->log_service->writeLog("webhook[refund]", $order->getId(), "refund confirmed (amount=$newAmount)", true);
            if($cancelled){
                $this->log_service->writeLog("webhook[refund]", $order->getId(), "order cancelled; stock and points restored", true);
            }
        }
    }
    public function paymentAuthorized($object){
        $paymentId = $object->data->id;
        $attempt = $this->findKomojuOrder($object);
        if(!$attempt){
            $this->log_service->writeLog("webhook[authorized]", 0, "no order found for payment: $paymentId");
            return;
        }
        $order = $attempt->getOrder();
        if(!$order || !$this->validateAttempt($attempt, $object, 'authorized', true)){
            return;
        }

        $sendConfirmation = false;
        $processed = $this->transactional(function () use ($attempt, $object, $order, $paymentId, &$sendConfirmation) {
            $this->entityManager->lock($order, \Doctrine\DBAL\LockMode::PESSIMISTIC_WRITE);
            $this->entityManager->lock($attempt, \Doctrine\DBAL\LockMode::PESSIMISTIC_WRITE);
            $this->entityManager->refresh($order);
            $this->entityManager->refresh($attempt);
            $previousPayment = $attempt->getKomojuPaymentId();
            if($attempt->getCanceledAt() || $order->getOrderStatus()->getId() == OrderStatus::CANCEL
                || !$this->bindSessionPayment($attempt, $paymentId)){
                return false;
            }
            $this->logSupersededPayment($order, $previousPayment, $paymentId);
            if(isset($object->data->payment_details->type)){
                $attempt->setType($object->data->payment_details->type);
            }
            $this->entityManager->persist($attempt);
            if($this->claimFinalization($order, OrderStatus::NEW)){
                $this->commitPurchaseFlow($order);
                $sendConfirmation = true;
            }
            $this->entityManager->flush();
            return true;
        });

        $this->entityManager->refresh($order);
        if(!$processed){
            $this->log_service->writeLog("webhook[authorized]", 0, "payment correlation failed: $paymentId");
            return;
        }
        if ($sendConfirmation) {
            $this->mailService->sendOrderMail($order);
            $this->entityManager->flush();
            $this->log_service->writeLog("webhook[authorized]", $order->getId(), "payment authorized", true);
        }
    }

    public function paymentCaptured($object){
        $paymentId = $object->data->id;
        $attempt = $this->findKomojuOrder($object);
        if(!$attempt){
            $this->log_service->writeLog("webhook[captured]", 0, "no order found for payment: $paymentId");
            return;
        }
        $order = $attempt->getOrder();
        if($attempt->isCaptured() && !$order){
            return;
        }
        if(!$this->validateAttempt($attempt, $object, 'captured', true)){
            return;
        }

        $capturedAt = isset($object->data->captured_at)
            ? new \DateTime($object->data->captured_at)
            : ($attempt->getCapturedAt() ?: new \DateTime());
        $capturedAmount = isset($object->data->amount) ? (int)$object->data->amount : null;
        $sendConfirmation = false;
        $result = $this->transactional(function () use ($attempt, $object, $order, $paymentId, $capturedAt, $capturedAmount, &$sendConfirmation) {
            if($order){
                $this->entityManager->lock($order, \Doctrine\DBAL\LockMode::PESSIMISTIC_WRITE);
            }
            $this->entityManager->lock($attempt, \Doctrine\DBAL\LockMode::PESSIMISTIC_WRITE);
            if($order){
                $this->entityManager->refresh($order);
            }
            $this->entityManager->refresh($attempt);
            if($order){
                $status = $order->getOrderStatus()->getId();
                if($attempt->isCaptured()
                    && (empty($attempt->getKomojuPaymentId()) || hash_equals((string)$attempt->getKomojuPaymentId(), (string)$paymentId))
                    && !in_array($status, [OrderStatus::PENDING, OrderStatus::PROCESSING, OrderStatus::NEW])){
                    return 'noop';
                }
                if($status == OrderStatus::CANCEL){
                    return false;
                }
            }
            $previousPayment = $attempt->getKomojuPaymentId();
            if(!$this->bindSessionPayment($attempt, $paymentId)
                || !$this->claimCaptured($attempt, $capturedAt, $capturedAmount)){
                return false;
            }
            if($order){
                $this->logSupersededPayment($order, $previousPayment, $paymentId);
            }
            if(isset($object->data->payment_details->type)){
                $attempt->setType($object->data->payment_details->type);
            }
            $this->entityManager->persist($attempt);
            if($order){
                $status = $order->getOrderStatus()->getId();
                if(in_array($status, [OrderStatus::PENDING, OrderStatus::PROCESSING])
                    && $this->claimFinalization($order, OrderStatus::PAID)){
                    $this->commitPurchaseFlow($order);
                    $sendConfirmation = true;
                }
                if(in_array($status, [OrderStatus::PENDING, OrderStatus::PROCESSING, OrderStatus::NEW])){
                    $order->setPaymentDate($capturedAt);
                    $order->setOrderStatus($this->entityManager->getRepository(OrderStatus::class)->find(OrderStatus::PAID));
                    $this->entityManager->persist($order);
                }
            }
            $this->entityManager->flush();
            return 'captured';
        });

        if($result === 'noop'){
            return;
        }
        if(!$result){
            // The order was cancelled or its stock released before this capture
            // (e.g. a payment racing a session cancellation). Surface it for refund.
            $message = "captured payment $paymentId not applied: order attempt is closed; review and refund in KOMOJU";
            $orderId = $order ? $order->getId() : 0;
            $alreadyReported = $order && $this->entityManager->getRepository(KomojuLog::class)
                ->findOneBy(['order_id' => (string)$orderId, 'msg' => $message]);
            $this->log_service->writeLog("webhook[captured]", $orderId, $message, true);
            if($order && !$alreadyReported){
                $this->notifyShopOfUnappliedPayment($order, (string)$paymentId, $capturedAmount, $object->data->currency ?? null);
            }
            return;
        }
        if(!$order){
            $this->log_service->writeLog("webhook[captured]", 0, "no EC-CUBE order for payment: $paymentId");
            return;
        }
        if ($sendConfirmation) {
            $this->mailService->sendOrderMail($order);
            $this->entityManager->flush();
        }
        $this->log_service->writeLog("webhook[captured]", $order->getId(), "payment captured", true);
    }

    /**
     * Email the shop once per unapplied payment (redelivered webhooks find the log
     * row and skip). A mail failure is logged, never thrown: a 500 would make
     * KOMOJU redeliver without changing anything.
     */
    private function notifyShopOfUnappliedPayment($order, string $paymentId, $amount, $currency){
        try {
            $this->mailExService->sendUnappliedPaymentMail($order, $paymentId, $amount, $currency);
        } catch (\Throwable $e) {
            log_error($e);
            $this->log_service->writeLog("webhook[captured]", $order->getId(), "shop notification for payment $paymentId failed: " . $e->getMessage(), true);
        }
    }

    public function paymentCanceled($object){ $this->handleCancelEvent($object, 'canceled', 'payment cancelled'); }
    public function paymentExpired($object){ $this->handleCancelEvent($object, 'expired', 'payment expired'); }
    public function paymentFailed($object){
        $paymentId = $object->data->id;
        $attempt = $this->findKomojuOrder($object);
        if(!$attempt){
            $this->log_service->writeLog("webhook[failed]", 0, "no order found for payment: $paymentId");
            return;
        }
        if(!$this->validateAttempt($attempt, $object, 'failed')){
            return;
        }
        $order = $attempt->getOrder();
        if($order){
            $this->log_service->writeLog("webhook[failed]", $order->getId(), "payment attempt failed; retry allowed", true);
        }
    }

    private function handleCancelEvent($object, $tag, $message){
        $paymentId = $object->data->id;
        $attempt = $this->findKomojuOrder($object);
        if(!$attempt){
            $this->log_service->writeLog("webhook[$tag]", 0, "no order found for payment: $paymentId");
            return;
        }
        if(!$this->validateAttempt($attempt, $object, $tag)){
            return;
        }
        $order = $attempt->getOrder();
        if(!$order){
            $this->log_service->writeLog("webhook[$tag]", 0, "no EC-CUBE order for payment: $paymentId");
            return;
        }
        if(!$this->sessionCannotBePaid($attempt, $order, $tag)){
            return;
        }
        if($this->cancelOrder($attempt, $paymentId)){
            $this->log_service->writeLog("webhook[$tag]", $order->getId(), "$message (payment_id=$paymentId)", true);
        }
    }
    public function paymentUpdated($object){
        // Multi-key lookup so an expired/cancelled change is not missed when
        // the payment id was never persisted on the KomojuOrder.
        $komoju_order = $this->findKomojuOrder($object);
        if(empty($komoju_order)){
            return;
        }
        if(!$this->validateAttempt($komoju_order, $object, 'updated')){
            return;
        }
        $status = $object->data->status;
        if(in_array($status, ["expired", "cancelled"])){
            $order = $komoju_order->getOrder();
            if($order && !$this->sessionCannotBePaid($komoju_order, $order, 'updated')){
                return;
            }
            if($this->cancelOrder($komoju_order, (string)$object->data->id) && $order){
                $this->log_service->writeLog("webhook[updated]", $order->getId(), "payment status changed to $status", true);
            }
        }
    }

    /**
     * A payment ending does not end its session: the customer can still pay again
     * on it. Cancel only once KOMOJU shows nothing on the session can be paid; the
     * retry's webhook, the customer's return, or komoju:payments:reconcile settles
     * the order otherwise. A failed lookup throws so KOMOJU redelivers the event.
     */
    private function sessionCannotBePaid($attempt, $order, $tag): bool{
        $sessionId = $attempt->getKomojuSessionId();
        if(empty($sessionId) || $attempt->getCanceledAt() || $attempt->isCaptured()
            || $order->getOrderStatus()->getId() == OrderStatus::PAID || !$this->isCurrentAttempt($attempt)){
            // Legacy attempt without a session, or one cancelOrder() rejects under lock.
            return true;
        }
        $session = $this->reservations->sessionFor($order, (string)$sessionId);
        if($this->reservations->isReleasable($session)){
            return true;
        }
        $this->log_service->writeLog("webhook[$tag]", $order->getId(), "kept: session can still be paid (session="
            . ($session['status'] ?? 'unknown') . ", payment=" . ($session['payment']['status'] ?? 'none') . ")");
        return false;
    }

    private function logSupersededPayment($order, $previousPayment, $paymentId){
        if(!empty($previousPayment) && !hash_equals((string)$previousPayment, (string)$paymentId)){
            $this->log_service->writeLog("webhook", $order->getId(), "payment $previousPayment superseded by $paymentId on the same session", true);
        }
    }
    private function cancelOrder($attempt, $paymentId): bool{
        if($attempt->getCanceledAt()){
            return false;
        }
        $order = $attempt->getOrder();
        if(!$order){
            return false;
        }

        $result = $this->transactional(function () use ($attempt, $order, $paymentId) {
            $this->entityManager->lock($order, \Doctrine\DBAL\LockMode::PESSIMISTIC_WRITE);
            $this->entityManager->lock($attempt, \Doctrine\DBAL\LockMode::PESSIMISTIC_WRITE);
            $this->entityManager->refresh($order);
            $this->entityManager->refresh($attempt);
            if(!$this->isCurrentAttempt($attempt)){
                return 'stale';
            }
            $status = $order->getOrderStatus()->getId();
            if($status == OrderStatus::PAID || $attempt->isCaptured()){
                return 'paid';
            }
            $storedPayment = $attempt->getKomojuPaymentId();
            if(!empty($storedPayment) && !hash_equals((string)$storedPayment, (string)$paymentId)){
                return 'payment_mismatch';
            }
            if(!$this->claimCancellation($attempt)){
                return 'terminal';
            }
            if(!$this->bindPaymentId($attempt, $paymentId)){
                throw new \RuntimeException('Failed to bind terminal payment ID.');
            }
            $this->entityManager->persist($attempt);
            if($status == OrderStatus::CANCEL){
                $this->entityManager->flush();
                return 'cancelled';
            }
            if(in_array($status, [OrderStatus::PENDING, OrderStatus::PROCESSING])){
                $context = new PurchaseContext();
                $this->point_processor->rollback($order, $context);
                $this->stock_reduce_processor->rollback($order, $context);
                $order->setOrderStatus($this->entityManager->find(OrderStatus::class, OrderStatus::CANCEL));
                $this->entityManager->persist($order);
                $this->entityManager->flush();
                return 'cancelled';
            }

            $cancelStatus = $this->entityManager->find(OrderStatus::class, OrderStatus::CANCEL);
            if($this->order_state_machine->can($order, $cancelStatus)){
                $this->order_state_machine->apply($order, $cancelStatus);
            }
            $this->entityManager->flush();
            if($Customer = $order->getCustomer()){
                $this->entityManager->getRepository(Order::class)->updateOrderSummary($Customer);
                $this->entityManager->flush();
            }
            return 'cancelled';
        });

        if($result === 'paid'){
            $this->log_service->writeLog("webhook[cancel]", $order->getId(), "ignored: order already paid");
        }elseif($result === 'payment_mismatch'){
            $this->rejectAttempt('cancel', $order->getId(), 'payment');
        }
        return $result === 'cancelled';
    }


    /** Find an attempt by payment ID or exact session ID. */
    private function findKomojuOrder($object){
        $komoju_payment_id = $object->data->id;
        $komoju_order = $this->komoju_order_repo->findOneBy(['komoju_payment_id' => $komoju_payment_id]);
        if($komoju_order){
            return $komoju_order;
        }

        if(isset($object->data->session) && $object->data->session !== ''){
            return $this->komoju_order_repo->findOneBy([
                'komoju_session_id' => (string)$object->data->session,
            ]);
        }

        return null;
    }
}
