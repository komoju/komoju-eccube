<?php

namespace Plugin\Komoju42\Service\Method;

use Eccube\Common\EccubeConfig;
use Eccube\Entity\Master\OrderStatus;
use Eccube\Entity\Order;
use Eccube\Entity\Cart;
use Eccube\Entity\Customer;
use Eccube\Entity\Payment;
use Eccube\Repository\Master\OrderStatusRepository;
use Eccube\Service\Payment\PaymentDispatcher;
use Eccube\Service\Payment\PaymentMethodInterface;
use Eccube\Service\Payment\PaymentResult;
use Eccube\Service\PurchaseFlow\PurchaseContext;
use Eccube\Service\PurchaseFlow\PurchaseFlow;
use Symfony\Component\Form\FormInterface;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Eccube\Service\PurchaseFlow\PurchaseException;
use Eccube\Exception\ShoppingException;
use Plugin\Komoju42\Entity\KomojuOrder;
use Plugin\Komoju42\Entity\KomojuPay;
use Plugin\Komoju42\Entity\KomojuConfig;
use Plugin\Komoju42\Service\ConfigService;
use Plugin\Komoju42\Service\LogService;
use Plugin\Komoju42\Service\KomojuClientFactory;
use Plugin\Komoju42\Service\PendingReservationService;

class KomojuPayment implements PaymentMethodInterface{

    protected $eccubeConfig;
    protected $entityManager;
    protected $config_service;
    protected $log_service;
    protected $order_status_repo;
    protected $requestStack;
    protected $router;
    protected $client_factory;
    protected $reservations;
    // Assigned in __construct / setOrder. Declared so PHP 8.2+ does not
    // raise the "creation of dynamic property" deprecation, which becomes
    // an error in PHP 9.
    protected $purchase_flow;
    protected $Order;
    protected $form;

    /**
     * Komoju payment constructor
     * @param EccubeConfig $eccubeConfig
     * @param EntityManagerInterface $entityManager
     * @param PurchaseFlow $shoppingPurchaseFlow
     * @param OrderStatusRepository $order_status_repo
     * @param RequestStack $requestStack
     * @param ConfigService $configService
     * @param LogService $logService
     * @param UrlGeneratorInterface $router
     * @param KomojuClientFactory $clientFactory
     * @param PendingReservationService $pendingReservationService
     */

    public function __construct(
        EccubeConfig $eccubeConfig,
        EntityManagerInterface $entityManager,
        PurchaseFlow $shoppingPurchaseFlow,
        OrderStatusRepository $order_status_repo,
        RequestStack $requestStack,
        ConfigService $configService,
        LogService $logService,
        UrlGeneratorInterface $router,
        KomojuClientFactory $clientFactory,
        PendingReservationService $pendingReservationService
    ){
        $this->eccubeConfig = $eccubeConfig;
        $this->entityManager = $entityManager;
        $this->purchase_flow = $shoppingPurchaseFlow;
        $this->order_status_repo = $order_status_repo;
        $this->requestStack = $requestStack;
        $this->config_service = $configService;
        $this->log_service = $logService;
        $this->router = $router;
        $this->client_factory = $clientFactory;
        $this->reservations = $pendingReservationService;
    }
    /**
     * @return PaymentResult
     * @throws \Eccube\Service\PurchaseFlow\PurchaseException
     */
    public function verify(){
        $result = new PaymentResult();

        // Config row missing (plugin enabled but never saved) -> friendly
        // error instead of a raw 500 (core does not wrap verify() in try/catch).
        try {
            $config_data = $this->config_service->getConfigData($this->Order);
        } catch (\Exception $e) {
            $result->setSuccess(false);
            $result->setErrors([trans('komoju_payment.shopping.payment_failed')]);
            return $result;
        }
        if(empty($config_data['secret_key'])){
            $result->setSuccess(false);
            $result->setErrors([trans('komoju_payment.shopping.payment_failed')]);
            return $result;
        }

        $selectedPayment = $this->Order->getPayment();
        $komojuPay = $this->entityManager->getRepository(KomojuPay::class)
            ->findOneBy(['Payment' => $selectedPayment]);
        if(!$komojuPay){
            $result->setSuccess(false);
            $result->setErrors([trans('komoju_payment.shopping.payment_failed')]);
            return $result;
        }

        $Payment = $this->Order->getPayment();
        $min = $Payment->getRuleMin();
        $max = $Payment->getRuleMax();
        $total = $this->Order->getPaymentTotal();

        if(null !== $min && $total < $min){
            $result->setSuccess(false);
            $result->setErrors(['komoju_payment.shopping.verify.error.payment_total.too_small']);
            return $result;
        }
        if(null !== $max && $total > $max){
            $result->setSuccess(false);
            $result->setErrors(['komoju_payment.shopping.verify.error.payment_total.too_much']);
            return $result;
        }
        $result->setSuccess(true);
        return $result;
    }

    /**
     * @return PaymentDispatcher|null
     */
    public function apply(){
        $this->entityManager->lock($this->Order, \Doctrine\DBAL\LockMode::PESSIMISTIC_WRITE);
        $this->entityManager->refresh($this->Order);
        $currentStatus = $this->Order->getOrderStatus();
        if(!$currentStatus || $currentStatus->getId() != OrderStatus::PROCESSING){
            throw new ShoppingException(trans('komoju_payment.shopping.payment_pending'));
        }
        // Set order status to pending
        $OrderStatus = $this->order_status_repo->find(OrderStatus::PENDING);
        $this->Order->setOrderStatus($OrderStatus);

        // Prepare purchase flow
        $this->purchase_flow->prepare($this->Order, new PurchaseContext());

        // Config missing: prepare() already reserved stock, so roll back and
        // throw PurchaseException (the type core's checkout() catches).
        try {
            $config_data = $this->config_service->getConfigData($this->Order);
        } catch (\Exception $e) {
            $this->abortCheckout(trans('komoju_payment.shopping.payment_failed'));
        }
        $komoju_client = $this->client_factory->create($config_data['secret_key']);

        if(!$this->cancelPreviousSessions($komoju_client)){
            $this->abortCheckout(trans('komoju_payment.shopping.payment_failed'));
        }

        $total_amount = $this->Order->getPaymentTotal();
        $currency_code = $this->Order->getCurrencyCode();
        if(empty($currency_code)){
            $currency_code = "JPY";
        }

        $selectedPayment = $this->Order->getPayment();
        $komojuPay = $this->entityManager->getRepository(KomojuPay::class)
            ->findOneBy(['Payment' => $selectedPayment]);
        $enabled_methods = $komojuPay ? [$komojuPay->getName()] : [];
        $currentRequest = $this->requestStack->getCurrentRequest();
        $locale = ($currentRequest ? $currentRequest->getLocale() : null) ?: 'ja';

        $callbackToken = bin2hex(random_bytes(32));
        $callbackParams = ['state' => $callbackToken];
        $return_url = $this->router->generate('Komoju42_session_return', $callbackParams, UrlGeneratorInterface::ABSOLUTE_URL);
        $cancel_url = $this->router->generate('Komoju42_session_cancel', $callbackParams, UrlGeneratorInterface::ABSOLUTE_URL);

        $session_data = [
            'amount' => $total_amount,
            'currency' => $currency_code,
            'return_url' => $return_url,
            'cancel_url' => $cancel_url,
            'default_locale' => $locale,
            'payment_types' => $enabled_methods,
            // external_order_num goes inside payment_data and must be unique
            // per session (KOMOJU returns 422 if reused).
            'payment_data' => [
                'capture' => $config_data['capture_on'] ? 'auto' : 'manual',
                'external_order_num' => $this->generateUniqueOrderNumber($config_data),
            ],
            'metadata' => [
                'eccube_order_id' => (string)$this->Order->getId(),
            ],
        ];

        $session = $komoju_client->createSession($session_data);

        if(($komoju_client->getStatusCode() != 200 || empty($session['id'])) && $komoju_client->getLastErrorCode() === 'invalid_parameter'){
            $session_data['payment_data']['external_order_num'] = $this->generateUniqueOrderNumber($config_data);
            $session = $komoju_client->createSession($session_data);
        }

        if($komoju_client->getStatusCode() != 200 || empty($session['id']) || empty($session['session_url'])){
            $error = $komoju_client->getLastError() ?: trans('komoju_payment.shopping.payment_failed');
            $detail = $komoju_client->getLastErrorDetail();
            $this->log_service->writeLog("createSession", $this->Order->getId(), "failed: $error" . ($detail ? " ($detail)" : ""));
            $this->abortCheckout($error);
        }

        // Store session record
        $komoju_order = new KomojuOrder;
        $komoju_order->setOrder($this->Order);
        $komoju_order->setKomojuSessionId($session['id']);
        $komoju_order->setExpectedAmount($total_amount);
        $komoju_order->setExpectedCurrency($currency_code);
        $komoju_order->setCallbackTokenHash(hash('sha256', $callbackToken));
        $komoju_order->setCreatedAt(new \DateTime());
        $this->entityManager->persist($komoju_order);
        $this->entityManager->flush();
        $this->requestStack->getSession()->set(
            'komoju.callback.' . $session['id'],
            hash('sha256', $callbackToken)
        );
        $preOrderId = $this->Order->getPreOrderId();
        if($preOrderId){
            $Cart = $this->entityManager->getRepository(Cart::class)
                ->findOneBy(['pre_order_id' => $preOrderId]);
            if($Cart && $Cart->getId()){
                $this->requestStack->getSession()->set('komoju.callback_cart.' . $session['id'], [
                    'order_id' => $this->Order->getId(),
                    'cart_id' => $Cart->getId(),
                    'pre_order_id' => $preOrderId,
                ]);
            }
        }

        // Redirect to KOMOJU hosted payment page
        $session_url = $session['session_url'];

        $dispatcher = new PaymentDispatcher();
        $dispatcher->setResponse(new RedirectResponse($session_url));
        return $dispatcher;
    }
    /**
     * @return PaymentResult
     */
    public function checkout(){
        // In the sessions flow, checkout() is not called because apply() returns
        // a redirect response. The SessionReturnController handles finalization.
        // This method exists only to satisfy the PaymentMethodInterface contract.
        $result = new PaymentResult();
        $result->setSuccess(true);
        return $result;
    }

    /**
     * {@inheritdoc}
     */
    public function setFormType(FormInterface $form){
        $this->form = $form;
    }

    /**
     * {@inheritdoc}
     */
    public function setOrder(Order $order){
        $this->Order = $order;
    }

    /**
     * Release the stock and points reserved by prepare(), then surface the error
     * as the exception type core's checkout() renders to the shopper.
     *
     * @throws ShoppingException always
     */
    private function abortCheckout($message){
        $OrderStatus = $this->order_status_repo->find(OrderStatus::PROCESSING);
        $this->Order->setOrderStatus($OrderStatus);
        $this->purchase_flow->rollback($this->Order, new PurchaseContext());
        throw new ShoppingException($message);
    }

    /**
     * Each session is limited to the payment method chosen for it, so changing the
     * method needs a new session. Never open one while an earlier session can
     * still take money: a cancel request only queues cancellation of its payment.
     */
    private function cancelPreviousSessions($komoju_client){
        $priorOrders = $this->entityManager->getRepository(KomojuOrder::class)
            ->findBy(['Order' => $this->Order]);
        if(empty($priorOrders)){
            return true;
        }
        foreach($priorOrders as $prior){
            $sessionId = $prior->getKomojuSessionId();
            if(empty($sessionId) || $prior->isCaptured() || $prior->getCanceledAt()){
                continue;
            }
            try {
                $closed = $this->reservations->closeSession($komoju_client, $sessionId, $this->Order->getId())
                    ?? $this->reservations->fetchSession($komoju_client, $sessionId);
                if(!$this->reservations->isReleasable($closed)){
                    throw new \RuntimeException('a payment on the session can still complete.');
                }
                $prior->setCanceledAt(new \DateTime());
                $this->entityManager->persist($prior);
                $this->entityManager->flush();
            } catch (\Throwable $e) {
                $this->log_service->writeLog("cancelSession", $this->Order->getId(), "failed to cancel prior session $sessionId: " . $e->getMessage());
                return false;
            }
        }
        return true;
    }

    /**
     * Build a unique external_order_num, appending a per-attempt suffix on
     * retries so KOMOJU never sees a reused value.
     */
    private function generateUniqueOrderNumber($config_data){
        // external_order_num must be unique per session; KOMOJU rejects reuse.
        // It need not equal the EC-CUBE order id, so always append entropy.
        // The eccube_order_id is still sent in metadata for traceability.
        $baseNumber = rtrim($this->formatOrderNumber($config_data), '-');
        return $baseNumber . '-' . substr(bin2hex(random_bytes(4)), 0, 8);
    }

    private function formatOrderNumber($config_data){
        // Fixed, non-configurable format. {order_id} is the internal EC-CUBE
        // order id, which is always present and unique per order.
        return str_replace(
            ['{order_no}', '{order_id}'],
            [(string)$this->Order->getOrderNo(), (string)$this->Order->getId()],
            KomojuConfig::DEFAULT_ORDER_NUMBER_FORMAT
        );
    }
}
