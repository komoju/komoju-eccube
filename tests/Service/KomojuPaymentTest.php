<?php

namespace Tests\Komoju42\Service;

use Plugin\Komoju42\Entity\KomojuPay;
use Plugin\Komoju42\Entity\KomojuOrder;
use Plugin\Komoju42\Service\ConfigService;
use Plugin\Komoju42\Service\LogService;
use Plugin\Komoju42\Service\KomojuClientFactory;
use Plugin\Komoju42\Service\Method\KomojuPayment;
use Plugin\Komoju42\KomojuClient;
use Plugin\Komoju42\Controller\SessionReturnController;
use Eccube\Entity\Cart;
use Eccube\Service\CartService;
use Eccube\Service\MailService;
use Eccube\Common\EccubeConfig;
use Eccube\Entity\Order;
use Eccube\Entity\Payment;
use Eccube\Entity\Master\OrderStatus;
use Eccube\Repository\Master\OrderStatusRepository;
use Eccube\Service\Payment\PaymentResult;
use Eccube\Service\PurchaseFlow\PurchaseFlow;
use Eccube\Service\PurchaseFlow\PurchaseException;
use Eccube\Exception\ShoppingException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use PHPUnit\Framework\TestCase;

class KomojuPaymentTest extends TestCase
{
    private $entityManager;
    private $configService;
    private $logService;
    private $clientFactory;
    private $orderStatusRepo;
    private $requestStack;
    private $router;
    private $purchaseFlow;
    private $payment;

    protected function setUp(): void
    {
        $this->entityManager = $this->createMock(\Doctrine\ORM\EntityManagerInterface::class);
        $this->configService = $this->createMock(ConfigService::class);
        $this->logService = $this->createMock(LogService::class);
        $this->clientFactory = $this->createMock(KomojuClientFactory::class);
        $this->orderStatusRepo = $this->createMock(OrderStatusRepository::class);
        $this->requestStack = new RequestStack(new Request());
        $this->router = $this->createMock(UrlGeneratorInterface::class);
        $this->purchaseFlow = $this->createMock(PurchaseFlow::class);

        $this->payment = new KomojuPayment(
            new EccubeConfig(),
            $this->entityManager,
            $this->purchaseFlow,
            $this->orderStatusRepo,
            $this->requestStack,
            $this->configService,
            $this->logService,
            $this->router,
            $this->clientFactory,
            new \Plugin\Komoju42\Service\PendingReservationService($this->entityManager, $this->purchaseFlow,
                $this->createMock(\Eccube\Service\PurchaseFlow\Processor\PointProcessor::class),
                $this->createMock(\Eccube\Service\PurchaseFlow\Processor\StockReduceProcessor::class),
                $this->logService, $this->configService, $this->clientFactory)
        );
    }

    private function makeOrder($paymentTotal = 1000, ?Payment $payment = null): Order
    {
        $order = new Order();
        $order->setId(1);
        $order->setPaymentTotal($paymentTotal);
        $order->setOrderNo('TEST-001');
        $order->setCurrencyCode('JPY');
        $status = new OrderStatus();
        $status->setId(OrderStatus::PROCESSING);
        $order->setOrderStatus($status);
        if ($payment) {
            $order->setPayment($payment);
        } else {
            $p = new Payment();
            $p->setId(10);
            $order->setPayment($p);
        }
        return $order;
    }

    // --- verify ---

    public function testVerifySuccess()
    {
        $order = $this->makeOrder(1000);
        $this->payment->setOrder($order);

        $this->configService->method('getConfigData')->willReturn(['secret_key' => 'sk_test']);

        $komojuPay = new KomojuPay();
        $komojuPay->setName('credit_card');

        $repo = $this->createMock(StubRepository::class);
        $repo->method('findOneBy')->willReturn($komojuPay);
        $this->entityManager->method('getRepository')->willReturn($repo);

        $result = $this->payment->verify();
        $this->assertTrue($result->getSuccess());
    }

    public function testVerifyNoSecretKey()
    {
        $order = $this->makeOrder();
        $this->payment->setOrder($order);

        $this->configService->method('getConfigData')->willReturn(['secret_key' => '']);

        $result = $this->payment->verify();
        $this->assertFalse($result->getSuccess());
        $this->assertNotEmpty($result->getErrors());
    }

    public function testVerifyNullSecretKey()
    {
        $order = $this->makeOrder();
        $this->payment->setOrder($order);

        $this->configService->method('getConfigData')->willReturn(['secret_key' => null]);

        $result = $this->payment->verify();
        $this->assertFalse($result->getSuccess());
    }

    public function testVerifyReturnsFailureWhenConfigMissing()
    {
        // Merchant enabled the plugin but never saved config: getConfigData()
        // throws. verify() must catch and return a failed PaymentResult, NOT
        // let the RuntimeException bubble up as an HTTP 500 on the confirm page.
        $order = $this->makeOrder();
        $this->payment->setOrder($order);

        $this->configService->method('getConfigData')
            ->willThrowException(new \RuntimeException('KOMOJU plugin configuration not found.'));

        $result = $this->payment->verify();
        $this->assertFalse($result->getSuccess());
        $this->assertNotEmpty($result->getErrors());
    }

    public function testVerifyNoKomojuPay()
    {
        $order = $this->makeOrder();
        $this->payment->setOrder($order);

        $this->configService->method('getConfigData')->willReturn(['secret_key' => 'sk_test']);

        $repo = $this->createMock(StubRepository::class);
        $repo->method('findOneBy')->willReturn(null);
        $this->entityManager->method('getRepository')->willReturn($repo);

        $result = $this->payment->verify();
        $this->assertFalse($result->getSuccess());
    }

    public function testVerifyBelowMinimum()
    {
        $payment = new Payment();
        $payment->setId(10);
        $payment->setRuleMin(500);
        $payment->setRuleMax(null);

        $order = $this->makeOrder(100, $payment);
        $this->payment->setOrder($order);

        $this->configService->method('getConfigData')->willReturn(['secret_key' => 'sk_test']);

        $komojuPay = new KomojuPay();
        $repo = $this->createMock(StubRepository::class);
        $repo->method('findOneBy')->willReturn($komojuPay);
        $this->entityManager->method('getRepository')->willReturn($repo);

        $result = $this->payment->verify();
        $this->assertFalse($result->getSuccess());
        $this->assertContains('komoju_payment.shopping.verify.error.payment_total.too_small', $result->getErrors());
    }

    public function testVerifyAboveMaximum()
    {
        $payment = new Payment();
        $payment->setId(10);
        $payment->setRuleMin(null);
        $payment->setRuleMax(500);

        $order = $this->makeOrder(1000, $payment);
        $this->payment->setOrder($order);

        $this->configService->method('getConfigData')->willReturn(['secret_key' => 'sk_test']);

        $komojuPay = new KomojuPay();
        $repo = $this->createMock(StubRepository::class);
        $repo->method('findOneBy')->willReturn($komojuPay);
        $this->entityManager->method('getRepository')->willReturn($repo);

        $result = $this->payment->verify();
        $this->assertFalse($result->getSuccess());
        $this->assertContains('komoju_payment.shopping.verify.error.payment_total.too_much', $result->getErrors());
    }

    public function testVerifyExactMinimumPasses()
    {
        $payment = new Payment();
        $payment->setId(10);
        $payment->setRuleMin(1000);
        $payment->setRuleMax(null);

        $order = $this->makeOrder(1000, $payment);
        $this->payment->setOrder($order);

        $this->configService->method('getConfigData')->willReturn(['secret_key' => 'sk_test']);

        $komojuPay = new KomojuPay();
        $repo = $this->createMock(StubRepository::class);
        $repo->method('findOneBy')->willReturn($komojuPay);
        $this->entityManager->method('getRepository')->willReturn($repo);

        $result = $this->payment->verify();
        $this->assertTrue($result->getSuccess());
    }

    public function testVerifyNullMinMaxPasses()
    {
        $payment = new Payment();
        $payment->setId(10);
        $payment->setRuleMin(null);
        $payment->setRuleMax(null);

        $order = $this->makeOrder(99999, $payment);
        $this->payment->setOrder($order);

        $this->configService->method('getConfigData')->willReturn(['secret_key' => 'sk_test']);

        $komojuPay = new KomojuPay();
        $repo = $this->createMock(StubRepository::class);
        $repo->method('findOneBy')->willReturn($komojuPay);
        $this->entityManager->method('getRepository')->willReturn($repo);

        $result = $this->payment->verify();
        $this->assertTrue($result->getSuccess());
    }

    // --- checkout ---

    public function testCheckoutReturnsSuccess()
    {
        $result = $this->payment->checkout();
        $this->assertTrue($result->getSuccess());
    }

    // --- apply ---

    public function testApplyRejectsOrderFinalizedWhileWaitingForLock()
    {
        $order = $this->makeOrder(2000);
        $this->payment->setOrder($order);
        $paid = new OrderStatus();
        $paid->setId(OrderStatus::PAID);
        $this->entityManager->method('refresh')->willReturnCallback(function ($entity) use ($order, $paid) {
            if ($entity === $order) {
                $entity->setOrderStatus($paid);
            }
        });
        $this->purchaseFlow->expects($this->never())->method('prepare');
        $this->clientFactory->expects($this->never())->method('create');

        $this->expectException(ShoppingException::class);
        $this->payment->apply();
    }

    public function testApplyRejectsPendingOrderWithoutPreparingAgain()
    {
        $order = $this->makeOrder(2000);
        $pending = new OrderStatus();
        $pending->setId(OrderStatus::PENDING);
        $order->setOrderStatus($pending);
        $this->payment->setOrder($order);
        $this->purchaseFlow->expects($this->never())->method('prepare');
        $this->clientFactory->expects($this->never())->method('create');

        $this->expectException(ShoppingException::class);
        $this->payment->apply();
    }

    public function testApplySuccess()
    {
        $order = $this->makeOrder(2000);
        $this->payment->setOrder($order);

        $pendingStatus = new OrderStatus();
        $pendingStatus->setId(OrderStatus::PENDING);

        $this->orderStatusRepo->method('find')->willReturn($pendingStatus);

        $this->configService->method('getConfigData')->willReturn([
            'secret_key' => 'sk_test',
            'capture_on' => true,
            'order_number_format' => null,
        ]);

        $komojuPay = new KomojuPay();
        $komojuPay->setName('credit_card');

        $repo = $this->createMock(StubRepository::class);
        $repo->method('findOneBy')->willReturn($komojuPay);
        $this->entityManager->method('getRepository')->willReturn($repo);

        $callbackStates = [];
        $this->router->method('generate')->willReturnCallback(
            function ($route, $params) use (&$callbackStates) {
                $callbackStates[] = $params['state'];
                return 'https://shop.test/return';
            }
        );

        $client = $this->createMock(KomojuClient::class);
        $client->method('createSession')->willReturn([
            'id' => 'ses_abc123',
            'session_url' => 'https://komoju.com/sessions/ses_abc123',
        ]);
        $client->method('getStatusCode')->willReturn(200);
        $this->clientFactory->method('create')->willReturn($client);

        $persistedAttempt = null;
        $this->entityManager->expects($this->atLeastOnce())->method('persist')
            ->willReturnCallback(function ($entity) use (&$persistedAttempt) {
                if ($entity instanceof KomojuOrder) {
                    $persistedAttempt = $entity;
                }
            });

        $dispatcher = $this->payment->apply();

        $this->assertNotNull($dispatcher);
        $response = $dispatcher->getResponse();
        $this->assertEquals('https://komoju.com/sessions/ses_abc123', $response->getTargetUrl());
        $this->assertCount(2, $callbackStates);
        $this->assertSame($callbackStates[0], $callbackStates[1]);
        $this->assertSame(2000, (int)$persistedAttempt->getExpectedAmount());
        $this->assertSame('JPY', $persistedAttempt->getExpectedCurrency());
        $expectedHash = hash('sha256', $callbackStates[0]);
        $this->assertSame($expectedHash, $persistedAttempt->getCallbackTokenHash());
        $this->assertSame(
            $expectedHash,
            $this->requestStack->getSession()->get('komoju.callback.ses_abc123')
        );
    }

    /** @dataProvider returnCartProvider */
    public function testApplyOnlyAuthorizesCleanupOfItsOriginalCart($sameCart)
    {
        $order = $this->makeOrder(2000);
        $order->setPreOrderId('checkout-1');
        $this->payment->setOrder($order);
        $this->orderStatusRepo->method('find')->willReturn((new OrderStatus())->setId(OrderStatus::PENDING));
        $this->configService->method('getConfigData')->willReturn(['secret_key' => 'sk_test', 'capture_on' => true]);
        $cart = $this->createMock(Cart::class);
        $cart->method('getId')->willReturn(84);
        $cart->method('getPreOrderId')->willReturn('checkout-1');
        $cartRepo = $this->createMock(StubRepository::class);
        $cartRepo->method('findOneBy')->with(['pre_order_id' => 'checkout-1'])->willReturn($cart);
        $paymentRepo = $this->createMock(StubRepository::class);
        $paymentRepo->method('findOneBy')->willReturn((new KomojuPay())->setName('credit_card'));
        $attempt = null;
        $attemptRepo = $this->createMock(StubRepository::class);
        $attemptRepo->method('findOneBy')->willReturnCallback(function () use (&$attempt) { return $attempt; });
        $this->entityManager->method('getRepository')->willReturnMap([
            [Cart::class, $cartRepo],
            [KomojuPay::class, $paymentRepo],
            [KomojuOrder::class, $attemptRepo],
        ]);
        $this->entityManager->method('persist')->willReturnCallback(function ($entity) use (&$attempt) {
            if ($entity instanceof KomojuOrder) {
                $attempt = $entity;
            }
        });
        $connection = $this->createMock(\Doctrine\DBAL\Connection::class);
        $this->entityManager->method('getConnection')->willReturn($connection);
        $state = null;
        $this->router->method('generate')->willReturnCallback(function ($route, $params) use (&$state) {
            $state = $params['state'];
            return 'https://shop.test/return';
        });
        $client = $this->createMock(KomojuClient::class);
        $client->method('createSession')->willReturn(['id' => 'session-bound-cart', 'session_url' => 'https://komoju.com/session-bound-cart']);
        $client->method('getSession')->willReturn([
            'id' => 'session-bound-cart', 'status' => 'completed', 'amount' => 2000, 'currency' => 'JPY',
            'payment' => ['id' => 'pay_1', 'status' => 'captured'],
        ]);
        $client->method('getStatusCode')->willReturn(200);
        $this->clientFactory->method('create')->willReturn($client);

        $this->payment->apply();
        $order->setOrderStatus((new OrderStatus())->setId(OrderStatus::PAID));
        $returnCart = $cart;
        if (!$sameCart) {
            $returnCart = $this->createMock(Cart::class);
            $returnCart->method('getId')->willReturn(85);
            $returnCart->method('getPreOrderId')->willReturn('checkout-1');
        }
        $cartService = $this->createMock(CartService::class);
        $cartService->method('getCart')->willReturn($returnCart);
        $cartService->expects($sameCart ? $this->once() : $this->never())->method('clear');
        $mailService = $this->createMock(MailService::class);
        $mailService->expects($this->never())->method('sendOrderMail');
        $controller = new SessionReturnController($this->entityManager, $this->configService, $this->logService,
            $this->purchaseFlow, $this->requestStack, $cartService, $this->clientFactory, $mailService,
            new \Plugin\Komoju42\Service\PendingReservationService($this->entityManager, $this->purchaseFlow,
                $this->createMock(\Eccube\Service\PurchaseFlow\Processor\PointProcessor::class),
                $this->createMock(\Eccube\Service\PurchaseFlow\Processor\StockReduceProcessor::class),
                $this->logService, $this->configService, $this->clientFactory));

        $response = $controller->sessionReturn(new Request(['session_id' => 'session-bound-cart', 'state' => $state]));

        $this->assertSame('/route/shopping_complete', $response->getTargetUrl());
    }

    public function returnCartProvider(): array
    {
        return ['original cart' => [true], 'replacement cart' => [false]];
    }

    public function testApplyCancelsPreviousPendingSessions()
    {
        // A prior, still-open session for this order must be cancelled at KOMOJU
        // before a new one is created, so an abandoned hosted-page URL cannot be
        // paid a second time.
        $order = $this->makeOrder(2000);
        $order->setId(77);
        $this->payment->setOrder($order);

        $pendingStatus = new OrderStatus();
        $pendingStatus->setId(OrderStatus::PENDING);
        $this->orderStatusRepo->method('find')->willReturn($pendingStatus);

        $this->configService->method('getConfigData')->willReturn([
            'secret_key' => 'sk_test',
            'capture_on' => true,
            'order_number_format' => null,
        ]);

        $komojuPay = new KomojuPay();
        $komojuPay->setName('credit_card');

        // A previous attempt: pending session, not captured, not cancelled.
        $priorOrder = new KomojuOrder();
        $priorOrder->setOrder($order);
        $priorOrder->setKomojuSessionId('ses_old_1');

        $repo = $this->createMock(StubRepository::class);
        $repo->method('findOneBy')->willReturn($komojuPay);
        $repo->method('findBy')->willReturn([$priorOrder]);
        $this->entityManager->method('getRepository')->willReturn($repo);

        $this->router->method('generate')->willReturn('https://shop.test/return');

        $client = $this->createMock(KomojuClient::class);
        // The old session must be cancelled, and KOMOJU must confirm nothing on it can be paid.
        $client->expects($this->once())->method('cancelSession')->with('ses_old_1')
            ->willReturn(['id' => 'ses_old_1', 'status' => 'cancelled', 'payment' => null]);
        $client->method('createSession')->willReturn([
            'id' => 'ses_new_2',
            'session_url' => 'https://komoju.com/sessions/ses_new_2',
        ]);
        $client->method('getStatusCode')->willReturn(200);
        $this->clientFactory->method('create')->willReturn($client);

        $this->payment->apply();

        // The prior KomojuOrder is marked cancelled locally too.
        $this->assertNotNull($priorOrder->getCanceledAt());
    }

    /** A cancel request only queues cancellation of a live payment: no second payable session. */
    public function testApplyDoesNotReplaceSessionWhilePriorPaymentCanStillComplete()
    {
        $order = $this->makeOrder(2000);
        $this->payment->setOrder($order);
        $this->orderStatusRepo->method('find')->willReturn((new OrderStatus())->setId(OrderStatus::PROCESSING));
        $this->configService->method('getConfigData')->willReturn(['secret_key' => 'sk_test', 'capture_on' => true]);

        $prior = new KomojuOrder();
        $prior->setOrder($order);
        $prior->setKomojuSessionId('ses_card');
        $repo = $this->createMock(StubRepository::class);
        $repo->method('findOneBy')->willReturn(new KomojuPay());
        $repo->method('findBy')->willReturn([$prior]);
        $this->entityManager->method('getRepository')->willReturn($repo);

        $client = $this->createMock(KomojuClient::class);
        $client->method('cancelSession')
            ->willReturn(['id' => 'ses_card', 'status' => 'cancelled', 'payment' => ['status' => 'pending']]);
        $client->method('getStatusCode')->willReturn(200);
        $client->expects($this->never())->method('createSession');
        $this->clientFactory->method('create')->willReturn($client);
        $this->purchaseFlow->expects($this->once())->method('rollback');

        $this->expectException(ShoppingException::class);
        try {
            $this->payment->apply();
        } finally {
            $this->assertNull($prior->getCanceledAt());
        }
    }

    public function testApplyStopsWhenPriorSessionCancellationFails()
    {
        $order = $this->makeOrder(2000);
        $this->payment->setOrder($order);
        $status = new OrderStatus();
        $status->setId(OrderStatus::PROCESSING);
        $this->orderStatusRepo->method('find')->willReturn($status);
        $this->configService->method('getConfigData')->willReturn([
            'secret_key' => 'sk_test',
            'capture_on' => true,
        ]);

        $pay = new KomojuPay();
        $prior = new KomojuOrder();
        $prior->setOrder($order);
        $prior->setKomojuSessionId('ses_open');
        $repo = $this->createMock(StubRepository::class);
        $repo->method('findOneBy')->willReturn($pay);
        $repo->method('findBy')->willReturn([$prior]);
        $this->entityManager->method('getRepository')->willReturn($repo);

        $client = $this->createMock(KomojuClient::class);
        $client->expects($this->once())->method('cancelSession')->with('ses_open');
        $client->method('getStatusCode')->willReturn(500);
        $client->expects($this->never())->method('createSession');
        $this->clientFactory->method('create')->willReturn($client);
        $this->purchaseFlow->expects($this->once())->method('rollback');

        $this->expectException(ShoppingException::class);
        try {
            $this->payment->apply();
        } finally {
            $this->assertNull($prior->getCanceledAt());
        }
    }

    public function testApplyDoesNotCancelCapturedOrCancelledSessions()
    {
        // Already-captured or already-cancelled prior sessions must be left
        // alone (no cancel call).
        $order = $this->makeOrder(2000);
        $order->setId(78);
        $this->payment->setOrder($order);

        $pendingStatus = new OrderStatus();
        $pendingStatus->setId(OrderStatus::PENDING);
        $this->orderStatusRepo->method('find')->willReturn($pendingStatus);

        $this->configService->method('getConfigData')->willReturn([
            'secret_key' => 'sk_test',
            'capture_on' => true,
            'order_number_format' => null,
        ]);

        $komojuPay = new KomojuPay();
        $komojuPay->setName('credit_card');

        $captured = new KomojuOrder();
        $captured->setOrder($order);
        $captured->setKomojuSessionId('ses_captured');
        $captured->setCapturedAt(new \DateTime());

        $alreadyCancelled = new KomojuOrder();
        $alreadyCancelled->setOrder($order);
        $alreadyCancelled->setKomojuSessionId('ses_cancelled');
        $alreadyCancelled->setCanceledAt(new \DateTime());

        $repo = $this->createMock(StubRepository::class);
        $repo->method('findOneBy')->willReturn($komojuPay);
        $repo->method('findBy')->willReturn([$captured, $alreadyCancelled]);
        $this->entityManager->method('getRepository')->willReturn($repo);

        $this->router->method('generate')->willReturn('https://shop.test/return');

        $client = $this->createMock(KomojuClient::class);
        $client->expects($this->never())->method('cancelSession');
        $client->method('createSession')->willReturn([
            'id' => 'ses_new_3',
            'session_url' => 'https://komoju.com/sessions/ses_new_3',
        ]);
        $client->method('getStatusCode')->willReturn(200);
        $this->clientFactory->method('create')->willReturn($client);

        $this->payment->apply();
    }

    public function testApplyThrowsShoppingExceptionWhenConfigMissing()
    {
        // If config disappears after prepare() reserved stock, apply() must
        // roll back and throw PurchaseException (the type core catches), never
        // let a raw RuntimeException escape as a 500 with stock left reserved.
        $order = $this->makeOrder(2000);
        $this->payment->setOrder($order);

        $pendingStatus = new OrderStatus();
        $pendingStatus->setId(OrderStatus::PENDING);
        $processingStatus = new OrderStatus();
        $processingStatus->setId(OrderStatus::PROCESSING);
        $this->orderStatusRepo->method('find')->willReturnCallback(function ($id) use ($pendingStatus, $processingStatus) {
            return $id === OrderStatus::PENDING ? $pendingStatus : $processingStatus;
        });

        $this->configService->method('getConfigData')
            ->willThrowException(new \RuntimeException('KOMOJU plugin configuration not found.'));

        // Order must be rolled back to PROCESSING before the exception.
        $this->purchaseFlow->expects($this->once())->method('rollback');

        $this->expectException(ShoppingException::class);
        $this->payment->apply();
    }

    public function testApplyApiFailureThrowsException()
    {
        $order = $this->makeOrder(2000);
        $this->payment->setOrder($order);

        $pendingStatus = new OrderStatus();
        $pendingStatus->setId(OrderStatus::PENDING);
        $processingStatus = new OrderStatus();
        $processingStatus->setId(OrderStatus::PROCESSING);

        $this->orderStatusRepo->method('find')->willReturnCallback(function ($id) use ($pendingStatus, $processingStatus) {
            return $id === OrderStatus::PENDING ? $pendingStatus : $processingStatus;
        });

        $this->configService->method('getConfigData')->willReturn([
            'secret_key' => 'sk_test',
            'capture_on' => true,
            'order_number_format' => null,
        ]);

        $komojuPay = new KomojuPay();
        $komojuPay->setName('credit_card');

        $repo = $this->createMock(StubRepository::class);
        $repo->method('findOneBy')->willReturn($komojuPay);
        $this->entityManager->method('getRepository')->willReturn($repo);

        $this->router->method('generate')->willReturn('https://shop.test/return');

        $client = $this->createMock(KomojuClient::class);
        $client->method('createSession')->willReturn([]);
        $client->method('getStatusCode')->willReturn(400);
        $client->method('getLastError')->willReturn('invalid_request');
        $this->clientFactory->method('create')->willReturn($client);

        $this->expectException(ShoppingException::class);
        $this->payment->apply();
    }

    public function testApplyApiFailureSurfacesErrorAndLogsDetail()
    {
        $order = $this->makeOrder(2000);
        $this->payment->setOrder($order);

        $pendingStatus = new OrderStatus();
        $pendingStatus->setId(OrderStatus::PENDING);
        $processingStatus = new OrderStatus();
        $processingStatus->setId(OrderStatus::PROCESSING);
        $this->orderStatusRepo->method('find')->willReturnCallback(function ($id) use ($pendingStatus, $processingStatus) {
            return $id === OrderStatus::PENDING ? $pendingStatus : $processingStatus;
        });

        $this->configService->method('getConfigData')->willReturn([
            'secret_key' => 'sk_test',
            'capture_on' => true,
            'order_number_format' => null,
        ]);

        $komojuPay = new KomojuPay();
        $komojuPay->setName('credit_card');
        $repo = $this->createMock(StubRepository::class);
        $repo->method('findOneBy')->willReturn($komojuPay);
        $this->entityManager->method('getRepository')->willReturn($repo);
        $this->router->method('generate')->willReturn('https://shop.test/return');

        $client = $this->createMock(KomojuClient::class);
        $client->method('createSession')->willReturn([]);
        $client->method('getStatusCode')->willReturn(422);
        $client->method('getLastError')->willReturn('パラメータの値が不正です。');
        $client->method('getLastErrorDetail')->willReturn('Payment data is invalid payment_data');

        $this->clientFactory->method('create')->willReturn($client);

        $this->logService->expects($this->once())
            ->method('writeLog')
            ->with('createSession', $this->anything(), $this->stringContains('Payment data is invalid'));

        try {
            $this->payment->apply();
            $this->fail('Expected ShoppingException');
        } catch (ShoppingException $e) {
            $this->assertSame('パラメータの値が不正です。', $e->getMessage());
        }
    }

    public function testApplySessionMissingUrlThrowsException()
    {
        $order = $this->makeOrder(2000);
        $this->payment->setOrder($order);

        $pendingStatus = new OrderStatus();
        $pendingStatus->setId(OrderStatus::PENDING);
        $processingStatus = new OrderStatus();
        $processingStatus->setId(OrderStatus::PROCESSING);
        $this->orderStatusRepo->method('find')->willReturnCallback(function ($id) use ($pendingStatus, $processingStatus) {
            return $id === OrderStatus::PENDING ? $pendingStatus : $processingStatus;
        });
        $this->configService->method('getConfigData')->willReturn([
            'secret_key' => 'sk_test',
            'capture_on' => true,
        ]);
        $komojuPay = new KomojuPay();
        $komojuPay->setName('credit_card');

        $repo = $this->createMock(StubRepository::class);
        $repo->method('findOneBy')->willReturn($komojuPay);
        $this->entityManager->method('getRepository')->willReturn($repo);
        $this->router->method('generate')->willReturn('https://shop.test/return');
        $client = $this->createMock(KomojuClient::class);
        $client->method('createSession')->willReturn(['id' => 'ses_missing_url']);
        $client->method('getStatusCode')->willReturn(200);
        $this->clientFactory->method('create')->willReturn($client);
        $this->purchaseFlow->expects($this->once())->method('rollback');

        $this->expectException(ShoppingException::class);
        $this->payment->apply();
    }

    public function testApplySessionMissingIdThrowsException()
    {
        $order = $this->makeOrder(2000);
        $this->payment->setOrder($order);

        $pendingStatus = new OrderStatus();
        $pendingStatus->setId(OrderStatus::PENDING);
        $processingStatus = new OrderStatus();
        $processingStatus->setId(OrderStatus::PROCESSING);

        $this->orderStatusRepo->method('find')->willReturnCallback(function ($id) use ($pendingStatus, $processingStatus) {
            return $id === OrderStatus::PENDING ? $pendingStatus : $processingStatus;
        });

        $this->configService->method('getConfigData')->willReturn([
            'secret_key' => 'sk_test',
            'capture_on' => false,
            'order_number_format' => null,
        ]);

        $komojuPay = new KomojuPay();
        $komojuPay->setName('konbini');

        $repo = $this->createMock(StubRepository::class);
        $repo->method('findOneBy')->willReturn($komojuPay);
        $this->entityManager->method('getRepository')->willReturn($repo);

        $this->router->method('generate')->willReturn('https://shop.test/return');

        $client = $this->createMock(KomojuClient::class);
        $client->method('createSession')->willReturn(['something' => 'but_no_id']);
        $client->method('getStatusCode')->willReturn(200);
        $client->method('getLastError')->willReturn(null);
        $this->clientFactory->method('create')->willReturn($client);

        $this->expectException(ShoppingException::class);
        $this->payment->apply();
    }

    public function testApplySendsCorrectPaymentType()
    {
        $order = $this->makeOrder(3000);
        $this->payment->setOrder($order);

        $pendingStatus = new OrderStatus();
        $this->orderStatusRepo->method('find')->willReturn($pendingStatus);

        $this->configService->method('getConfigData')->willReturn([
            'secret_key' => 'sk_test',
            'capture_on' => false,
            'order_number_format' => null,
        ]);

        $komojuPay = new KomojuPay();
        $komojuPay->setName('paypay');

        $repo = $this->createMock(StubRepository::class);
        $repo->method('findOneBy')->willReturn($komojuPay);
        $this->entityManager->method('getRepository')->willReturn($repo);

        $this->router->method('generate')->willReturn('https://shop.test/return');

        $client = $this->createMock(KomojuClient::class);
        $client->method('getStatusCode')->willReturn(200);
        $client->expects($this->once())
            ->method('createSession')
            ->with($this->callback(function ($data) {
                return $data['payment_types'] === ['paypay']
                    && $data['payment_data']['capture'] === 'manual'
                    && $data['amount'] === 3000
                    && $data['currency'] === 'JPY';
            }))
            ->willReturn(['id' => 'ses_1', 'session_url' => 'https://komoju.com/s/1']);
        $this->clientFactory->method('create')->willReturn($client);

        $this->payment->apply();
    }

    public function testApplyIgnoresStoredOrderNumberFormat()
    {
        // The order-number customization feature was removed: external_order_num
        // always uses the fixed ECC-{order_id} format regardless of any legacy
        // order_number_format value still stored in the DB. The internal order
        // id guarantees uniqueness per session.
        $order = $this->makeOrder(1000);
        $order->setOrderNo('ORD-999');
        $order->setId(55);
        $this->payment->setOrder($order);

        $pendingStatus = new OrderStatus();
        $this->orderStatusRepo->method('find')->willReturn($pendingStatus);

        $this->configService->method('getConfigData')->willReturn([
            'secret_key' => 'sk_test',
            'capture_on' => true,
            // Legacy value that must be ignored.
            'order_number_format' => 'SHOP-{order_no}',
        ]);

        $komojuPay = new KomojuPay();
        $komojuPay->setName('credit_card');

        $repo = $this->createMock(StubRepository::class);
        $repo->method('findOneBy')->willReturn($komojuPay);
        $this->entityManager->method('getRepository')->willReturn($repo);

        $this->router->method('generate')->willReturn('https://shop.test/return');

        $client = $this->createMock(KomojuClient::class);
        $client->method('getStatusCode')->willReturn(200);
        $client->expects($this->once())
            ->method('createSession')
            ->with($this->callback(function ($data) {
                return preg_match('/^ECC-55-[0-9a-f]+$/', $data['payment_data']['external_order_num']) === 1;
            }))
            ->willReturn(['id' => 'ses_1', 'session_url' => 'https://komoju.com/s/1']);
        $this->clientFactory->method('create')->willReturn($client);

        $this->payment->apply();
    }

    public function testApplyDefaultCurrencyWhenEmpty()
    {
        $order = $this->makeOrder(1000);
        $order->setCurrencyCode('');
        $this->payment->setOrder($order);

        $pendingStatus = new OrderStatus();
        $this->orderStatusRepo->method('find')->willReturn($pendingStatus);

        $this->configService->method('getConfigData')->willReturn([
            'secret_key' => 'sk_test',
            'capture_on' => true,
            'order_number_format' => null,
        ]);

        $komojuPay = new KomojuPay();
        $komojuPay->setName('credit_card');

        $repo = $this->createMock(StubRepository::class);
        $repo->method('findOneBy')->willReturn($komojuPay);
        $this->entityManager->method('getRepository')->willReturn($repo);

        $this->router->method('generate')->willReturn('https://shop.test/return');

        $client = $this->createMock(KomojuClient::class);
        $client->method('getStatusCode')->willReturn(200);
        $client->expects($this->once())
            ->method('createSession')
            ->with($this->callback(function ($data) {
                return $data['currency'] === 'JPY';
            }))
            ->willReturn(['id' => 'ses_1', 'session_url' => 'https://komoju.com/s/1']);
        $this->clientFactory->method('create')->willReturn($client);

        $this->payment->apply();
    }

    // --- generateUniqueOrderNumber (retry suffix) ---

    public function testApplyFirstAttemptUsesBaseOrderNumber()
    {
        $order = $this->makeOrder(1000);
        $order->setOrderNo('100');
        $this->payment->setOrder($order);

        $pendingStatus = new OrderStatus();
        $pendingStatus->setId(OrderStatus::PENDING);
        $this->orderStatusRepo->method('find')->willReturn($pendingStatus);

        $this->configService->method('getConfigData')->willReturn([
            'secret_key' => 'sk_test',
            'capture_on' => true,
            'order_number_format' => null,
        ]);

        $komojuPay = new KomojuPay();
        $komojuPay->setName('paypay');

        $repo = $this->createMock(StubRepository::class);
        $repo->method('findOneBy')->willReturn($komojuPay);
        $repo->method('count')->willReturn(0);
        $this->entityManager->method('getRepository')->willReturn($repo);
        $this->router->method('generate')->willReturn('https://shop.test/return');

        $client = $this->createMock(KomojuClient::class);
        $client->method('getStatusCode')->willReturn(200);
        $client->expects($this->once())
            ->method('createSession')
            ->with($this->callback(function ($data) {
                return preg_match('/^ECC-1-[0-9a-f]+$/', $data['payment_data']['external_order_num']) === 1;
            }))
            ->willReturn(['id' => 'ses_1', 'session_url' => 'https://komoju.com/s/1']);
        $this->clientFactory->method('create')->willReturn($client);

        $this->payment->apply();
    }

    public function testApplyRetryAppendsCountSuffix()
    {
        $order = $this->makeOrder(1000);
        $order->setOrderNo('100');
        $this->payment->setOrder($order);

        $pendingStatus = new OrderStatus();
        $pendingStatus->setId(OrderStatus::PENDING);
        $this->orderStatusRepo->method('find')->willReturn($pendingStatus);

        $this->configService->method('getConfigData')->willReturn([
            'secret_key' => 'sk_test',
            'capture_on' => true,
            'order_number_format' => null,
        ]);

        $komojuPay = new KomojuPay();
        $komojuPay->setName('paypay');

        $repo = $this->createMock(StubRepository::class);
        $repo->method('findOneBy')->willReturn($komojuPay);
        $repo->method('count')->willReturn(1); // one previous attempt
        $this->entityManager->method('getRepository')->willReturn($repo);
        $this->router->method('generate')->willReturn('https://shop.test/return');

        $client = $this->createMock(KomojuClient::class);
        $client->method('getStatusCode')->willReturn(200);
        $client->expects($this->once())
            ->method('createSession')
            ->with($this->callback(function ($data) {
                // Fixed base ECC-{order_id} (id 1), then random retry token,
                // e.g. "ECC-1-a1b2c".
                return preg_match('/^ECC-1-[0-9a-f]+$/', $data['payment_data']['external_order_num']) === 1;
            }))
            ->willReturn(['id' => 'ses_1', 'session_url' => 'https://komoju.com/s/1']);
        $this->clientFactory->method('create')->willReturn($client);

        $this->payment->apply();
    }

    public function testApplyMultipleRetriesIncrementSuffix()
    {
        $order = $this->makeOrder(1000);
        $order->setOrderNo('100');
        $this->payment->setOrder($order);

        $pendingStatus = new OrderStatus();
        $pendingStatus->setId(OrderStatus::PENDING);
        $this->orderStatusRepo->method('find')->willReturn($pendingStatus);

        $this->configService->method('getConfigData')->willReturn([
            'secret_key' => 'sk_test',
            'capture_on' => true,
            'order_number_format' => null,
        ]);

        $komojuPay = new KomojuPay();
        $komojuPay->setName('paypay');

        $repo = $this->createMock(StubRepository::class);
        $repo->method('findOneBy')->willReturn($komojuPay);
        $repo->method('count')->willReturn(3); // three previous attempts
        $this->entityManager->method('getRepository')->willReturn($repo);
        $this->router->method('generate')->willReturn('https://shop.test/return');

        $client = $this->createMock(KomojuClient::class);
        $client->method('getStatusCode')->willReturn(200);
        $client->expects($this->once())
            ->method('createSession')
            ->with($this->callback(function ($data) {
                // Fixed base ECC-{order_id} (id 1), then random retry token,
                // e.g. "ECC-1-a1b2c".
                return preg_match('/^ECC-1-[0-9a-f]+$/', $data['payment_data']['external_order_num']) === 1;
            }))
            ->willReturn(['id' => 'ses_1', 'session_url' => 'https://komoju.com/s/1']);
        $this->clientFactory->method('create')->willReturn($client);

        $this->payment->apply();
    }

    public function testApplyRetryUsesFixedFormatBase()
    {
        // A retry uses the fixed base ECC-{order_id} (customization removed)
        // and only appends a random token AFTER the base, e.g.
        // "ECC-55" -> "ECC-55-a1b2c". Any legacy order_number_format is ignored.
        $order = $this->makeOrder(1000);
        $order->setOrderNo('100');
        $order->setId(55);
        $this->payment->setOrder($order);

        $pendingStatus = new OrderStatus();
        $pendingStatus->setId(OrderStatus::PENDING);
        $this->orderStatusRepo->method('find')->willReturn($pendingStatus);

        $this->configService->method('getConfigData')->willReturn([
            'secret_key' => 'sk_test',
            'capture_on' => true,
            // Legacy value that must be ignored.
            'order_number_format' => 'SHOP-{order_no}',
        ]);

        $komojuPay = new KomojuPay();
        $komojuPay->setName('paypay');

        $repo = $this->createMock(StubRepository::class);
        $repo->method('findOneBy')->willReturn($komojuPay);
        $repo->method('count')->willReturn(1); // one previous attempt -> retry
        $this->entityManager->method('getRepository')->willReturn($repo);
        $this->router->method('generate')->willReturn('https://shop.test/return');

        $client = $this->createMock(KomojuClient::class);
        $client->method('getStatusCode')->willReturn(200);
        $client->expects($this->once())
            ->method('createSession')
            ->with($this->callback(function ($data) {
                // Fixed base preserved, then "-<token>" appended.
                return preg_match('/^ECC-55-[0-9a-f]+$/', $data['payment_data']['external_order_num']) === 1;
            }))
            ->willReturn(['id' => 'ses_1', 'session_url' => 'https://komoju.com/s/1']);
        $this->clientFactory->method('create')->willReturn($client);

        $this->payment->apply();
    }

    public function testApplyRetriesOnceOnInvalidParameter()
    {
        $order = $this->makeOrder(1000);
        $order->setOrderNo('100');
        $this->payment->setOrder($order);

        $pendingStatus = new OrderStatus();
        $pendingStatus->setId(OrderStatus::PENDING);
        $this->orderStatusRepo->method('find')->willReturn($pendingStatus);

        $this->configService->method('getConfigData')->willReturn([
            'secret_key' => 'sk_test',
            'capture_on' => true,
            'order_number_format' => null,
        ]);

        $komojuPay = new KomojuPay();
        $komojuPay->setName('paypay');

        $repo = $this->createMock(StubRepository::class);
        $repo->method('findOneBy')->willReturn($komojuPay);
        $repo->method('count')->willReturn(0);
        $this->entityManager->method('getRepository')->willReturn($repo);
        $this->router->method('generate')->willReturn('https://shop.test/return');

        $client = $this->createMock(KomojuClient::class);
        $client->method('getLastErrorCode')->willReturn('invalid_parameter');
        $client->method('getStatusCode')->willReturnOnConsecutiveCalls(422, 200);
        $numbers = [];
        $client->expects($this->exactly(2))
            ->method('createSession')
            ->with($this->callback(function ($data) use (&$numbers) {
                $numbers[] = $data['payment_data']['external_order_num'];
                return true;
            }))
            ->willReturnOnConsecutiveCalls(
                [],
                ['id' => 'ses_1', 'session_url' => 'https://komoju.com/s/1']
            );
        $this->clientFactory->method('create')->willReturn($client);

        $this->payment->apply();

        $this->assertCount(2, $numbers);
        $this->assertNotEquals($numbers[0], $numbers[1]);
    }
}
