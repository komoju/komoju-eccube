<?php
namespace Plugin\Komoju42\Controller;

use Eccube\Controller\AbstractController;
use Eccube\Entity\Master\OrderStatus;
use Eccube\Service\PurchaseFlow\PurchaseContext;
use Eccube\Service\PurchaseFlow\PurchaseFlow;
use Symfony\Component\Routing\Annotation\Route;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Doctrine\ORM\EntityManagerInterface;
use Plugin\Komoju42\Entity\KomojuOrder;
use Plugin\Komoju42\Service\ConfigService;
use Plugin\Komoju42\Service\LogService;
use Plugin\Komoju42\Service\KomojuClientFactory;
use Plugin\Komoju42\Service\PaymentAttemptTransitionTrait;
use Plugin\Komoju42\Service\PendingReservationService;
use Eccube\Service\MailService;
use Symfony\Component\HttpFoundation\RequestStack;
use Eccube\Service\CartService;

class SessionReturnController extends AbstractController
{
    use PaymentAttemptTransitionTrait;

    /** KOMOJU may already hold the customer's money; never roll these back. */
    const MONEY_TAKEN_PAYMENT_STATUSES = ['captured', 'authorized'];
    /** Extra session checks, one second apart, before showing the pending page. */
    const SETTLE_CHECKS = 3;

    protected $entityManager;
    protected $config_service;
    protected $log_service;
    protected $purchase_flow;
    protected $requestStack;
    protected $cartService;
    protected $client_factory;
    protected $mailService;
    protected $reservations;

    private $pendingSessionId;
    /** Route a released checkout returns to; the cart guard may ask for the cart. */
    private $releaseRoute = 'shopping';
    /** Status page polling asks for JSON instead of a page. */
    private $statusPoll = false;
    /** Shown only to the browser that started the payment, so it can quote it to the shop. */
    private $pendingOrderNo;
    private $checkoutReturnFailed = false;

    public function __construct(
        EntityManagerInterface $entityManager,
        ConfigService $configService,
        LogService $logService,
        PurchaseFlow $shoppingPurchaseFlow,
        RequestStack $requestStack,
        CartService $cartService,
        KomojuClientFactory $clientFactory,
        MailService $mailService,
        PendingReservationService $pendingReservationService
    ){
        $this->entityManager = $entityManager;
        $this->config_service = $configService;
        $this->log_service = $logService;
        $this->purchase_flow = $shoppingPurchaseFlow;
        $this->requestStack = $requestStack;
        $this->cartService = $cartService;
        $this->client_factory = $clientFactory;
        $this->mailService = $mailService;
        $this->reservations = $pendingReservationService;
    }


    /**
     * @Route("/plugin/Komoju42/session/return", name="Komoju42_session_return")
     */
    public function sessionReturn(Request $request){
        return $this->handleReturn($request, false);
    }

    /**
     * Browser-bound status check; also works after Back, without the callback token.
     * The pending page polls it with XMLHttpRequest and follows the redirect it
     * reports. It never closes the session: only leaving for the shop does.
     * @Route("/plugin/Komoju42/session/status", name="Komoju42_session_status", methods={"GET"})
     */
    public function sessionStatus(Request $request){
        $this->statusPoll = $request->isXmlHttpRequest();
        $response = $this->handleReturn($request, true);
        if($this->statusPoll && $response instanceof RedirectResponse){
            $response = new JsonResponse(['redirect' => $response->getTargetUrl()]);
            $response->headers->set('Cache-Control', 'no-store, private');
        }
        return $response;
    }

    /**
     * GET handles cart reentry without interrupting an in-flight payment.
     * Only an explicit, CSRF-protected POST may cancel a pending payment.
     * Both paths require the browser that started the checkout.
     * @Route("/plugin/Komoju42/session/checkout", name="Komoju42_session_checkout", methods={"GET", "POST"})
     */
    public function sessionCheckout(Request $request){
        $this->releaseRoute = $request->query->get('to') === 'cart' ? 'cart' : 'shopping';
        $explicitReturn = $request->getMethod() === 'POST';
        $token = $explicitReturn ? $request->request->get('_token') : $request->query->get('_token');
        $retire = $this->isCsrfTokenValid('komoju_checkout_' . $request->query->get('session_id'), $token);
        return $this->handleReturn($request, true, $retire, $retire && $explicitReturn);
    }

    private function handleReturn(Request $request, $browserOnly, $retire = false, $cancelPending = false){
        $this->pendingSessionId = null;
        $this->pendingOrderNo = null;
        $this->checkoutReturnFailed = false;
        $session_id = $request->query->get('session_id');
        // Until the callback state is verified, the caller is anonymous: never write
        // to the plugin's DB log here (unbounded rows, caller-chosen text).
        if(empty($session_id)){
            return $this->redirectToShopping('komoju_payment.shopping.payment_failed');
        }

        $komoju_order = $this->entityManager->getRepository(KomojuOrder::class)
            ->findOneBy(['komoju_session_id' => $session_id]);

        if(empty($komoju_order)){
            return $this->redirectToShopping('komoju_payment.shopping.payment_failed');
        }

        $Order = $komoju_order->getOrder();
        if(empty($Order)){
            return $this->redirectToShopping('komoju_payment.shopping.payment_failed');
        }
        $state = (string)$request->query->get('state');
        $stateHash = hash('sha256', $state);
        $storedStateHash = $komoju_order->getCallbackTokenHash();
        if(!$browserOnly && (empty($state) || empty($storedStateHash) || !hash_equals($storedStateHash, $stateHash))){
            log_info('[KOMOJU] session return rejected: callback state mismatch');
            return $this->redirectToShopping('komoju_payment.shopping.payment_pending');
        }

        $browserAuthorized = $this->isBrowserBound($komoju_order, $session_id);
        if($browserOnly && !$browserAuthorized){
            return $this->renderPending();
        }
        if($browserAuthorized){
            $this->pendingSessionId = $session_id;
            $this->pendingOrderNo = $Order->getOrderNo() ?: (string)$Order->getId();
        }


        try {
            $config_data = $this->config_service->getConfigData($Order);
            if(empty($config_data['secret_key'])){
                throw new \RuntimeException('KOMOJU secret key is not configured.');
            }
            $komoju_client = $this->client_factory->create($config_data['secret_key']);
            $session = $komoju_client->getSession($session_id);
        } catch (\Throwable $e) {
            log_error($e);
            $this->log_service->writeLog("sessionReturn", $Order->getId(), "failed to load payment session: " . $e->getMessage());
            if(!$this->refreshOrder($Order)){
                return $this->redirectToShopping('komoju_payment.shopping.payment_pending');
            }
            $currentStatus = $Order->getOrderStatus()->getId();
            if(!in_array($currentStatus, [OrderStatus::PENDING, OrderStatus::PROCESSING])){
                return $this->redirectAfterCompletion($Order, $browserAuthorized, $session_id);
            }
            return $this->redirectToShopping('komoju_payment.shopping.payment_pending');
        }

        if($komoju_client->getStatusCode() != 200 || empty($session)){
            $this->log_service->writeLog("sessionReturn", $Order->getId(), "failed to fetch session from KOMOJU API");

            // The session lookup failed, but the customer may already have paid.
            // We must NOT roll back here: if the payment actually succeeded, the
            // webhook (authoritative) will finalize the order, and a rollback
            // would restore stock the paid order still owns -> oversell.
            if(!$this->refreshOrder($Order)){
                return $this->redirectToShopping('komoju_payment.shopping.payment_pending');
            }
            $currentStatus = $Order->getOrderStatus()->getId();
            if(!in_array($currentStatus, [OrderStatus::PENDING, OrderStatus::PROCESSING])){
                return $this->redirectAfterCompletion($Order, $browserAuthorized, $session_id);
            }
            // Outcome unknown: leave the order PENDING for the webhook to resolve
            // and tell the customer we're confirming their payment.
            return $this->redirectToShopping('komoju_payment.shopping.payment_pending');
        }
        if(!$this->sessionMatchesAttempt($komoju_order, $Order, $session)){
            $this->log_service->writeLog("sessionReturn", $Order->getId(), "session correlation rejected");
            return $this->redirectToShopping('komoju_payment.shopping.payment_pending');
        }

        // Plain returns only close unsubmitted payments. The explicit checkout
        // button may also request cancellation of a pending payment, but release
        // still requires a closed session and a terminal payment below.
        $paymentAbsent = array_key_exists('payment', $session) && $session['payment'] === null;
        $unpaid = $retire ? $this->reservations->paymentDeadOrAbsent($session) : $paymentAbsent;
        $unpaid = $unpaid || ($cancelPending && ($session['payment']['status'] ?? null) === 'pending');
        if((!$browserOnly || $retire) && $browserAuthorized && ($session['status'] ?? null) === 'pending'
            && $unpaid && $Order->getOrderStatus()->getId() == OrderStatus::PENDING){
            $closed = $this->reservations->closeSession($komoju_client, $session_id, $Order->getId());
            if(is_array($closed) && ($closed['id'] ?? null) === $session_id){
                $session = $closed;
            }elseif($cancelPending){
                $this->checkoutReturnFailed = true;
            }
        }

        // A payment still processing usually settles within seconds (app approval,
        // or KOMOJU cancelling a closed session's payment). Re-check briefly so the
        // customer goes straight to completion or checkout instead of waiting on the
        // pending page. Polls skip this: the page already asks again.
        if(!$this->statusPoll){
            $session = $this->awaitSettlement($komoju_client, (string)$session_id, $komoju_order, $Order, $session);
        }

        $session_status = $session['status'] ?? 'unknown';
        $payment_status = $session['payment']['status'] ?? 'unknown';

        // KOMOJU cancels a closed session's payments asynchronously, so stock is
        // released here only when the session can no longer take a payment and its
        // payment (if any) is dead. Every other unsettled state waits for the
        // payment webhook, which restores stock when the payment terminates.
        if(!in_array($payment_status, self::MONEY_TAKEN_PAYMENT_STATUSES)){
            if(!$this->refreshOrder($Order)){
                return $this->renderPending();
            }
            $currentStatus = $Order->getOrderStatus()->getId();
            // Reopening checkout runs the shopping flow, which needs this browser's cart.
            if($currentStatus == OrderStatus::PENDING && $browserAuthorized && $this->reservations->isReleasable($session)){
                try {
                    $released = $this->reservations->reopenForCheckout($komoju_order, $Order);
                } catch (\Throwable $e) {
                    log_error($e);
                    $this->log_service->writeLog("sessionReturn", $Order->getId(), "reservation release failed: " . $e->getMessage());
                    return $this->renderPending();
                }
                if($released){
                    $this->log_service->writeLog("sessionReturn", $Order->getId(), "payment not completed; stock and points restored (session_status=$session_status, payment=$payment_status, session_id=$session_id)", true);
                    return $this->redirectToShopping('komoju_payment.shopping.payment_cancelled');
                }
                if(!$this->refreshOrder($Order)){
                    return $this->renderPending();
                }
                $currentStatus = $Order->getOrderStatus()->getId();
            }
            if($currentStatus == OrderStatus::CANCEL
                || ($currentStatus == OrderStatus::PROCESSING && $komoju_order->getCanceledAt())){
                return $this->redirectToShopping('komoju_payment.shopping.payment_cancelled');
            }
            if(!in_array($currentStatus, [OrderStatus::PENDING, OrderStatus::PROCESSING])){
                return $this->redirectAfterCompletion($Order, $browserAuthorized, $session_id);
            }
            if(!$this->statusPoll){
                $this->log_service->writeLog("sessionReturn", $Order->getId(), "payment not settled yet: session=$session_status, payment=$payment_status");
            }
            return $this->renderPending();
        }

        // Refresh order from DB to get latest status (webhook may have updated it)
        if(!$this->refreshOrder($Order)){
            return $this->redirectToShopping('komoju_payment.shopping.payment_pending');
        }

        // Purchase acceptance does not imply that capture has been recorded yet.
        $currentStatus = $Order->getOrderStatus()->getId();
        if($currentStatus == OrderStatus::CANCEL){
            return $this->redirectToShopping('komoju_payment.shopping.payment_pending');
        }
        if(!in_array($currentStatus, [OrderStatus::PENDING, OrderStatus::PROCESSING])
            && !($currentStatus == OrderStatus::NEW && $payment_status === 'captured')){
            return $this->redirectAfterCompletion($Order, $browserAuthorized, $session_id);
        }

        $sendConfirmation = false;
        try {
            $processed = $this->transactional(function () use ($session, $payment_status, $komoju_order, $Order, &$sendConfirmation) {
                $this->entityManager->lock($Order, \Doctrine\DBAL\LockMode::PESSIMISTIC_WRITE);
                $this->entityManager->lock($komoju_order, \Doctrine\DBAL\LockMode::PESSIMISTIC_WRITE);
                $this->entityManager->refresh($Order);
                $this->entityManager->refresh($komoju_order);
                $status = $Order->getOrderStatus()->getId();
                if($status == OrderStatus::CANCEL){
                    return false;
                }

                $capturedAt = null;
                if(!empty($session['payment'])){
                    $payment = $session['payment'];
                    if(!$this->bindSessionPayment($komoju_order, $payment['id'])){
                        return false;
                    }
                    if($payment_status === 'authorized' && $komoju_order->getCanceledAt()){
                        return false;
                    }
                    if($payment_status === 'captured'){
                        $capturedAt = $komoju_order->getCapturedAt() ?: (isset($payment['captured_at'])
                            ? new \DateTime($payment['captured_at'])
                            : new \DateTime());
                        $capturedAmount = isset($payment['amount']) ? (int)$payment['amount'] : null;
                        if(!$this->claimCaptured($komoju_order, $capturedAt, $capturedAmount)){
                            return false;
                        }
                    }
                    if(isset($payment['payment_details']['type'])){
                        $komoju_order->setType($payment['payment_details']['type']);
                    }
                }

                $this->entityManager->persist($komoju_order);
                if(in_array($status, [OrderStatus::PENDING, OrderStatus::PROCESSING])){
                    $targetStatus = $payment_status === 'captured' ? OrderStatus::PAID : OrderStatus::NEW;
                    if($this->claimFinalization($Order, $targetStatus)){
                        $this->purchase_flow->commit($Order, new PurchaseContext());
                        $sendConfirmation = true;
                    }
                }
                if($payment_status === 'captured'
                    && in_array($status, [OrderStatus::PENDING, OrderStatus::PROCESSING, OrderStatus::NEW])){
                    $Order->setPaymentDate($capturedAt ?: new \DateTime());
                    $Order->setOrderStatus($this->entityManager->find(OrderStatus::class, OrderStatus::PAID));
                }
                $this->entityManager->flush();
                return true;
            });
        } catch (\Throwable $e) {
            $this->log_service->writeLog("sessionReturn", $Order->getId(), "finalize failed: " . $e->getMessage());
            return $this->redirectToShopping('komoju_payment.shopping.payment_pending');
        }
        if(!$processed){
            $this->log_service->writeLog("sessionReturn", $Order->getId(), "payment attempt is terminal");
            return $this->redirectToShopping('komoju_payment.shopping.payment_pending');
        }
        if($payment_status === 'authorized' && !$this->refreshOrder($Order)){
            return $this->redirectToShopping('komoju_payment.shopping.payment_pending');
        }
        if ($sendConfirmation) {
            $this->mailService->sendOrderMail($Order);
            $this->entityManager->flush();
        }

        if($payment_status === 'captured'){
            $this->log_service->writeLog("sessionReturn", $Order->getId(), "purchase completed (payment=captured)", true);
        } else {
            $this->log_service->writeLog("sessionReturn", $Order->getId(), "order accepted (awaiting payment)", true);
        }

        return $this->redirectAfterCompletion($Order, $browserAuthorized, $session_id);
    }

    /**
     * @Route("/plugin/Komoju42/session/cancel", name="Komoju42_session_cancel")
     */
    public function sessionCancel(Request $request){
        return $this->sessionReturn($request);
    }

    /**
     * Re-fetch a session whose payment is still pending until it settles or the
     * checks run out. A failed or mismatched re-fetch keeps the last good session.
     */
    private function awaitSettlement($komoju_client, string $session_id, $komoju_order, $Order, array $session): array{
        for($i = 0; $i < self::SETTLE_CHECKS && ($session['payment']['status'] ?? null) === 'pending'; $i++){
            $this->pause(1);
            try {
                $next = $this->reservations->fetchSession($komoju_client, $session_id);
            } catch (\Throwable $e) {
                log_error($e);
                break;
            }
            if(!$this->sessionMatchesAttempt($komoju_order, $Order, $next)){
                break;
            }
            $session = $next;
        }
        return $session;
    }

    protected function pause(int $seconds){
        sleep($seconds);
    }

    private function isBrowserBound($attempt, $sessionId){
        $storedStateHash = $attempt->getCallbackTokenHash();
        $browserStateHash = $this->requestStack->getSession()->get('komoju.callback.' . $sessionId);
        return is_string($storedStateHash) && $storedStateHash !== ''
            && is_string($browserStateHash) && hash_equals($storedStateHash, $browserStateHash);
    }

    private function sessionMatchesAttempt($komojuOrder, $Order, array $session){
        if(isset($session['id'])
            && (string)$session['id'] !== (string)$komojuOrder->getKomojuSessionId()){
            return false;
        }
        if($komojuOrder->getExpectedAmount() !== null
            && (!isset($session['amount']) || (int)$session['amount'] !== (int)$komojuOrder->getExpectedAmount())){
            return false;
        }
        if($komojuOrder->getExpectedCurrency() !== null
            && (!isset($session['currency'])
                || strtoupper((string)$session['currency']) !== strtoupper((string)$komojuOrder->getExpectedCurrency()))){
            return false;
        }
        if($komojuOrder->getExpectedAmount() !== null
            && isset($session['payment']['amount'])
            && (int)$session['payment']['amount'] !== (int)$komojuOrder->getExpectedAmount()){
            return false;
        }
        if($komojuOrder->getExpectedCurrency() !== null
            && isset($session['payment']['currency'])
            && strtoupper((string)$session['payment']['currency']) !== strtoupper((string)$komojuOrder->getExpectedCurrency())){
            return false;
        }
        if(isset($session['metadata']['eccube_order_id'])
            && (string)$session['metadata']['eccube_order_id'] !== (string)$Order->getId()){
            return false;
        }
        return true;
    }

    private function refreshOrder($Order){
        try {
            $this->entityManager->refresh($Order);
            return true;
        } catch (\Throwable $e) {
            // The database may be unavailable; avoid the database-backed payment log.
            log_error($e);
            return false;
        }
    }

    private function redirectToShopping($message){
        if($message === 'komoju_payment.shopping.payment_pending'){
            return $this->renderPending();
        }
        // The cart page renders eccube.front.request.error, Shopping/alert.twig
        // eccube.front.error; "once" because returns can repeat.
        if($this->releaseRoute === 'cart'){
            $this->addRequestErrorOnce(trans($message));
        }else{
            $this->addErrorOnce(trans($message));
        }
        return $this->redirectToRoute($this->releaseRoute);
    }

    protected function renderPending(){
        if($this->statusPoll){
            $response = new JsonResponse(['pending' => true]);
            $response->headers->set('Cache-Control', 'no-store, private');
            return $response;
        }
        $page = new \Eccube\Entity\Page();
        $page->setEditType(\Eccube\Entity\Page::EDIT_TYPE_DEFAULT);
        $page->setMetaRobots('noindex, nofollow');
        $response = $this->render('@Komoju42/default/shopping/payment_pending.twig', [
            'Page' => $page,
            'title' => trans('komoju_payment.shopping.pending_title'),
            'session_id' => $this->pendingSessionId,
            'order_no' => $this->pendingOrderNo,
            'return_error' => $this->checkoutReturnFailed,
        ]);
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        return $response;
    }

    private function redirectAfterCompletion($Order, $browserAuthorized, $sessionId){
        if(!$browserAuthorized || !in_array($Order->getOrderStatus()->getId(), [
            OrderStatus::NEW,
            OrderStatus::PAID,
            OrderStatus::IN_PROGRESS,
            OrderStatus::DELIVERED,
        ], true)){
            return $this->redirectToShopping('komoju_payment.shopping.payment_pending');
        }
        $this->clearCheckoutCart($Order, $sessionId);
        $this->requestStack->getSession()->set('eccube.front.shopping.order.id', $Order->getId());
        return $this->redirectToRoute('shopping_complete');
    }

    private function clearCheckoutCart($Order, $sessionId){
        // Consume cleanup authority, not receipt authority, even if cleanup fails.
        $binding = $this->requestStack->getSession()->remove('komoju.callback_cart.' . $sessionId);
        if(!is_array($binding)
            || ($binding['order_id'] ?? null) !== $Order->getId()
            || empty($binding['cart_id']) || empty($binding['pre_order_id'])
            || $binding['pre_order_id'] !== $Order->getPreOrderId()){
            return;
        }
        try {
            $Cart = $this->cartService->getCart();
            if(!$Cart || $Cart->getId() !== $binding['cart_id']){
                return;
            }
            $this->transactional(function () use ($Cart, $binding) {
                $this->entityManager->lock($Cart, \Doctrine\DBAL\LockMode::PESSIMISTIC_WRITE);
                $this->entityManager->refresh($Cart);
                if($Cart->getPreOrderId() !== $binding['pre_order_id']
                    || $this->cartService->getCart() !== $Cart){
                    return;
                }
                $this->cartService->clear();
            });
        } catch (\Throwable $e) {
            // Never replace a failed cart operation with broad session cleanup.
            log_error($e);
        }
    }


}
