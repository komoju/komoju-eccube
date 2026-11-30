<?php

namespace Tests\Komoju42\Controller;

use Doctrine\ORM\EntityManagerInterface;
use Eccube\Entity\Master\OrderStatus;
use Eccube\Entity\Order;
use Eccube\Repository\Master\OrderStatusRepository;
use Eccube\Repository\OrderRepository;
use Eccube\Service\OrderStateMachine;
use Plugin\Komoju42\Controller\Admin\OrderController;
use Plugin\Komoju42\Entity\KomojuOrder;
use Plugin\Komoju42\Repository\KomojuOrderRepository;
use Plugin\Komoju42\KomojuClient;
use Plugin\Komoju42\Service\ConfigService;
use Plugin\Komoju42\Service\KomojuClientFactory;
use Plugin\Komoju42\Service\LogService;
use Plugin\Komoju42\Service\MailExService;
use Symfony\Component\HttpFoundation\Request;
use PHPUnit\Framework\TestCase;

/**
 * Tests for the admin capture path in OrderController::charge():
 *   - capture is blocked when the KOMOJU-authorized amount != order total,
 *   - a successful capture records captured_amount on the KomojuOrder.
 */
class OrderControllerTest extends TestCase
{
    private $em;
    private $orderStateMachine;
    private $orderRepo;
    private $orderStatusRepo;
    private $komojuOrderRepo;
    private $configService;
    private $logService;
    private $mailExService;
    private $clientFactory;
    private $komojuClient;

    protected function setUp(): void
    {
        $this->em = $this->createMock(EntityManagerInterface::class);
        $this->orderStateMachine = $this->createMock(OrderStateMachine::class);
        $this->orderRepo = $this->createMock(OrderRepository::class);
        $this->orderStatusRepo = $this->createMock(OrderStatusRepository::class);
        $this->komojuOrderRepo = $this->createMock(KomojuOrderRepository::class);
        $this->configService = $this->createMock(ConfigService::class);
        $this->logService = $this->createMock(LogService::class);
        $this->mailExService = $this->createMock(MailExService::class);
        $this->clientFactory = $this->createMock(KomojuClientFactory::class);
        $this->komojuClient = $this->createMock(KomojuClient::class);
        // The admin page has no customer cart, so the shopping flow must never run.
        $this->purchaseFlow = $this->createMock(\Eccube\Service\PurchaseFlow\PurchaseFlow::class);
        $this->purchaseFlow->expects($this->never())->method('rollback');
        $this->stockProcessor = $this->createMock(\Eccube\Service\PurchaseFlow\Processor\StockReduceProcessor::class);
        $this->pointProcessor = $this->createMock(\Eccube\Service\PurchaseFlow\Processor\PointProcessor::class);

        $this->configService->method('getConfigData')->willReturn(['secret_key' => 'sk_test']);
        $this->clientFactory->method('create')->willReturn($this->komojuClient);
    }

    private function makeController(): TestableOrderController
    {
        return new TestableOrderController(
            $this->em,
            $this->orderStateMachine,
            $this->orderRepo,
            $this->orderStatusRepo,
            $this->komojuOrderRepo,
            $this->configService,
            $this->logService,
            $this->mailExService,
            $this->clientFactory,
            new \Plugin\Komoju42\Service\PendingReservationService($this->em, $this->purchaseFlow, $this->pointProcessor, $this->stockProcessor, $this->logService, $this->configService, $this->clientFactory)
        );
    }

    private function arrangeOrder(int $total): array
    {
        $status = new OrderStatus();
        $status->setId(OrderStatus::NEW);

        $order = new Order();
        $order->setId(2);
        $order->setOrderStatus($status);
        $order->setPaymentTotal($total);

        $komojuOrder = new KomojuOrder();
        $komojuOrder->setOrder($order);
        $komojuOrder->setKomojuPaymentId('pay_1');

        $this->orderRepo->method('find')->willReturn($order);
        $this->komojuOrderRepo->method('findOneBy')->willReturn($komojuOrder);

        return [$order, $komojuOrder];
    }

    public function testCaptureBlockedOnAmountMismatch()
    {
        [$order, $komojuOrder] = $this->arrangeOrder(7160);

        // KOMOJU authorized only 4080, order total is 7160.
        $this->komojuClient->method('getStatusCode')->willReturn(200);
        $this->komojuClient->method('getPayment')->willReturn([
            'status' => 'authorized',
            'amount' => 4080,
        ]);

        // Capture must NOT be attempted.
        $this->komojuClient->expects($this->never())->method('capturePayment');

        $this->logService->expects($this->once())
            ->method('writeLog')
            ->with('capture', 2, $this->stringContains('blocked'));

        $request = new Request();
        $request->request->set('_token', 'x');

        $controller = $this->makeController();
        $controller->charge($request, 2);

        $this->assertNull($komojuOrder->getCapturedAmount());
    }

    public function testCaptureRecordsCapturedAmountOnSuccess()
    {
        [$order, $komojuOrder] = $this->arrangeOrder(4080);

        $paidStatus = new OrderStatus();
        $paidStatus->setId(OrderStatus::PAID);
        $this->orderStatusRepo->method('find')->willReturn($paidStatus);

        $this->komojuClient->method('getStatusCode')->willReturn(200);
        // First getPayment() returns authorized+amount; capturePayment() returns captured.
        $this->komojuClient->method('getPayment')->willReturn([
            'status' => 'authorized',
            'amount' => 4080,
        ]);
        $this->komojuClient->method('capturePayment')->willReturn([
            'status' => 'captured',
            'captured_at' => '2026-06-26T11:32:00Z',
            'amount' => 4080,
        ]);

        $request = new Request();
        $request->request->set('_token', 'x');

        $controller = $this->makeController();
        $controller->charge($request, 2);

        $this->assertEquals(4080, $komojuOrder->getCapturedAmount());
        $this->assertNotNull($komojuOrder->getCapturedAt());
    }

    /**
     * Regression: the admin refund path and WebhookService both write refund_id,
     * and the webhook's compare-and-swap dedupe compares that column as a string.
     * If the two writers serialise the same refund set differently, the webhook
     * treats an already-recorded refund as new and logs a phantom entry. Both
     * paths must therefore agree byte-for-byte, whatever order KOMOJU returns.
     */
    public function testAdminAndWebhookAgreeOnRefundIdSerialisation()
    {
        // KOMOJU lists refunds newest-first; the admin path sees arrays and the
        // webhook sees objects, but the stored string must be identical.
        $adminPayload = [
            ['id' => 'ref_newest_9', 'amount' => 4500],
            ['id' => 'ref_oldest_3', 'amount' => 2000],
        ];
        $webhookPayload = [
            (object)['id' => 'ref_newest_9', 'amount' => 4500],
            (object)['id' => 'ref_oldest_3', 'amount' => 2000],
        ];

        $adminIds = [];
        foreach ($adminPayload as $r) {
            $adminIds[] = $r['id'];
        }

        $webhookIds = [];
        foreach ($webhookPayload as $r) {
            $webhookIds[] = $r->id;
        }

        $this->assertSame(
            KomojuOrder::canonicalRefundIds($adminIds),
            KomojuOrder::canonicalRefundIds($webhookIds),
            'admin refund and webhook must store the same refund_id for the same refunds'
        );
    }

    /**
     * @dataProvider captureNotSupportedCodes
     * Regression: pay_easy returns invalid_payment_type instead of not_capturable.
     * Both codes must surface the helpful 'not_capturable' explanation.
     */
    public function testCaptureFailureShowsHelpfulMessageForKnownNotCapturableCodes($errorCode)
    {
        [$order, $komojuOrder] = $this->arrangeOrder(4080);
        $komojuOrder->setKomojuPaymentId('pay_1');

        $this->komojuClient->method('getPayment')
            ->willReturn(['status' => 'authorized', 'amount' => 4080]);
        $this->komojuClient->method('getStatusCode')
            ->willReturnOnConsecutiveCalls(200, 422);
        $this->komojuClient->method('capturePayment')->willReturn(null);
        $this->komojuClient->method('getLastErrorCode')->willReturn($errorCode);
        $this->komojuClient->method('getLastError')
            ->willReturn(trans('komoju_payment.error.' . $errorCode));

        $this->logService->expects($this->once())->method('writeLog')
            ->with('capture', $order->getId(), "capture failed: $errorCode");

        $request = new Request();
        $request->request->set('_token', 'x');

        $controller = $this->makeController();
        $controller->charge($request, $order->getId());

        $expectedMsg = trans('komoju_payment.error.not_capturable');
        $this->assertContains($expectedMsg, $controller->adminErrors,
            "$errorCode must display the not_capturable explanation, not the raw error banner");
    }

    public function captureNotSupportedCodes(): array
    {
        return [
            'not_capturable'       => ['not_capturable'],
            'invalid_payment_type' => ['invalid_payment_type'],
        ];
    }

    // --- releaseReservation(): abandoned 決済処理中 orders ---

    private $purchaseFlow;
    private $stockProcessor;
    private $pointProcessor;

    private function arrangePendingOrder(int $komojuStatusCode = 200): array
    {
        $this->em->method('getConnection')->willReturn($this->createMock(\Doctrine\DBAL\Connection::class));
        $this->em->method('getRepository')->willReturn($this->komojuOrderRepo);
        $this->em->method('find')->willReturnCallback(function ($class, $id) {
            return (new OrderStatus())->setId($id);
        });
        $order = new Order();
        $order->setId(2);
        $order->setOrderStatus((new OrderStatus())->setId(OrderStatus::PENDING));
        $attempt = new KomojuOrder();
        $attempt->setOrder($order);
        $attempt->setKomojuSessionId('sess_1');
        $this->orderRepo->method('find')->willReturn($order);
        $this->komojuOrderRepo->method('findOneBy')->willReturn($attempt);
        $this->komojuClient->method('getStatusCode')->willReturn($komojuStatusCode);
        return [$order, $attempt];
    }

    private function release(): TestableOrderController
    {
        $controller = $this->makeController();
        $controller->releaseReservation(new Request([], ['_token' => 'x']), 2);
        return $controller;
    }

    public function testReleaseRestoresStockOfExpiredAbandonedSession()
    {
        [$order, $attempt] = $this->arrangePendingOrder();
        $this->komojuClient->method('getSession')->willReturn(['id' => 'sess_1', 'status' => 'pending', 'expired' => true, 'payment' => null]);
        $this->komojuClient->expects($this->never())->method('cancelSession');
        $this->stockProcessor->expects($this->once())->method('rollback')->with($order);
        $this->pointProcessor->expects($this->once())->method('rollback')->with($order);

        $controller = $this->release();

        $this->assertSame(OrderStatus::CANCEL, $order->getOrderStatus()->getId());
        $this->assertNotNull($attempt->getCanceledAt());
        $this->assertSame(['komoju_payment.admin.order.release_success'], $controller->adminSuccesses);
    }

    public function testReleaseClosesOpenSessionBeforeRestoringStock()
    {
        [$order] = $this->arrangePendingOrder();
        $closed = false;
        $this->komojuClient->expects($this->once())->method('cancelSession')->with('sess_1')
            ->willReturnCallback(function () use (&$closed) {
                $closed = true;
                return ['id' => 'sess_1', 'status' => 'cancelled', 'payment' => null];
            });
        $this->komojuClient->method('getSession')->willReturnCallback(function () use (&$closed) {
            return ['id' => 'sess_1', 'status' => $closed ? 'cancelled' : 'pending', 'expired' => false, 'payment' => null];
        });
        $this->stockProcessor->expects($this->once())->method('rollback')->with($order);

        $this->release();

        $this->assertSame(OrderStatus::CANCEL, $order->getOrderStatus()->getId());
    }

    public function testReleaseWaitsForWebhookWhilePaymentIsInFlight()
    {
        [$order, $attempt] = $this->arrangePendingOrder();
        $this->komojuClient->method('cancelSession')->willReturn(['id' => 'sess_1', 'status' => 'cancelled', 'payment' => ['status' => 'pending']]);
        $this->komojuClient->method('getSession')->willReturnOnConsecutiveCalls(
            ['id' => 'sess_1', 'status' => 'pending', 'expired' => false, 'payment' => ['status' => 'pending']],
            ['id' => 'sess_1', 'status' => 'cancelled', 'payment' => ['status' => 'pending']]
        );
        $this->stockProcessor->expects($this->never())->method('rollback');

        $controller = $this->release();

        $this->assertSame(OrderStatus::PENDING, $order->getOrderStatus()->getId());
        $this->assertNull($attempt->getCanceledAt());
        $this->assertSame(['komoju_payment.admin.order.release_waiting'], $controller->adminWarnings);
    }

    /** @dataProvider moneyTakenProvider */
    public function testReleaseNeverRestoresStockOfPaidSession($paymentStatus)
    {
        [$order] = $this->arrangePendingOrder();
        $this->komojuClient->method('getSession')->willReturn(['id' => 'sess_1', 'status' => 'completed', 'payment' => ['status' => $paymentStatus]]);
        $this->komojuClient->expects($this->never())->method('cancelSession');
        $this->stockProcessor->expects($this->never())->method('rollback');

        $controller = $this->release();

        $this->assertSame(OrderStatus::PENDING, $order->getOrderStatus()->getId());
        $this->assertSame(['komoju_payment.admin.order.error.release_paid'], $controller->adminErrors);
    }

    public function moneyTakenProvider(): array
    {
        return ['captured' => ['captured'], 'authorized' => ['authorized']];
    }

    public function testReleaseKeepsStockWhenKomojuIsUnreachable()
    {
        [$order] = $this->arrangePendingOrder(500);
        $this->komojuClient->method('getSession')->willReturn(null);
        $this->komojuClient->expects($this->never())->method('cancelSession');
        $this->stockProcessor->expects($this->never())->method('rollback');

        $controller = $this->release();

        $this->assertSame(OrderStatus::PENDING, $order->getOrderStatus()->getId());
        $this->assertSame(['komoju_payment.admin.order.error.release_failed'], $controller->adminErrors);
    }

    public function testReleaseRejectsOrdersThatAreNotAwaitingPayment()
    {
        [$order] = $this->arrangePendingOrder();
        $order->setOrderStatus((new OrderStatus())->setId(OrderStatus::NEW));
        $this->komojuClient->expects($this->never())->method('getSession');
        $this->stockProcessor->expects($this->never())->method('rollback');

        $controller = $this->release();

        $this->assertSame(['komoju_payment.admin.order.error.invalid_request'], $controller->adminErrors);
    }

    /** @dataProvider refundStockLogProvider */
    public function testRefundLogsStockRestoredOnlyWhenCancelTransitionSucceeds($canCancel, $applyThrows, $expectedLogs)
    {
        [$order, $attempt] = $this->arrangeOrder(4080);
        $order->setOrderStatus((new OrderStatus())->setId(OrderStatus::PAID));
        $attempt->setCapturedAt(new \DateTime('2026-11-01 00:00:00'));
        $attempt->setCapturedAmount(4080);
        $this->em->method('isOpen')->willReturn(true);
        $this->orderStatusRepo->method('find')->willReturn((new OrderStatus())->setId(OrderStatus::CANCEL));
        $this->orderStateMachine->method('can')->willReturn($canCancel);
        if ($applyThrows) {
            $this->orderStateMachine->method('apply')->willThrowException(new \RuntimeException('db error'));
        }
        $this->komojuClient->method('getStatusCode')->willReturn(200);
        $this->komojuClient->method('getPayment')->willReturn(['status' => 'captured', 'refunds' => []]);
        $this->komojuClient->method('refundPayment')->willReturn(['refunds' => [['id' => 'ref_1', 'amount' => 4080]]]);

        $logs = [];
        $this->logService->method('writeLog')->willReturnCallback(function ($api, $orderId, $msg, $protected = false) use (&$logs) {
            $logs[] = [$api, $orderId, $msg, $protected];
        });

        $req = new Request();
        $req->request->set('_token', 'x');
        $req->request->set('refund_option', KomojuOrder::REFUND_FULL);
        $this->makeController()->refund($req, 2);

        $this->assertSame($expectedLogs, $logs);
    }

    public function refundStockLogProvider(): array
    {
        return [
            'cancel succeeds' => [true, false, [
                ['refund', 2, 'refund successful (amount=4080)', true],
                ['refund', 2, 'order cancelled; stock and points restored', true],
            ]],
            'not cancellable (e.g. delivered)' => [false, false, [
                ['refund', 2, 'refund successful (amount=4080)', true],
            ]],
            'cancel transition throws' => [true, true, [
                ['refund', 2, 'refund successful (amount=4080)', true],
            ]],
        ];
    }
}

class TestableOrderController extends OrderController
{
    public array $adminErrors = [];

    public function addError($message, $type = 'front')
    {
        if ($type === 'admin') {
            $this->adminErrors[] = $message;
        }
    }

    public array $adminSuccesses = [];
    public array $adminWarnings = [];

    public function addSuccess($message, $type = 'front')
    {
        $this->adminSuccesses[] = $message;
    }

    public function addWarning($message, $type = 'front')
    {
        $this->adminWarnings[] = $message;
    }
}
