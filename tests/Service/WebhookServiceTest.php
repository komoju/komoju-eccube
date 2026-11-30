<?php

namespace Tests\Komoju42\Service;

use Plugin\Komoju42\Entity\KomojuLog;
use Plugin\Komoju42\Entity\KomojuOrder;
use Plugin\Komoju42\Service\LogService;
use Plugin\Komoju42\Service\WebhookService;
use Eccube\Entity\Master\OrderStatus;
use Eccube\Entity\Order;
use Eccube\Service\MailService;
use Eccube\Service\OrderStateMachine;
use Eccube\Service\PurchaseFlow\Processor\PointProcessor;
use Eccube\Service\PurchaseFlow\Processor\StockReduceProcessor;
use Plugin\Komoju42\Service\MailExService;
use Plugin\Komoju42\Service\PendingReservationService;
use PHPUnit\Framework\TestCase;

class WebhookServiceTest extends TestCase
{
    private $entityManager;
    private $orderStateMachine;
    private $logService;
    private $komojuOrderRepo;
    private $connection;
    private $purchaseFlow;
    private $pointProcessor;
    private $stockReduceProcessor;
    private $mailService;
    private $reservations;
    private $mailExService;
    private $service;

    protected function setUp(): void
    {
        $this->entityManager = $this->createMock(\Doctrine\ORM\EntityManagerInterface::class);
        $this->orderStateMachine = $this->createMock(OrderStateMachine::class);
        $this->logService = $this->createMock(LogService::class);
        $this->purchaseFlow = $this->createMock(\Eccube\Service\PurchaseFlow\PurchaseFlow::class);
        $this->pointProcessor = $this->createMock(PointProcessor::class);
        $this->stockReduceProcessor = $this->createMock(StockReduceProcessor::class);
        $this->mailService = $this->createMock(MailService::class);
        $this->mailExService = $this->createMock(MailExService::class);
        $this->komojuOrderRepo = $this->createMock(StubRepository::class);
        // Session lookups are stubbed per test; isReleasable() keeps its real rule.
        $this->reservations = $this->getMockBuilder(PendingReservationService::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['sessionFor'])
            ->getMock();

        // The refund path performs an atomic compare-and-swap UPDATE via the
        // DBAL connection and logs only when it affects >= 1 row. Default the
        // connection so that the CAS "claims" the refund (affected = 1); tests
        // that exercise the duplicate/no-op case override this to return 0.
        $this->connection = $this->createMock(\Doctrine\DBAL\Connection::class);
        $this->connection->method('executeStatement')->willReturn(1);
        $this->entityManager->method('getConnection')->willReturn($this->connection);

        $productStockRepo = $this->createMock(StubRepository::class);

        $this->entityManager->method('getRepository')
            ->willReturnCallback(function ($class) use ($productStockRepo) {
                if ($class === KomojuOrder::class) {
                    return $this->komojuOrderRepo;
                }
                return $productStockRepo;
            });

        $this->service = new WebhookService(
            $this->entityManager,
            $this->orderStateMachine,
            $this->logService,
            $this->purchaseFlow,
            $this->pointProcessor,
            $this->stockReduceProcessor,
            $this->mailService,
            $this->reservations,
            $this->mailExService
        );
    }

    private function makeWebhookObject($paymentId, $extras = [])
    {
        $data = (object) array_merge(['id' => $paymentId], $extras);
        return (object) ['data' => $data];
    }

    /**
     * A well-formed refund event, shaped like KOMOJU's payment payload: every
     * refund names this payment and its currency, and amount_refunded is the
     * refund total.
     */
    private function refundEvent($paymentId, array $refunds, $extras = [])
    {
        $total = 0;
        $entries = [];
        foreach ($refunds as $refund) {
            $entries[] = (object) array_merge(['payment' => $paymentId, 'currency' => 'JPY'], (array) $refund);
            $total += $refund->amount;
        }
        return $this->makeWebhookObject($paymentId, array_merge([
            'currency' => 'JPY',
            'amount_refunded' => $total,
            'refunds' => $entries,
        ], $extras));
    }

    // --- paymentCaptured ---

    public function testCapturedNoOrder()
    {
        $this->komojuOrderRepo->method('findOneBy')->willReturn(null);
        $this->logService->expects($this->once())->method('writeLog');
        $this->entityManager->expects($this->never())->method('persist');
        $this->mailService->expects($this->never())->method('sendOrderMail');

        $this->service->paymentCaptured($this->makeWebhookObject('pay_1'));
    }

    public function testCapturedAlreadyCaptured()
    {
        $komojuOrder = new KomojuOrder();
        $komojuOrder->setCapturedAt(new \DateTime());

        $this->komojuOrderRepo->method('findOneBy')->willReturn($komojuOrder);
        $this->entityManager->expects($this->never())->method('persist');
        $this->mailService->expects($this->never())->method('sendOrderMail');

        $this->service->paymentCaptured($this->makeWebhookObject('pay_1'));
    }

    public function testCapturedReplayDoesNotReviveCancelledOrder()
    {
        $cancelled = new OrderStatus();
        $cancelled->setId(OrderStatus::CANCEL);
        $order = new Order();
        $order->setId(42);
        $order->setOrderStatus($cancelled);

        $attempt = new KomojuOrder();
        $attempt->setOrder($order);
        $attempt->setKomojuPaymentId('pay_refunded');
        $attempt->setCapturedAt(new \DateTime('2026-01-01T00:00:00Z'));
        $this->komojuOrderRepo->method('findOneBy')->willReturn($attempt);
        $this->purchaseFlow->expects($this->never())->method('commit');
        $this->mailService->expects($this->never())->method('sendOrderMail');

        $this->service->paymentCaptured($this->makeWebhookObject('pay_refunded', [
            'captured_at' => '2026-01-01T00:00:00Z',
        ]));

        $this->assertSame(OrderStatus::CANCEL, $order->getOrderStatus()->getId());
    }

    public function testCapturedSuccess()
    {
        $orderStatus = new OrderStatus();
        $orderStatus->setId(OrderStatus::PROCESSING);

        $eccubeOrder = new Order();
        $eccubeOrder->setId(99);
        $eccubeOrder->setOrderStatus($orderStatus);

        $komojuOrder = new KomojuOrder();
        $komojuOrder->setOrder($eccubeOrder);

        $this->komojuOrderRepo->method('findOneBy')->willReturn($komojuOrder);

        $paidStatus = new OrderStatus();
        $paidStatus->setId(OrderStatus::PAID);

        $statusRepo = $this->createMock(StubRepository::class);
        $statusRepo->method('find')->willReturn($paidStatus);

        $this->entityManager = $this->createMock(\Doctrine\ORM\EntityManagerInterface::class);
        $this->entityManager->method('getConnection')->willReturn($this->connection);
        $this->entityManager->method('getRepository')
            ->willReturnCallback(function ($class) use ($statusRepo) {
                if ($class === OrderStatus::class) {
                    return $statusRepo;
                }
                if ($class === KomojuOrder::class) {
                    return $this->komojuOrderRepo;
                }
                return $this->createMock(StubRepository::class);
            });

        $this->service = new WebhookService($this->entityManager, $this->orderStateMachine, $this->logService, $this->purchaseFlow, $this->pointProcessor, $this->stockReduceProcessor, $this->mailService, $this->reservations, $this->mailExService);
        $this->connection->expects($this->exactly(2))->method('commit');
        $this->purchaseFlow->expects($this->once())->method('commit')->with($eccubeOrder);
        $this->mailService->expects($this->once())->method('sendOrderMail')->with($eccubeOrder)
            ->willReturnCallback(function ($order) use ($paidStatus) {
                $this->assertSame($paidStatus, $order->getOrderStatus());
                $this->assertNotNull($order->getPaymentDate());
            });

        $object = $this->makeWebhookObject('pay_1', ['captured_at' => '2024-01-15T10:00:00Z']);

        $this->service->paymentCaptured($object);
        $this->service->paymentCaptured($object);

        $this->assertTrue($komojuOrder->isCaptured());
        $this->assertSame(OrderStatus::PAID, $eccubeOrder->getOrderStatus()->getId());
        $this->assertNotNull($eccubeOrder->getPaymentDate());
    }

    public function testCapturedDoesNotCommitWhenFinalizationAlreadyClaimed()
    {
        // Another path (customer return / duplicate delivery) already finalized
        // the order: the atomic claim UPDATE affects 0 rows, so this webhook
        // must NOT run the non-idempotent purchase-flow commit again.
        $orderStatus = new OrderStatus();
        $orderStatus->setId(OrderStatus::PROCESSING);

        $eccubeOrder = new Order();
        $eccubeOrder->setId(99);
        $eccubeOrder->setOrderStatus($orderStatus);

        $komojuOrder = new KomojuOrder();
        $komojuOrder->setOrder($eccubeOrder);

        $this->komojuOrderRepo->method('findOneBy')->willReturn($komojuOrder);

        $paidStatus = new OrderStatus();
        $paidStatus->setId(OrderStatus::PAID);
        $statusRepo = $this->createMock(StubRepository::class);
        $statusRepo->method('find')->willReturn($paidStatus);

        // Fresh EM mock so the CAS returns 0 (finalization already claimed).
        $em = $this->createMock(\Doctrine\ORM\EntityManagerInterface::class);
        $em->method('getRepository')->willReturnCallback(function ($class) use ($statusRepo) {
            if ($class === OrderStatus::class) return $statusRepo;
            if ($class === KomojuOrder::class) return $this->komojuOrderRepo;
            return $this->createMock(StubRepository::class);
        });
        $conn = $this->createMock(\Doctrine\DBAL\Connection::class);
        $conn->method('executeStatement')->willReturn(0);
        $em->method('getConnection')->willReturn($conn);

        $this->purchaseFlow->expects($this->never())->method('commit');
        $this->mailService->expects($this->never())->method('sendOrderMail');

        $this->service = new WebhookService($em, $this->orderStateMachine, $this->logService, $this->purchaseFlow, $this->pointProcessor, $this->stockReduceProcessor, $this->mailService, $this->reservations, $this->mailExService);

        $object = $this->makeWebhookObject('pay_1', ['captured_at' => '2024-01-15T10:00:00Z']);
        $this->service->paymentCaptured($object);

        // Still records the capture + marks the order PAID (terminal state).
        $this->assertTrue($komojuOrder->isCaptured());
        $this->assertSame(OrderStatus::PAID, $eccubeOrder->getOrderStatus()->getId());
    }

    public function testCapturedNoEccubeOrder()
    {
        $komojuOrder = new KomojuOrder();

        $this->komojuOrderRepo->method('findOneBy')->willReturn($komojuOrder);
        $this->logService->expects($this->once())->method('writeLog');
        $this->mailService->expects($this->never())->method('sendOrderMail');

        $object = $this->makeWebhookObject('pay_1', ['captured_at' => '2024-01-15T10:00:00Z']);
        $this->service->paymentCaptured($object);

        $this->assertTrue($komojuOrder->isCaptured());
    }

    // --- paymentRefunded ---

    public function testRefundedEmptyRefunds()
    {
        $object = $this->refundEvent('pay_1', []);

        $this->logService->expects($this->once())->method('writeLog');
        $this->entityManager->expects($this->never())->method('persist');

        $this->service->paymentRefunded($object);
    }

    public function testRefundedNoOrder()
    {
        $object = $this->refundEvent('pay_1', [(object)['id' => 'ref_1', 'amount' => 100]]);

        $this->komojuOrderRepo->method('findOneBy')->willReturn(null);
        $this->logService->expects($this->once())->method('writeLog');

        $this->service->paymentRefunded($object);
    }

    /**
     * Each case starts from a full refund of a captured 1000 JPY payment, which
     * would otherwise cancel the order, and breaks one rule.
     *
     * @dataProvider malformedRefundEventProvider
     */
    public function testRefundedRejectsMalformedEvent(callable $break, string $expectedLog)
    {
        $orderStatus = new OrderStatus();
        $orderStatus->setId(OrderStatus::PAID);
        $eccubeOrder = new Order();
        $eccubeOrder->setId(70);
        $eccubeOrder->setPaymentTotal(1000);
        $eccubeOrder->setOrderStatus($orderStatus);

        $komojuOrder = new KomojuOrder();
        $komojuOrder->setOrder($eccubeOrder);
        $komojuOrder->setKomojuPaymentId('pay_bad');
        $komojuOrder->setCapturedAmount(1000);
        $komojuOrder->setExpectedAmount(1000);
        $komojuOrder->setExpectedCurrency('JPY');
        $this->komojuOrderRepo->method('findOneBy')->willReturn($komojuOrder);

        $this->orderStateMachine->method('can')->willReturn(true);
        $this->orderStateMachine->expects($this->never())->method('apply');
        $this->connection->expects($this->never())->method('executeStatement');
        $this->logService->expects($this->once())->method('writeLog')
            ->with('webhook[refund]', 70, $expectedLog);

        $object = $this->refundEvent('pay_bad', [(object)['id' => 'ref_1', 'amount' => 1000]], ['amount' => 1000]);
        $break($object->data);

        $this->service->paymentRefunded($object);

        $this->assertEquals(0, $komojuOrder->getRefundedAmount());
        $this->assertSame(OrderStatus::PAID, $eccubeOrder->getOrderStatus()->getId());
    }

    public function malformedRefundEventProvider(): array
    {
        $invalid = 'rejected: invalid refund entry';
        $setRefund = function ($field, $value) {
            return function ($data) use ($field, $value) { $data->refunds[0]->$field = $value; };
        };
        return [
            'payment currency differs from session' => [function ($data) {
                $data->currency = 'USD';
                foreach ($data->refunds as $refund) { $refund->currency = 'USD'; }
            }, 'rejected: currency mismatch'],
            'payment amount differs from session' => [function ($data) { $data->amount = 999; }, 'rejected: amount mismatch'],
            'refund for another payment' => [$setRefund('payment', 'pay_other'), 'rejected: refund payment mismatch'],
            'refund missing payment' => [function ($data) { unset($data->refunds[0]->payment); }, 'rejected: refund payment mismatch'],
            'object refund payment' => [$setRefund('payment', (object)['id' => 'pay_bad']), 'rejected: refund payment mismatch'],
            'refund currency differs' => [$setRefund('currency', 'USD'), 'rejected: refund currency mismatch'],
            'object refund currency' => [$setRefund('currency', (object)['code' => 'JPY']), 'rejected: refund currency mismatch'],
            'duplicate refund id' => [function ($data) {
                $data->refunds[0]->amount = 500;
                $data->refunds[] = clone $data->refunds[0];
            }, $invalid],
            'negative amount' => [$setRefund('amount', -1000), $invalid],
            'string amount' => [$setRefund('amount', '1000'), $invalid],
            'fractional amount' => [$setRefund('amount', 1000.5), $invalid],
            'missing refund id' => [function ($data) { unset($data->refunds[0]->id); }, $invalid],
            'empty refund id' => [$setRefund('id', ''), $invalid],
            'numeric refund id' => [$setRefund('id', 123), $invalid],
            'non-object refund' => [function ($data) { $data->refunds[0] = 'ref_1'; }, $invalid],
            'amount_refunded disagrees with refunds' => [function ($data) { $data->amount_refunded = 300; }, 'rejected: amount_refunded mismatch'],
            'amount_refunded missing' => [function ($data) { unset($data->amount_refunded); }, 'rejected: amount_refunded mismatch'],
            'string amount_refunded' => [function ($data) { $data->amount_refunded = '1000'; }, 'rejected: amount_refunded mismatch'],
            'synthetic refund does not hide inconsistent total' => [function ($data) {
                $data->refunds[] = (object)['id' => 'CA12', 'amount' => 100, 'payment' => $data->id, 'currency' => 'JPY'];
                $data->amount_refunded = 900;
            }, 'rejected: amount_refunded mismatch'],
            'non-capture id cannot explain difference' => [function ($data) {
                $data->refunds[0]->id = 'CA12invalid';
                $data->amount_refunded = 0;
            }, 'rejected: amount_refunded mismatch'],
        ];
    }

    /**
     * Stored capture amounts take precedence; legacy rows use the payment amount.
     *
     * @dataProvider refundCapProvider
     */
    public function testRefundedRejectsTotalAboveCapturedBasis($capturedAmount, int $paymentTotal, int $expectedCap, $paymentAmount)
    {
        $orderStatus = new OrderStatus();
        $orderStatus->setId(OrderStatus::PAID);
        $eccubeOrder = new Order();
        $eccubeOrder->setId(71);
        $eccubeOrder->setPaymentTotal($paymentTotal);
        $eccubeOrder->setOrderStatus($orderStatus);

        $komojuOrder = new KomojuOrder();
        $komojuOrder->setOrder($eccubeOrder);
        $komojuOrder->setKomojuPaymentId('pay_cap');
        $komojuOrder->setCapturedAmount($capturedAmount);
        $this->komojuOrderRepo->method('findOneBy')->willReturn($komojuOrder);

        $this->orderStateMachine->expects($this->never())->method('apply');
        $this->connection->expects($this->never())->method('executeStatement');
        $this->logService->expects($this->once())->method('writeLog')
            ->with('webhook[refund]', 71, 'rejected: refund total 1500 exceeds captured amount ' . $expectedCap);

        $this->service->paymentRefunded($this->refundEvent('pay_cap', [(object)['id' => 'ref_1', 'amount' => 1500]], ['amount' => $paymentAmount]));

        $this->assertEquals(0, $komojuOrder->getRefundedAmount());
    }

    public function refundCapProvider(): array
    {
        return [
            'stored capture caps even when order and payload are higher' => [1000, 2000, 1000, 2000],
            'legacy edited order: payment amount caps' => [null, 500, 1000, 1000],
            'legacy payload without amount: retain order fallback' => [null, 1000, 1000, null],
        ];
    }

    /** @dataProvider compatibleRefundProvider */
    public function testRefundedCompatiblePayloads($capturedAmount, int $orderTotal, array $amounts, int $reportedAmount, int $expectedTotal, bool $cancel)
    {
        $paid = new OrderStatus();
        $paid->setId(OrderStatus::PAID);
        $cancelled = new OrderStatus();
        $cancelled->setId(OrderStatus::CANCEL);
        $order = new Order();
        $order->setId(72);
        $order->setPaymentTotal($orderTotal);
        $order->setOrderStatus($paid);
        $attempt = new KomojuOrder();
        $attempt->setOrder($order);
        $attempt->setKomojuPaymentId('pay_compatible');
        $attempt->setCapturedAmount($capturedAmount);
        $this->komojuOrderRepo->method('findOneBy')->willReturn($attempt);

        $statusRepo = $this->createMock(StubRepository::class);
        $statusRepo->method('find')->willReturn($cancelled);
        $this->entityManager = $this->createMock(\Doctrine\ORM\EntityManagerInterface::class);
        $this->entityManager->method('getConnection')->willReturn($this->connection);
        $this->entityManager->method('getRepository')->willReturnCallback(function ($class) use ($statusRepo) {
            return $class === KomojuOrder::class ? $this->komojuOrderRepo : $statusRepo;
        });
        $this->service = new WebhookService($this->entityManager, $this->orderStateMachine, $this->logService, $this->purchaseFlow, $this->pointProcessor, $this->stockReduceProcessor, $this->mailService, $this->reservations, $this->mailExService);
        $this->orderStateMachine->method('can')->willReturn(true);
        $this->orderStateMachine->expects($cancel ? $this->once() : $this->never())->method('apply')
            ->with($order, $cancelled)->willReturnCallback(function ($order, $status) { $order->setOrderStatus($status); });
        $this->connection->expects($expectedTotal > 0 ? $this->once() : $this->never())->method('executeStatement');
        $logs = [];
        $this->logService->method('writeLog')->willReturnCallback(function ($api, $orderId, $msg, $protected = false) use (&$logs) {
            $logs[] = [$api, $orderId, $msg, $protected];
        });

        $refunds = [];
        foreach ($amounts as $id => $amount) {
            $refunds[] = (object)['id' => $id, 'amount' => $amount];
        }
        $event = $this->refundEvent('pay_compatible', $refunds, ['amount' => 1000, 'amount_refunded' => $reportedAmount]);
        $this->service->paymentRefunded($event);
        // Duplicate deliveries must not log, update, or cancel twice.
        $this->service->paymentRefunded($event);

        $this->assertEquals($expectedTotal, $attempt->getRefundedAmount());
        $this->assertSame($cancel ? OrderStatus::CANCEL : OrderStatus::PAID, $order->getOrderStatus()->getId());
        if ($expectedTotal > 0) {
            $this->assertSame(KomojuOrder::canonicalRefundIds(array_keys($amounts)), $attempt->getRefundId());
        }
        $expectedLogs = [];
        if ($expectedTotal > 0) {
            $expectedLogs[] = ['webhook[refund]', 72, "refund confirmed (amount=$expectedTotal)", true];
            if ($cancel) {
                $expectedLogs[] = ['webhook[refund]', 72, 'order cancelled; stock and points restored', true];
            }
        }
        $this->assertSame($expectedLogs, $logs);
    }

    public function compatibleRefundProvider(): array
    {
        return [
            'legacy edited down, full refund' => [null, 800, ['ref_1' => 1000], 1000, 1000, true],
            'legacy edited up, full refund' => [null, 1200, ['ref_1' => 1000], 1000, 1000, true],
            'legacy zero order total, partial refund' => [null, 0, ['ref_1' => 300], 300, 300, false],
            'legacy edited down, partial refund above order total' => [null, 200, ['ref_1' => 300], 300, 300, false],
            'fee only' => [1000, 1000, ['ref_fee' => 0], 0, 0, false],
            'fee then partial principal refund' => [1000, 1000, ['ref_fee' => 0, 'ref_1' => 300], 300, 300, false],
            'fee then full principal refund' => [1000, 1000, ['ref_fee' => 0, 'ref_1' => 1000], 1000, 1000, true],
            'partial capture without cash refund' => [1000, 1000, ['CA12' => 400], 0, 400, false],
            'partial capture, partial refund' => [1000, 1000, ['CA12' => 400, 'ref_1' => 300], 300, 700, false],
            'partial capture, full refund' => [1000, 1000, ['CA12' => 400, 'ref_1' => 300, 'ref_2' => 300], 600, 1000, true],
            'legacy partial capture, full refund' => [null, 800, ['CA12' => 400, 'ref_1' => 600], 600, 1000, true],
        ];
    }

    public function testRefundedSuccess()
    {
        $orderStatus = new OrderStatus();
        $orderStatus->setId(OrderStatus::PAID);

        $eccubeOrder = new Order();
        $eccubeOrder->setId(55);
        $eccubeOrder->setPaymentTotal(1000);
        $eccubeOrder->setOrderStatus($orderStatus);

        $komojuOrder = new KomojuOrder();
        $komojuOrder->setOrder($eccubeOrder);

        $this->komojuOrderRepo->method('findOneBy')->willReturn($komojuOrder);

        $cancelStatus = new OrderStatus();
        $cancelStatus->setId(OrderStatus::CANCEL);

        $statusRepo = $this->createMock(StubRepository::class);
        $statusRepo->method('find')->willReturn($cancelStatus);

        $this->entityManager->method('getRepository')
            ->willReturnCallback(function ($class) use ($statusRepo) {
                if ($class === OrderStatus::class) return $statusRepo;
                if ($class === KomojuOrder::class) return $this->komojuOrderRepo;
                return $this->createMock(StubRepository::class);
            });

        $this->orderStateMachine->method('can')->willReturn(true);

        $this->service = new WebhookService($this->entityManager, $this->orderStateMachine, $this->logService, $this->purchaseFlow, $this->pointProcessor, $this->stockReduceProcessor, $this->mailService, $this->reservations, $this->mailExService);

        $object = $this->refundEvent('pay_1', [(object)['id' => 'ref_1', 'amount' => 500]]);

        $this->service->paymentRefunded($object);

        $this->assertEquals('ref_1', $komojuOrder->getRefundId());
        $this->assertEquals(500, $komojuOrder->getRefundedAmount());
    }

    public function testRefundedMultipleRefunds()
    {
        $orderStatus = new OrderStatus();
        $orderStatus->setId(OrderStatus::PAID);

        $eccubeOrder = new Order();
        $eccubeOrder->setId(56);
        $eccubeOrder->setPaymentTotal(1000);
        $eccubeOrder->setOrderStatus($orderStatus);

        $komojuOrder = new KomojuOrder();
        $komojuOrder->setOrder($eccubeOrder);

        $this->komojuOrderRepo->method('findOneBy')->willReturn($komojuOrder);

        $cancelStatus = new OrderStatus();
        $cancelStatus->setId(OrderStatus::CANCEL);

        $statusRepo = $this->createMock(StubRepository::class);
        $statusRepo->method('find')->willReturn($cancelStatus);

        $this->entityManager->method('getRepository')
            ->willReturnCallback(function ($class) use ($statusRepo) {
                if ($class === OrderStatus::class) return $statusRepo;
                if ($class === KomojuOrder::class) return $this->komojuOrderRepo;
                return $this->createMock(StubRepository::class);
            });

        $this->orderStateMachine->method('can')->willReturn(true);

        $this->service = new WebhookService($this->entityManager, $this->orderStateMachine, $this->logService, $this->purchaseFlow, $this->pointProcessor, $this->stockReduceProcessor, $this->mailService, $this->reservations, $this->mailExService);

        $object = $this->refundEvent('pay_1', [
            (object)['id' => 'ref_1', 'amount' => 300],
            (object)['id' => 'ref_2', 'amount' => 200],
        ]);

        $this->service->paymentRefunded($object);

        $this->assertEquals('ref_1,ref_2', $komojuOrder->getRefundId());
        $this->assertEquals(500, $komojuOrder->getRefundedAmount());
    }

    public function testRefundedEditedOrderCancelsOnCapturedBasis()
    {
        // Order total was edited up (7160) after authorization, but only the
        // captured amount (4080) was ever taken. A refund of 4080 must cancel
        // the order, based on captured_amount rather than the order total.
        $orderStatus = new OrderStatus();
        $orderStatus->setId(OrderStatus::PAID);

        $eccubeOrder = new Order();
        $eccubeOrder->setId(59);
        $eccubeOrder->setOrderStatus($orderStatus);
        $eccubeOrder->setPaymentTotal(7160);

        $komojuOrder = new KomojuOrder();
        $komojuOrder->setOrder($eccubeOrder);
        $komojuOrder->setCapturedAmount(4080);

        $this->komojuOrderRepo->method('findOneBy')->willReturn($komojuOrder);

        $cancelStatus = new OrderStatus();
        $cancelStatus->setId(OrderStatus::CANCEL);
        $statusRepo = $this->createMock(StubRepository::class);
        $statusRepo->method('find')->willReturn($cancelStatus);
        $this->entityManager->method('getRepository')
            ->willReturnCallback(function ($class) use ($statusRepo) {
                if ($class === OrderStatus::class) return $statusRepo;
                if ($class === KomojuOrder::class) return $this->komojuOrderRepo;
                return $this->createMock(StubRepository::class);
            });

        $this->orderStateMachine->method('can')->willReturn(true);
        $this->orderStateMachine->expects($this->once())->method('apply');

        $this->service = new WebhookService($this->entityManager, $this->orderStateMachine, $this->logService, $this->purchaseFlow, $this->pointProcessor, $this->stockReduceProcessor, $this->mailService, $this->reservations, $this->mailExService);

        $object = $this->refundEvent('pay_1', [(object)['id' => 'ref_1', 'amount' => 4080]]);

        $this->service->paymentRefunded($object);

        $this->assertEquals(4080, $komojuOrder->getRefundedAmount());
    }

    // --- cancel events ---

    public function testCancelNoOrder()
    {
        $this->komojuOrderRepo->method('findOneBy')->willReturn(null);
        $this->logService->expects($this->once())->method('writeLog');
        $this->mailService->expects($this->never())->method('sendOrderMail');

        $this->service->paymentCanceled($this->makeWebhookObject('pay_1'));
    }

    public function testCancelAlreadyCanceled()
    {
        $orderStatus = new OrderStatus();
        $orderStatus->setId(OrderStatus::PROCESSING);

        $eccubeOrder = new Order();
        $eccubeOrder->setId(77);
        $eccubeOrder->setOrderStatus($orderStatus);
        $eccubeOrder->setOrderItems([]);

        $komojuOrder = new KomojuOrder();
        $komojuOrder->setOrder($eccubeOrder);
        $komojuOrder->setCanceledAt(new \DateTime());

        $this->komojuOrderRepo->method('findOneBy')->willReturn($komojuOrder);

        $this->orderStateMachine->expects($this->never())->method('apply');
        $this->mailService->expects($this->never())->method('sendOrderMail');

        $this->service->paymentCanceled($this->makeWebhookObject('pay_1'));
    }

    public function testCancelSuccess()
    {
        $orderStatus = new OrderStatus();
        $orderStatus->setId(OrderStatus::PROCESSING);

        $eccubeOrder = new Order();
        $eccubeOrder->setId(78);
        $eccubeOrder->setOrderStatus($orderStatus);
        $eccubeOrder->setOrderItems([]);

        $komojuOrder = new KomojuOrder();
        $komojuOrder->setOrder($eccubeOrder);

        $this->komojuOrderRepo->method('findOneBy')->willReturn($komojuOrder);

        $cancelStatus = new OrderStatus();
        $cancelStatus->setId(OrderStatus::CANCEL);

        $this->entityManager->method('find')->willReturn($cancelStatus);

        $this->orderStateMachine->expects($this->never())->method('apply');
        $this->purchaseFlow->expects($this->never())->method('rollback');
        $this->pointProcessor->expects($this->once())->method('rollback')->with($eccubeOrder);
        $this->stockReduceProcessor->expects($this->once())->method('rollback')->with($eccubeOrder);
        $this->mailService->expects($this->never())->method('sendOrderMail');

        $this->service->paymentCanceled($this->makeWebhookObject('pay_1'));

        $this->assertSame(OrderStatus::CANCEL, $eccubeOrder->getOrderStatus()->getId());
        $this->assertNotNull($komojuOrder->getCanceledAt());
    }

    public function testCancelPaidOrderIsIgnored()
    {
        $orderStatus = new OrderStatus();
        $orderStatus->setId(OrderStatus::PAID);

        $eccubeOrder = new Order();
        $eccubeOrder->setId(79);
        $eccubeOrder->setOrderStatus($orderStatus);

        $komojuOrder = new KomojuOrder();
        $komojuOrder->setOrder($eccubeOrder);
        $this->komojuOrderRepo->method('findOneBy')->willReturn($komojuOrder);

        $this->orderStateMachine->expects($this->never())->method('apply');
        $this->purchaseFlow->expects($this->never())->method('rollback');
        $this->mailService->expects($this->never())->method('sendOrderMail');

        $this->service->paymentCanceled($this->makeWebhookObject('pay_1'));

        $this->assertNull($komojuOrder->getCanceledAt());
        $this->assertSame(OrderStatus::PAID, $eccubeOrder->getOrderStatus()->getId());
    }

    // --- paymentUpdated ---

    public function testUpdatedExpired()
    {
        $orderStatus = new OrderStatus();
        $orderStatus->setId(OrderStatus::PROCESSING);

        $eccubeOrder = new Order();
        $eccubeOrder->setId(80);
        $eccubeOrder->setOrderStatus($orderStatus);
        $eccubeOrder->setOrderItems([]);

        $komojuOrder = new KomojuOrder();
        $komojuOrder->setOrder($eccubeOrder);

        $this->komojuOrderRepo->method('findOneBy')->willReturn($komojuOrder);

        $cancelStatus = new OrderStatus();
        $cancelStatus->setId(OrderStatus::CANCEL);
        $this->entityManager->method('find')->willReturn($cancelStatus);
        $this->orderStateMachine->method('can')->willReturn(true);

        $object = $this->makeWebhookObject('pay_1', ['status' => 'expired']);
        $this->service->paymentUpdated($object);

        $this->assertNotNull($komojuOrder->getCanceledAt());
    }

    public function testUpdatedCancelled()
    {
        $orderStatus = new OrderStatus();
        $orderStatus->setId(OrderStatus::PROCESSING);

        $eccubeOrder = new Order();
        $eccubeOrder->setId(81);
        $eccubeOrder->setOrderStatus($orderStatus);
        $eccubeOrder->setOrderItems([]);

        $komojuOrder = new KomojuOrder();
        $komojuOrder->setOrder($eccubeOrder);

        $this->komojuOrderRepo->method('findOneBy')->willReturn($komojuOrder);

        $cancelStatus = new OrderStatus();
        $cancelStatus->setId(OrderStatus::CANCEL);
        $this->entityManager->method('find')->willReturn($cancelStatus);
        $this->orderStateMachine->method('can')->willReturn(true);

        $object = $this->makeWebhookObject('pay_1', ['status' => 'cancelled']);
        $this->service->paymentUpdated($object);

        $this->assertNotNull($komojuOrder->getCanceledAt());
    }

    public function testUpdatedOtherStatus()
    {
        $komojuOrder = new KomojuOrder();

        $this->komojuOrderRepo->method('findOneBy')->willReturn($komojuOrder);
        $this->orderStateMachine->expects($this->never())->method('apply');

        $object = $this->makeWebhookObject('pay_1', ['status' => 'authorized']);
        $this->service->paymentUpdated($object);

        $this->assertNull($komojuOrder->getCanceledAt());
    }

    // --- paymentAuthorized ---

    public function testAuthorizedNoOrder()
    {
        $this->komojuOrderRepo->method('findOneBy')->willReturn(null);
        $this->logService->expects($this->once())->method('writeLog');
        $this->entityManager->expects($this->never())->method('persist');
        $this->mailService->expects($this->never())->method('sendOrderMail');

        $this->service->paymentAuthorized($this->makeWebhookObject('pay_1'));
    }

    public function testAuthorizedPopulatesPaymentId()
    {
        $orderStatus = new OrderStatus();
        $orderStatus->setId(OrderStatus::PENDING);

        $eccubeOrder = new Order();
        $eccubeOrder->setId(90);
        $eccubeOrder->setOrderStatus($orderStatus);

        $komojuOrder = new KomojuOrder();
        $komojuOrder->setOrder($eccubeOrder);

        $this->komojuOrderRepo->method('findOneBy')->willReturn($komojuOrder);

        $newStatus = new OrderStatus();
        $newStatus->setId(OrderStatus::NEW);
        $this->entityManager->method('find')->willReturn($newStatus);
        $this->mailService->expects($this->once())->method('sendOrderMail')->with($eccubeOrder);

        $object = $this->makeWebhookObject('pay_auth_1', [
            'payment_details' => (object)['type' => 'konbini'],
        ]);

        $this->service->paymentAuthorized($object);

        $this->assertEquals('pay_auth_1', $komojuOrder->getKomojuPaymentId());
        $this->assertEquals('konbini', $komojuOrder->getType());
    }

    public function testAuthorizedSetsOrderStatusToNew()
    {
        $orderStatus = new OrderStatus();
        $orderStatus->setId(OrderStatus::PENDING);

        $eccubeOrder = new Order();
        $eccubeOrder->setId(91);
        $eccubeOrder->setOrderStatus($orderStatus);

        $komojuOrder = new KomojuOrder();
        $komojuOrder->setOrder($eccubeOrder);

        $this->komojuOrderRepo->method('findOneBy')->willReturn($komojuOrder);

        $newStatus = new OrderStatus();
        $newStatus->setId(OrderStatus::NEW);
        $this->entityManager->method('find')->willReturn($newStatus);
        $this->entityManager->method('refresh')->willReturnCallback(function ($entity) use ($newStatus) {
            if($entity instanceof Order){
                $entity->setOrderStatus($newStatus);
            }
        });
        $this->connection->expects($this->once())->method('commit');
        $this->purchaseFlow->expects($this->once())->method('commit')->with($eccubeOrder);
        $this->mailService->expects($this->once())->method('sendOrderMail')->with($eccubeOrder)
            ->willReturnCallback(function ($order) use ($newStatus) {
                $this->assertSame($newStatus, $order->getOrderStatus());
                $this->assertNull($order->getPaymentDate());
            });

        $object = $this->makeWebhookObject('pay_auth_2');
        $this->service->paymentAuthorized($object);

        $this->assertEquals(OrderStatus::NEW, $eccubeOrder->getOrderStatus()->getId());
    }

    public function testLaterCaptureDoesNotSendAnotherConfirmationForAcceptedOrder()
    {
        $newStatus = new OrderStatus();
        $newStatus->setId(OrderStatus::NEW);
        $paidStatus = new OrderStatus();
        $paidStatus->setId(OrderStatus::PAID);
        $order = new Order();
        $order->setId(98);
        $order->setOrderStatus($newStatus);

        $attempt = new KomojuOrder();
        $attempt->setOrder($order);
        $attempt->setKomojuPaymentId('pay_later_capture');
        $this->komojuOrderRepo->method('findOneBy')->willReturn($attempt);
        $statusRepo = $this->createMock(StubRepository::class);
        $statusRepo->method('find')->with(OrderStatus::PAID)->willReturn($paidStatus);
        $em = $this->createMock(\Doctrine\ORM\EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($this->connection);
        $em->method('getRepository')->willReturnCallback(function ($class) use ($statusRepo) {
            return $class === OrderStatus::class ? $statusRepo : $this->komojuOrderRepo;
        });
        $this->purchaseFlow->expects($this->never())->method('commit');
        $this->mailService->expects($this->never())->method('sendOrderMail');
        $service = new WebhookService($em, $this->orderStateMachine, $this->logService, $this->purchaseFlow, $this->pointProcessor, $this->stockReduceProcessor, $this->mailService, $this->reservations, $this->mailExService);

        $object = $this->makeWebhookObject('pay_later_capture', ['captured_at' => '2024-01-15T10:00:00Z']);
        $service->paymentCaptured($object);
        $service->paymentCaptured($object);

        $this->assertTrue($attempt->isCaptured());
        $this->assertSame(OrderStatus::PAID, $order->getOrderStatus()->getId());
        $this->assertEquals(new \DateTime('2024-01-15T10:00:00Z'), $order->getPaymentDate());
    }

    /** @dataProvider finalizationFailureProvider */
    public function testFinalizationFailureDoesNotSendConfirmation($handler, $failureStage)
    {
        $pendingStatus = new OrderStatus();
        $pendingStatus->setId(OrderStatus::PENDING);
        $paidStatus = new OrderStatus();
        $paidStatus->setId(OrderStatus::PAID);
        $order = new Order();
        $order->setId(97);
        $order->setOrderStatus($pendingStatus);

        $attempt = new KomojuOrder();
        $attempt->setOrder($order);
        $attempt->setKomojuPaymentId('pay_finalization_failure');
        $this->komojuOrderRepo->method('findOneBy')->willReturn($attempt);
        $statusRepo = $this->createMock(StubRepository::class);
        $statusRepo->method('find')->willReturn($paidStatus);
        $em = $this->createMock(\Doctrine\ORM\EntityManagerInterface::class);
        $em->method('getRepository')->willReturnCallback(function ($class) use ($statusRepo) {
            return $class === OrderStatus::class ? $statusRepo : $this->komojuOrderRepo;
        });
        $connection = $this->createMock(\Doctrine\DBAL\Connection::class);
        $connection->method('isTransactionActive')->willReturnOnConsecutiveCalls(false, true);
        $connection->expects($this->once())->method('executeStatement')->willReturn(1);
        $connection->expects($this->once())->method('beginTransaction');
        $connection->expects($this->once())->method('rollBack');
        $em->method('getConnection')->willReturn($connection);
        $em->expects($this->once())->method('clear');
        $this->mailService->expects($this->never())->method('sendOrderMail');

        $failure = new \RuntimeException('finalization failed');
        $purchaseCommit = $this->purchaseFlow->expects($this->once())->method('commit')->with($order);
        if ($failureStage === 'purchase') {
            $purchaseCommit->willThrowException($failure);
            $em->expects($this->never())->method('flush');
        } elseif ($failureStage === 'flush') {
            $em->expects($this->once())->method('flush')->willThrowException($failure);
        } else {
            $em->expects($this->once())->method('flush');
        }
        if ($failureStage === 'transaction') {
            $connection->expects($this->once())->method('commit')->willThrowException($failure);
        } else {
            $connection->expects($this->never())->method('commit');
        }
        $service = new WebhookService($em, $this->orderStateMachine, $this->logService, $this->purchaseFlow, $this->pointProcessor, $this->stockReduceProcessor, $this->mailService, $this->reservations, $this->mailExService);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('finalization failed');
        $service->$handler($this->makeWebhookObject('pay_finalization_failure'));
    }

    public static function finalizationFailureProvider(): array
    {
        return [
            'authorization purchase failure' => ['paymentAuthorized', 'purchase'],
            'authorization flush failure' => ['paymentAuthorized', 'flush'],
            'authorization transaction failure' => ['paymentAuthorized', 'transaction'],
            'capture purchase failure' => ['paymentCaptured', 'purchase'],
            'capture flush failure' => ['paymentCaptured', 'flush'],
            'capture transaction failure' => ['paymentCaptured', 'transaction'],
        ];
    }

    public function testAuthorizedSkipsStatusChangeIfAlreadyNew()
    {
        $orderStatus = new OrderStatus();
        $orderStatus->setId(OrderStatus::NEW);

        $eccubeOrder = new Order();
        $eccubeOrder->setId(92);
        $eccubeOrder->setOrderStatus($orderStatus);

        $komojuOrder = new KomojuOrder();
        $komojuOrder->setOrder($eccubeOrder);
        $komojuOrder->setKomojuPaymentId('pay_already_set');

        $this->komojuOrderRepo->method('findOneBy')->willReturn($komojuOrder);
        $connection = $this->createMock(\Doctrine\DBAL\Connection::class);
        $connection->expects($this->exactly(2))->method('executeStatement')->willReturn(0);
        $em = $this->createMock(\Doctrine\ORM\EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($connection);
        $em->method('getRepository')->willReturn($this->komojuOrderRepo);
        $this->purchaseFlow->expects($this->never())->method('commit');
        $this->mailService->expects($this->never())->method('sendOrderMail');
        $this->service = new WebhookService($em, $this->orderStateMachine, $this->logService, $this->purchaseFlow, $this->pointProcessor, $this->stockReduceProcessor, $this->mailService, $this->reservations, $this->mailExService);

        $object = $this->makeWebhookObject('pay_already_set');
        $this->service->paymentAuthorized($object);
        $this->service->paymentAuthorized($object);

        // Status should remain NEW (not changed to something else)
        $this->assertEquals(OrderStatus::NEW, $eccubeOrder->getOrderStatus()->getId());
    }

    public function testAuthorizedResolvesExactSession()
    {
        $orderStatus = new OrderStatus();
        $orderStatus->setId(OrderStatus::PENDING);

        $eccubeOrder = new Order();
        $eccubeOrder->setId(93);
        $eccubeOrder->setOrderStatus($orderStatus);

        $komojuOrder = new KomojuOrder();
        $komojuOrder->setOrder($eccubeOrder);
        $komojuOrder->setKomojuSessionId('sess_exact');

        $komojuRepo = $this->createMock(StubRepository::class);
        $komojuRepo->method('findOneBy')->willReturnCallback(function ($criteria) use ($komojuOrder) {
            if (isset($criteria['komoju_session_id']) && $criteria['komoju_session_id'] === 'sess_exact') {
                return $komojuOrder;
            }
            return null;
        });

        $em = $this->createMock(\Doctrine\ORM\EntityManagerInterface::class);
        $connection = $this->createMock(\Doctrine\DBAL\Connection::class);
        $connection->method('executeStatement')->willReturn(1);
        $em->method('getConnection')->willReturn($connection);
        $em->method('getRepository')->willReturn($komojuRepo);
        $newStatus = new OrderStatus();
        $newStatus->setId(OrderStatus::NEW);
        $em->method('find')->willReturn($newStatus);
        $this->mailService->expects($this->once())->method('sendOrderMail')->with($eccubeOrder);

        $service = new WebhookService($em, $this->orderStateMachine, $this->logService, $this->purchaseFlow, $this->pointProcessor, $this->stockReduceProcessor, $this->mailService, $this->reservations, $this->mailExService);

        $object = $this->makeWebhookObject('pay_new_1', [
            'session' => 'sess_exact',
            'metadata' => (object)['eccube_order_id' => '93'],
            'payment_details' => (object)['type' => 'bank_transfer'],
        ]);
        $service->paymentAuthorized($object);

        $this->assertSame('pay_new_1', $komojuOrder->getKomojuPaymentId());
        $this->assertSame('bank_transfer', $komojuOrder->getType());
    }

    public function testAuthorizedRejectsMetadataOnlyCorrelation()
    {
        $this->komojuOrderRepo->method('findOneBy')->willReturn(null);
        $this->entityManager->expects($this->never())->method('persist');
        $this->mailService->expects($this->never())->method('sendOrderMail');

        $this->service->paymentAuthorized($this->makeWebhookObject('pay_metadata', [
            'metadata' => (object)['eccube_order_id' => '93'],
        ]));
    }

    public function testFailedEventLeavesSessionRetryable()
    {
        $orderStatus = new OrderStatus();
        $orderStatus->setId(OrderStatus::PENDING);

        $eccubeOrder = new Order();
        $eccubeOrder->setId(93);
        $eccubeOrder->setOrderStatus($orderStatus);

        $komojuOrder = new KomojuOrder();
        $komojuOrder->setOrder($eccubeOrder);
        $komojuOrder->setKomojuSessionId('sess_failed');

        $this->komojuOrderRepo->method('findOneBy')->willReturnCallback(function ($criteria) use ($komojuOrder) {
            if (isset($criteria['komoju_payment_id'])) {
                return null;
            }
            if (isset($criteria['komoju_session_id'])) {
                return $komojuOrder;
            }
            return null;
        });

        $this->purchaseFlow->expects($this->never())->method('rollback');
        $this->pointProcessor->expects($this->never())->method('rollback');
        $this->stockReduceProcessor->expects($this->never())->method('rollback');
        $this->mailService->expects($this->never())->method('sendOrderMail');

        $this->service->paymentFailed($this->makeWebhookObject('pay_failed', [
            'session' => 'sess_failed',
        ]));

        $this->assertSame(OrderStatus::PENDING, $eccubeOrder->getOrderStatus()->getId());
        $this->assertNull($komojuOrder->getCanceledAt());
        $this->assertNull($komojuOrder->getKomojuPaymentId());
    }

    public function testTerminalEventRejectsDifferentBoundPayment()
    {
        $status = new OrderStatus();
        $status->setId(OrderStatus::PENDING);
        $order = new Order();
        $order->setId(94);
        $order->setOrderStatus($status);

        $attempt = new KomojuOrder();
        $attempt->setOrder($order);
        $attempt->setKomojuSessionId('sess_retry');
        $attempt->setKomojuPaymentId('pay_success');

        $this->komojuOrderRepo->method('findOneBy')->willReturnCallback(function ($criteria) use ($attempt) {
            return isset($criteria['komoju_session_id']) ? $attempt : null;
        });
        $this->logService->expects($this->once())->method('writeLog')
            ->with('webhook[canceled]', 94, 'rejected: payment mismatch');
        $this->pointProcessor->expects($this->never())->method('rollback');
        $this->stockReduceProcessor->expects($this->never())->method('rollback');
        $this->mailService->expects($this->never())->method('sendOrderMail');

        $this->service->paymentCanceled($this->makeWebhookObject('pay_old', [
            'session' => 'sess_retry',
        ]));

        $this->assertNull($attempt->getCanceledAt());
        $this->assertSame(OrderStatus::PENDING, $order->getOrderStatus()->getId());
    }

    public function testStaleAttemptCannotCancelCurrentOrder()
    {
        $status = new OrderStatus();
        $status->setId(OrderStatus::PENDING);
        $order = new Order();
        $order->setId(94);
        $order->setOrderStatus($status);

        $oldAttempt = new KomojuOrder();
        $oldAttempt->setOrder($order);
        $oldAttempt->setKomojuPaymentId('pay_old');
        $oldAttempt->setKomojuSessionId('sess_old');
        $currentAttempt = new KomojuOrder();
        $currentAttempt->setOrder($order);
        $currentAttempt->setKomojuSessionId('sess_current');

        $this->komojuOrderRepo->method('findOneBy')->willReturnCallback(
            function ($criteria) use ($oldAttempt, $currentAttempt) {
                if (isset($criteria['komoju_payment_id'])) {
                    return $oldAttempt;
                }
                if (isset($criteria['Order'])) {
                    return $currentAttempt;
                }
                return null;
            }
        );
        $this->purchaseFlow->expects($this->never())->method('rollback');
        $this->orderStateMachine->expects($this->never())->method('apply');
        $this->mailService->expects($this->never())->method('sendOrderMail');

        $this->service->paymentCanceled($this->makeWebhookObject('pay_old', [
            'session' => 'sess_old',
        ]));

        $this->assertSame(OrderStatus::PENDING, $order->getOrderStatus()->getId());
        $this->assertNull($oldAttempt->getCanceledAt());
    }

    public function testConcurrentCaptureBlocksCancellation()
    {
        $status = new OrderStatus();
        $status->setId(OrderStatus::PENDING);
        $order = new Order();
        $order->setId(96);
        $order->setOrderStatus($status);

        $attempt = new KomojuOrder();
        $attempt->setOrder($order);
        $attempt->setKomojuPaymentId('pay_race');
        $id = new \ReflectionProperty(KomojuOrder::class, 'id');
        if(PHP_VERSION_ID < 80100){
            $id->setAccessible(true);
        }
        $id->setValue($attempt, 12);

        $repo = $this->createMock(StubRepository::class);
        $repo->method('findOneBy')->willReturn($attempt);
        $connection = $this->createMock(\Doctrine\DBAL\Connection::class);
        $connection->method('executeStatement')->willReturn(0);
        $em = $this->createMock(\Doctrine\ORM\EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($connection);
        $em->method('getRepository')->willReturn($repo);

        $service = new WebhookService($em, $this->orderStateMachine, $this->logService, $this->purchaseFlow, $this->pointProcessor, $this->stockReduceProcessor, $this->mailService, $this->reservations, $this->mailExService);
        $this->purchaseFlow->expects($this->never())->method('rollback');
        $this->mailService->expects($this->never())->method('sendOrderMail');

        $service->paymentCanceled($this->makeWebhookObject('pay_race'));

        $this->assertSame(OrderStatus::PENDING, $order->getOrderStatus()->getId());
        $this->assertNull($attempt->getCanceledAt());
    }

    public function testAmountMismatchCannotAuthorizeOrder()
    {
        $status = new OrderStatus();
        $status->setId(OrderStatus::PENDING);
        $order = new Order();
        $order->setId(95);
        $order->setOrderStatus($status);

        $attempt = new KomojuOrder();
        $attempt->setOrder($order);
        $attempt->setKomojuPaymentId('pay_wrong_amount');
        $attempt->setKomojuSessionId('sess_amount');
        $attempt->setExpectedAmount(1000);
        $attempt->setExpectedCurrency('JPY');
        $this->komojuOrderRepo->method('findOneBy')->willReturn($attempt);
        $this->purchaseFlow->expects($this->never())->method('commit');
        $this->mailService->expects($this->never())->method('sendOrderMail');

        $this->service->paymentAuthorized($this->makeWebhookObject('pay_wrong_amount', [
            'session' => 'sess_amount',
            'amount' => 1,
            'currency' => 'JPY',
        ]));

        $this->assertSame(OrderStatus::PENDING, $order->getOrderStatus()->getId());
    }

    // --- partial refund handling ---

    public function testRefundedPartialUpdatesAmount()
    {
        $orderStatus = new OrderStatus();
        $orderStatus->setId(OrderStatus::PAID);

        $eccubeOrder = new Order();
        $eccubeOrder->setId(94);
        $eccubeOrder->setPaymentTotal(1000);
        $eccubeOrder->setOrderStatus($orderStatus);

        $komojuOrder = new KomojuOrder();
        $komojuOrder->setOrder($eccubeOrder);
        $komojuOrder->setKomojuPaymentId('pay_partial_1');

        $this->komojuOrderRepo->method('findOneBy')->willReturn($komojuOrder);

        $object = $this->refundEvent('pay_partial_1', [(object)['id' => 'ref_1', 'amount' => 300]]);

        $this->service->paymentRefunded($object);

        $this->assertEquals(300, $komojuOrder->getRefundedAmount());
        $this->assertEquals('ref_1', $komojuOrder->getRefundId());
    }

    public function testRefundedPartialDoesNotCancel()
    {
        $orderStatus = new OrderStatus();
        $orderStatus->setId(OrderStatus::PAID);

        $eccubeOrder = new Order();
        $eccubeOrder->setId(95);
        $eccubeOrder->setPaymentTotal(1000);
        $eccubeOrder->setOrderStatus($orderStatus);

        $komojuOrder = new KomojuOrder();
        $komojuOrder->setOrder($eccubeOrder);
        $komojuOrder->setKomojuPaymentId('pay_partial_2');

        $this->komojuOrderRepo->method('findOneBy')->willReturn($komojuOrder);
        $this->orderStateMachine->expects($this->never())->method('apply');

        $object = $this->refundEvent('pay_partial_2', [(object)['id' => 'ref_1', 'amount' => 300]]);

        $this->service->paymentRefunded($object);

        $this->assertEquals(OrderStatus::PAID, $eccubeOrder->getOrderStatus()->getId());
    }

    public function testRefundedFullCancelsOrder()
    {
        $orderStatus = new OrderStatus();
        $orderStatus->setId(OrderStatus::PAID);

        $eccubeOrder = new Order();
        $eccubeOrder->setId(96);
        $eccubeOrder->setPaymentTotal(1000);
        $eccubeOrder->setOrderStatus($orderStatus);

        $komojuOrder = new KomojuOrder();
        $komojuOrder->setOrder($eccubeOrder);
        $komojuOrder->setKomojuPaymentId('pay_full_1');

        $this->komojuOrderRepo->method('findOneBy')->willReturn($komojuOrder);

        $cancelStatus = new OrderStatus();
        $cancelStatus->setId(OrderStatus::CANCEL);

        $statusRepo = $this->createMock(StubRepository::class);
        $statusRepo->method('find')->willReturn($cancelStatus);

        $this->entityManager->method('getRepository')
            ->willReturnCallback(function ($class) use ($statusRepo) {
                if ($class === OrderStatus::class) return $statusRepo;
                if ($class === KomojuOrder::class) return $this->komojuOrderRepo;
                return $this->createMock(StubRepository::class);
            });

        $this->orderStateMachine->method('can')->willReturn(true);
        $this->orderStateMachine->expects($this->once())->method('apply');

        $this->service = new WebhookService($this->entityManager, $this->orderStateMachine, $this->logService, $this->purchaseFlow, $this->pointProcessor, $this->stockReduceProcessor, $this->mailService, $this->reservations, $this->mailExService);

        $object = $this->refundEvent('pay_full_1', [
            (object)['id' => 'ref_1', 'amount' => 500],
            (object)['id' => 'ref_2', 'amount' => 500],
        ]);

        $this->service->paymentRefunded($object);

        $this->assertEquals(1000, $komojuOrder->getRefundedAmount());
    }

    public function testRefundedLosingCasKeepsEntityUnchanged()
    {
        $orderStatus = new OrderStatus();
        $orderStatus->setId(OrderStatus::PAID);

        $eccubeOrder = new Order();
        $eccubeOrder->setId(97);
        $eccubeOrder->setPaymentTotal(1000);
        $eccubeOrder->setOrderStatus($orderStatus);

        $komojuOrder = new KomojuOrder();
        $komojuOrder->setOrder($eccubeOrder);
        $komojuOrder->setKomojuPaymentId('pay_dup_1');
        $komojuOrder->setRefundId('ref_1');
        $komojuOrder->setRefundedAmount(300);

        $this->komojuOrderRepo->method('findOneBy')->willReturn($komojuOrder);

        // Another request won the refund update.
        $conn = $this->createMock(\Doctrine\DBAL\Connection::class);
        $conn->method('executeStatement')->willReturn(0);
        $this->entityManager = $this->createMock(\Doctrine\ORM\EntityManagerInterface::class);
        $this->entityManager->method('getConnection')->willReturn($conn);
        $this->entityManager->method('getRepository')
            ->willReturnCallback(function ($class) {
                if ($class === KomojuOrder::class) return $this->komojuOrderRepo;
                return $this->createMock(StubRepository::class);
            });
        $this->service = new WebhookService($this->entityManager, $this->orderStateMachine, $this->logService, $this->purchaseFlow, $this->pointProcessor, $this->stockReduceProcessor, $this->mailService, $this->reservations, $this->mailExService);

        $this->logService->expects($this->never())->method('writeLog');

        $object = $this->refundEvent('pay_dup_1', [
            (object)['id' => 'ref_1', 'amount' => 300],
            (object)['id' => 'ref_2', 'amount' => 200],
        ]);

        $this->service->paymentRefunded($object);
        $this->assertSame('ref_1', $komojuOrder->getRefundId());
        $this->assertEquals(300, $komojuOrder->getRefundedAmount());
    }

    public function testRefundedLogsWhenAmountIncreases()
    {
        $orderStatus = new OrderStatus();
        $orderStatus->setId(OrderStatus::PAID);

        $eccubeOrder = new Order();
        $eccubeOrder->setId(98);
        $eccubeOrder->setPaymentTotal(1000);
        $eccubeOrder->setOrderStatus($orderStatus);

        $komojuOrder = new KomojuOrder();
        $komojuOrder->setOrder($eccubeOrder);
        $komojuOrder->setKomojuPaymentId('pay_inc_1');
        $komojuOrder->setRefundId('ref_1');
        $komojuOrder->setRefundedAmount(300); // previous partial

        $this->komojuOrderRepo->method('findOneBy')->willReturn($komojuOrder);

        // writeLog should be called with the new refund amount (200)
        $this->logService->expects($this->once())
            ->method('writeLog')
            ->with(
                $this->equalTo('webhook[refund]'),
                $this->equalTo(98),
                $this->equalTo('refund confirmed (amount=200)'),
                $this->equalTo(true)
            );

        $object = $this->refundEvent('pay_inc_1', [
            (object)['id' => 'ref_1', 'amount' => 300],
            (object)['id' => 'ref_2', 'amount' => 200],
        ]);

        $this->service->paymentRefunded($object);

        $this->assertEquals(500, $komojuOrder->getRefundedAmount());
    }

    // --- duplicate refund webhook handling ---
    //
    // KOMOJU emits two event types for a single refund (payment.refunded and
    // payment.refund.created), both routed to paymentRefunded(). They carry the
    // same refund id(s). The handler must log the refund exactly once. The
    // dedupe is decided by an atomic compare-and-swap UPDATE: it logs only when
    // the UPDATE affects >= 1 row (the refund state actually changed).

    public function testRefundedDuplicateEventLogsOnce()
    {
        $orderStatus = new OrderStatus();
        $orderStatus->setId(OrderStatus::PAID);

        $eccubeOrder = new Order();
        $eccubeOrder->setId(120);
        $eccubeOrder->setPaymentTotal(6500);
        $eccubeOrder->setOrderStatus($orderStatus);

        $komojuOrder = new KomojuOrder();
        $komojuOrder->setOrder($eccubeOrder);
        $komojuOrder->setKomojuPaymentId('pay_dup');

        // Model the CAS UPDATE: the first delivery changes the row (1 affected),
        // the second is a duplicate and changes nothing (0 affected).
        $conn = $this->createMock(\Doctrine\DBAL\Connection::class);
        $conn->method('executeStatement')->willReturnOnConsecutiveCalls(1, 0);

        $cancelStatus = new OrderStatus();
        $cancelStatus->setId(OrderStatus::CANCEL);
        $statusRepo = $this->createMock(StubRepository::class);
        $statusRepo->method('find')->willReturn($cancelStatus);

        $this->entityManager = $this->createMock(\Doctrine\ORM\EntityManagerInterface::class);
        $this->entityManager->method('getConnection')->willReturn($conn);
        $this->entityManager->method('getRepository')
            ->willReturnCallback(function ($class) use ($statusRepo) {
                if ($class === OrderStatus::class) return $statusRepo;
                if ($class === KomojuOrder::class) return $this->komojuOrderRepo;
                return $this->createMock(StubRepository::class);
            });
        $this->komojuOrderRepo->method('findOneBy')->willReturn($komojuOrder);
        $this->orderStateMachine->method('can')->willReturn(true);

        $this->service = new WebhookService($this->entityManager, $this->orderStateMachine, $this->logService, $this->purchaseFlow, $this->pointProcessor, $this->stockReduceProcessor, $this->mailService, $this->reservations, $this->mailExService);

        // The refund log line must be written exactly once across BOTH events,
        // even though both deliveries carry the same refund id 'ref_dup'.
        $refundLogCalls = 0;
        $this->logService->method('writeLog')
            ->willReturnCallback(function ($api, $orderId, $msg) use (&$refundLogCalls) {
                if ($api === 'webhook[refund]' && strpos($msg, 'refund confirmed') === 0) {
                    $refundLogCalls++;
                }
            });

        $refunds = [(object)['id' => 'ref_dup', 'amount' => 6500]];

        // First event (e.g. payment.refunded) -> CAS affects 1 row -> logs.
        $this->service->paymentRefunded($this->refundEvent('pay_dup', $refunds));
        // Second event (e.g. payment.refund.created) -> CAS affects 0 -> skips.
        $this->service->paymentRefunded($this->refundEvent('pay_dup', $refunds));

        $this->assertEquals(1, $refundLogCalls, 'refund must be logged exactly once across duplicate events');
        $this->assertEquals(6500, $komojuOrder->getRefundedAmount());
        $this->assertEquals('ref_dup', $komojuOrder->getRefundId());
    }

    public function testRefundedConcurrentDuplicateDoesNotDoubleLog()
    {
        // Models the real production race directly at the CAS layer: two
        // separate requests, each with its OWN freshly-loaded (stale) copy of
        // the KomojuOrder, both with refund_id=''. Whoever's UPDATE commits
        // first affects 1 row (and logs); the other's UPDATE re-evaluates its
        // WHERE against the now-committed row, matches 0 rows, and skips — with
        // NO dependence on FOR UPDATE / refresh() / isolation level. This is
        // what makes the fix correct on MySQL, PostgreSQL and SQLite alike.
        $orderStatus = new OrderStatus();
        $orderStatus->setId(OrderStatus::PAID);

        $eccubeOrder = new Order();
        $eccubeOrder->setId(123);
        $eccubeOrder->setPaymentTotal(6500);
        $eccubeOrder->setOrderStatus($orderStatus);

        $firstOrder = new KomojuOrder();
        $firstOrder->setOrder($eccubeOrder);
        $firstOrder->setKomojuPaymentId('pay_race');

        $secondOrder = new KomojuOrder();   // separate stale copy, refund_id=''
        $secondOrder->setOrder($eccubeOrder);
        $secondOrder->setKomojuPaymentId('pay_race');

        $cancelStatus = new OrderStatus();
        $cancelStatus->setId(OrderStatus::CANCEL);
        $statusRepo = $this->createMock(StubRepository::class);
        $statusRepo->method('find')->willReturn($cancelStatus);
        $this->orderStateMachine->method('can')->willReturn(true);

        $refundLogCalls = 0;
        $this->logService->method('writeLog')
            ->willReturnCallback(function ($api, $orderId, $msg) use (&$refundLogCalls) {
                if ($api === 'webhook[refund]' && strpos($msg, 'refund confirmed') === 0) {
                    $refundLogCalls++;
                }
            });

        $refunds = [(object)['id' => 'ref_race', 'amount' => 6500]];

        // First handler: CAS wins (1 affected).
        $conn1 = $this->createMock(\Doctrine\DBAL\Connection::class);
        $conn1->method('executeStatement')->willReturn(1);
        $em1 = $this->createMock(\Doctrine\ORM\EntityManagerInterface::class);
        $em1->method('getConnection')->willReturn($conn1);
        $repo1 = $this->createMock(StubRepository::class);
        $repo1->method('findOneBy')->willReturn($firstOrder);
        $em1->method('getRepository')->willReturnCallback(function ($class) use ($statusRepo, $repo1) {
            if ($class === OrderStatus::class) return $statusRepo;
            if ($class === KomojuOrder::class) return $repo1;
            return $this->createMock(StubRepository::class);
        });
        (new WebhookService($em1, $this->orderStateMachine, $this->logService, $this->purchaseFlow, $this->pointProcessor, $this->stockReduceProcessor, $this->mailService, $this->reservations, $this->mailExService))
            ->paymentRefunded($this->refundEvent('pay_race', $refunds));

        // Second handler: CAS loses — row already has this id set (0 affected).
        $conn2 = $this->createMock(\Doctrine\DBAL\Connection::class);
        $conn2->method('executeStatement')->willReturn(0);
        $em2 = $this->createMock(\Doctrine\ORM\EntityManagerInterface::class);
        $em2->method('getConnection')->willReturn($conn2);
        $repo2 = $this->createMock(StubRepository::class);
        $repo2->method('findOneBy')->willReturn($secondOrder);
        $em2->method('getRepository')->willReturnCallback(function ($class) use ($statusRepo, $repo2) {
            if ($class === OrderStatus::class) return $statusRepo;
            if ($class === KomojuOrder::class) return $repo2;
            return $this->createMock(StubRepository::class);
        });
        (new WebhookService($em2, $this->orderStateMachine, $this->logService, $this->purchaseFlow, $this->pointProcessor, $this->stockReduceProcessor, $this->mailService, $this->reservations, $this->mailExService))
            ->paymentRefunded($this->refundEvent('pay_race', $refunds));

        $this->assertEquals(1, $refundLogCalls, 'concurrent duplicate must not double-log');
    }

    public function testRefundedClaimsViaCompareAndSwapUpdate()
    {
        // The dedupe must be driven by an atomic UPDATE on plg_komoju_order
        // whose WHERE excludes rows already holding this refund id set, so the
        // database (not stale in-memory state) decides if the refund is new.
        $orderStatus = new OrderStatus();
        $orderStatus->setId(OrderStatus::PAID);

        $eccubeOrder = new Order();
        $eccubeOrder->setId(121);
        $eccubeOrder->setPaymentTotal(1000);
        $eccubeOrder->setOrderStatus($orderStatus);

        $komojuOrder = new KomojuOrder();
        $komojuOrder->setOrder($eccubeOrder);
        $komojuOrder->setKomojuPaymentId('pay_cas');

        $capturedSql = null;
        $conn = $this->createMock(\Doctrine\DBAL\Connection::class);
        $conn->method('executeStatement')
            ->willReturnCallback(function ($sql, $params) use (&$capturedSql) {
                $capturedSql = $sql;
                return 1;
            });
        $this->entityManager = $this->createMock(\Doctrine\ORM\EntityManagerInterface::class);
        $this->entityManager->method('getConnection')->willReturn($conn);
        $this->entityManager->method('getRepository')
            ->willReturnCallback(function ($class) {
                if ($class === KomojuOrder::class) return $this->komojuOrderRepo;
                return $this->createMock(StubRepository::class);
            });
        $this->komojuOrderRepo->method('findOneBy')->willReturn($komojuOrder);

        $this->service = new WebhookService($this->entityManager, $this->orderStateMachine, $this->logService, $this->purchaseFlow, $this->pointProcessor, $this->stockReduceProcessor, $this->mailService, $this->reservations, $this->mailExService);

        $object = $this->refundEvent('pay_cas', [(object)['id' => 'ref_cas', 'amount' => 300]]);
        $this->service->paymentRefunded($object);

        $this->assertNotNull($capturedSql, 'a compare-and-swap UPDATE must be issued');
        $this->assertStringContainsString('UPDATE plg_komoju_order', $capturedSql);
        $this->assertStringContainsStringIgnoringCase('where', $capturedSql);
        $this->assertStringContainsStringIgnoringCase('refund_id', $capturedSql);
    }

    public function testRefundedNewPartialIdStillLogs()
    {
        // A genuinely new partial refund (new id) after a prior partial must
        // still be logged, and only for the newly-added amount.
        $orderStatus = new OrderStatus();
        $orderStatus->setId(OrderStatus::PAID);

        $eccubeOrder = new Order();
        $eccubeOrder->setId(122);
        $eccubeOrder->setPaymentTotal(1000);
        $eccubeOrder->setOrderStatus($orderStatus);

        $komojuOrder = new KomojuOrder();
        $komojuOrder->setOrder($eccubeOrder);
        $komojuOrder->setKomojuPaymentId('pay_partial');
        $komojuOrder->setRefundId('ref_a');          // already recorded
        $komojuOrder->setRefundedAmount(300);

        $this->komojuOrderRepo->method('findOneBy')->willReturn($komojuOrder);

        $this->logService->expects($this->once())
            ->method('writeLog')
            ->with(
                $this->equalTo('webhook[refund]'),
                $this->equalTo(122),
                $this->equalTo('refund confirmed (amount=200)'),
                $this->equalTo(true)
            );

        $object = $this->refundEvent('pay_partial', [
            (object)['id' => 'ref_a', 'amount' => 300],
            (object)['id' => 'ref_b', 'amount' => 200],
        ]);

        $this->service->paymentRefunded($object);

        $this->assertEquals(500, $komojuOrder->getRefundedAmount());
        $this->assertEquals('ref_a,ref_b', $komojuOrder->getRefundId());
    }

    /**
     * Regression: dashboard partial refund, then the remainder refunded from the
     * EC-CUBE admin. KOMOJU lists refunds newest-first, so the admin path used to
     * store an unsorted id set while the webhook compared a sorted one. The CAS
     * then saw a "new" refund set, rewrote the row, and logged the zero delta as
     * a phantom "refund confirmed (amount=0)" line on the order timeline.
     */
    public function testWebhookAfterAdminRefundDoesNotLogZeroDelta()
    {
        $orderStatus = new OrderStatus();
        $orderStatus->setId(OrderStatus::PAID);

        $eccubeOrder = new Order();
        $eccubeOrder->setId(24);
        $eccubeOrder->setPaymentTotal(6500);
        $eccubeOrder->setOrderStatus($orderStatus);

        // State the admin refund controller leaves behind: 2000 (dashboard) plus
        // 4500 (admin) = the full captured 6500, already recorded.
        $komojuOrder = new KomojuOrder();
        $komojuOrder->setOrder($eccubeOrder);
        $komojuOrder->setKomojuPaymentId('pay_o24');
        $komojuOrder->setCapturedAmount(6500);
        $komojuOrder->setRefundedAmount(6500);
        $komojuOrder->setRefundId(KomojuOrder::canonicalRefundIds(['ref_newest_9', 'ref_oldest_3']));

        $this->komojuOrderRepo->method('findOneBy')->willReturn($komojuOrder);

        // Even if the CAS were to claim the row, a zero delta must not be logged.
        $conn = $this->createMock(\Doctrine\DBAL\Connection::class);
        $conn->method('executeStatement')->willReturn(1);

        $cancelStatus = new OrderStatus();
        $cancelStatus->setId(OrderStatus::CANCEL);
        $statusRepo = $this->createMock(StubRepository::class);
        $statusRepo->method('find')->willReturn($cancelStatus);

        $this->entityManager = $this->createMock(\Doctrine\ORM\EntityManagerInterface::class);
        $this->entityManager->method('getConnection')->willReturn($conn);
        $this->entityManager->method('getRepository')
            ->willReturnCallback(function ($class) use ($statusRepo) {
                if ($class === KomojuOrder::class) return $this->komojuOrderRepo;
                if ($class === OrderStatus::class) return $statusRepo;
                return $this->createMock(StubRepository::class);
            });
        $this->service = new WebhookService($this->entityManager, $this->orderStateMachine, $this->logService, $this->purchaseFlow, $this->pointProcessor, $this->stockReduceProcessor, $this->mailService, $this->reservations, $this->mailExService);

        $this->logService->expects($this->never())->method('writeLog');

        // KOMOJU returns refunds newest-first.
        $object = $this->refundEvent('pay_o24', [
            (object)['id' => 'ref_newest_9', 'amount' => 4500],
            (object)['id' => 'ref_oldest_3', 'amount' => 2000],
        ]);

        $this->service->paymentRefunded($object);

        $this->assertEquals(6500, $komojuOrder->getRefundedAmount());
    }

    /**
     * The webhook's CAS compares refund_id as a string, so payload ordering must
     * not change the stored value.
     */
    public function testRefundIdIsOrderIndependent()
    {
        $orderStatus = new OrderStatus();
        $orderStatus->setId(OrderStatus::PAID);

        $eccubeOrder = new Order();
        $eccubeOrder->setId(125);
        $eccubeOrder->setPaymentTotal(6500);
        $eccubeOrder->setOrderStatus($orderStatus);

        $komojuOrder = new KomojuOrder();
        $komojuOrder->setOrder($eccubeOrder);
        $komojuOrder->setKomojuPaymentId('pay_order_indep');

        $this->komojuOrderRepo->method('findOneBy')->willReturn($komojuOrder);

        $this->service->paymentRefunded($this->refundEvent('pay_order_indep', [
            (object)['id' => 'zzz_late', 'amount' => 4500],
            (object)['id' => 'aaa_early', 'amount' => 2000],
        ]));

        $this->assertSame('aaa_early,zzz_late', $komojuOrder->getRefundId(),
            'refund_id must be stored in canonical (sorted) order');
    }

    /** @dataProvider refundWebhookStockLogProvider */
    public function testRefundWebhookLogsStockRestoredOnlyWhenCancelTransitionSucceeds($canCancel, $expectedLogs)
    {
        $orderStatus = (new OrderStatus())->setId(OrderStatus::PAID);
        $eccubeOrder = (new Order())->setId(126)->setPaymentTotal(4080)->setOrderStatus($orderStatus);
        $komojuOrder = new KomojuOrder();
        $komojuOrder->setOrder($eccubeOrder);
        $komojuOrder->setKomojuPaymentId('pay_ref_log');
        $komojuOrder->setCapturedAmount(4080);
        $this->komojuOrderRepo->method('findOneBy')->willReturn($komojuOrder);
        $this->orderStateMachine->method('can')->willReturn($canCancel);

        $logs = [];
        $this->logService->method('writeLog')->willReturnCallback(function ($api, $orderId, $msg, $protected = false) use (&$logs) {
            $logs[] = [$api, $orderId, $msg, $protected];
        });

        $this->service->paymentRefunded($this->refundEvent('pay_ref_log', [
            (object)['id' => 'ref_1', 'amount' => 4080],
        ]));

        $this->assertSame($expectedLogs, $logs);
    }

    public function refundWebhookStockLogProvider(): array
    {
        return [
            'cancel succeeds' => [true, [
                ['webhook[refund]', 126, 'refund confirmed (amount=4080)', true],
                ['webhook[refund]', 126, 'order cancelled; stock and points restored', true],
            ]],
            'not cancellable (e.g. delivered)' => [false, [
                ['webhook[refund]', 126, 'refund confirmed (amount=4080)', true],
            ]],
        ];
    }

    /** Resent payment.captured on a PAID or refunded-CANCEL order must not append another timeline entry. */
    /** @dataProvider capturedReplayStatusProvider */
    public function testCapturedReplayDoesNotDuplicateTimelineLog(int $statusId)
    {
        $order = (new Order())->setId(127)->setOrderStatus((new OrderStatus())->setId($statusId));
        $attempt = new KomojuOrder();
        $attempt->setOrder($order);
        $attempt->setKomojuPaymentId('pay_cap_replay');
        $attempt->setCapturedAt(new \DateTime('2026-11-01 00:00:00'));
        $this->komojuOrderRepo->method('findOneBy')->willReturn($attempt);
        $this->logService->expects($this->never())->method('writeLog');
        $this->mailService->expects($this->never())->method('sendOrderMail');

        $this->service->paymentCaptured($this->makeWebhookObject('pay_cap_replay', [
            'captured_at' => '2026-11-01T00:00:00Z',
        ]));
    }

    public function capturedReplayStatusProvider(): array
    {
        return [
            'already paid' => [OrderStatus::PAID],
            'refunded and cancelled' => [OrderStatus::CANCEL],
        ];
    }

    public function testAuthorizedReplayDoesNotDuplicateTimelineLog()
    {
        $order = (new Order())->setId(128)->setOrderStatus((new OrderStatus())->setId(OrderStatus::NEW));
        $attempt = new KomojuOrder();
        $attempt->setOrder($order);
        $attempt->setKomojuPaymentId('pay_auth_replay');
        $this->komojuOrderRepo->method('findOneBy')->willReturn($attempt);
        $this->connection = $this->createMock(\Doctrine\DBAL\Connection::class);
        $this->connection->method('executeStatement')->willReturn(0); // order already finalized
        $this->entityManager = $this->createMock(\Doctrine\ORM\EntityManagerInterface::class);
        $this->entityManager->method('getConnection')->willReturn($this->connection);
        $this->entityManager->method('getRepository')->willReturn($this->komojuOrderRepo);
        $this->service = new WebhookService($this->entityManager, $this->orderStateMachine, $this->logService, $this->purchaseFlow, $this->pointProcessor, $this->stockReduceProcessor, $this->mailService, $this->reservations, $this->mailExService);

        $this->logService->expects($this->never())->method('writeLog');
        $this->mailService->expects($this->never())->method('sendOrderMail');

        $this->service->paymentAuthorized($this->makeWebhookObject('pay_auth_replay'));
    }

    public function testCancelAndUpdatedWebhooksLogTimelineOnlyOnce()
    {
        $order = (new Order())->setId(129)->setOrderStatus((new OrderStatus())->setId(OrderStatus::PENDING));
        $attempt = new KomojuOrder();
        $attempt->setOrder($order);
        $attempt->setKomojuPaymentId('pay_cancel_replay');
        $this->komojuOrderRepo->method('findOneBy')->willReturn($attempt);
        $this->entityManager->method('find')->willReturn((new OrderStatus())->setId(OrderStatus::CANCEL));

        $logs = [];
        $this->logService->method('writeLog')->willReturnCallback(function ($api, $orderId, $msg, $protected = false) use (&$logs) {
            $logs[] = [$api, $orderId, $msg, $protected];
        });

        // First event claims cancellation and logs; companion + replays are silent no-ops.
        $this->service->paymentUpdated($this->makeWebhookObject('pay_cancel_replay', ['status' => 'cancelled']));
        $this->service->paymentCanceled($this->makeWebhookObject('pay_cancel_replay'));
        $this->service->paymentExpired($this->makeWebhookObject('pay_cancel_replay'));
        $this->service->paymentUpdated($this->makeWebhookObject('pay_cancel_replay', ['status' => 'cancelled']));

        $this->assertSame([
            ['webhook[updated]', 129, 'payment status changed to cancelled', true],
        ], $logs);
    }

    public function testCancelOnPaidOrderDoesNotWriteProtectedTimelineLog()
    {
        $order = (new Order())->setId(130)->setOrderStatus((new OrderStatus())->setId(OrderStatus::PAID));
        $attempt = new KomojuOrder();
        $attempt->setOrder($order);
        $attempt->setKomojuPaymentId('pay_paid_cancel');
        $attempt->setCapturedAt(new \DateTime('2026-11-01 00:00:00'));
        $this->komojuOrderRepo->method('findOneBy')->willReturn($attempt);

        $protectedLogs = [];
        $this->logService->method('writeLog')->willReturnCallback(function ($api, $orderId, $msg, $protected = false) use (&$protectedLogs) {
            if ($protected) {
                $protectedLogs[] = [$api, $orderId, $msg];
            }
        });

        $this->service->paymentCanceled($this->makeWebhookObject('pay_paid_cancel'));
        $this->service->paymentUpdated($this->makeWebhookObject('pay_paid_cancel', ['status' => 'cancelled']));

        $this->assertSame([], $protectedLogs);
    }

    // --- one session, several payments (a retry after a cancelled or failed payment) ---

    /** Order and attempt on session sess_retry whose bound payment is $payment. */
    private function retryAttempt(int $statusId, string $payment): array
    {
        $order = (new Order())->setId(140)->setOrderStatus((new OrderStatus())->setId($statusId));
        $order->setOrderItems([]);
        $attempt = new KomojuOrder();
        $attempt->setOrder($order);
        $attempt->setKomojuSessionId('sess_retry');
        $attempt->setKomojuPaymentId($payment);
        $this->komojuOrderRepo->method('findOneBy')->willReturnCallback(function ($criteria) use ($attempt) {
            return isset($criteria['komoju_payment_id']) && $criteria['komoju_payment_id'] !== $attempt->getKomojuPaymentId()
                ? null : $attempt;
        });
        return [$order, $attempt];
    }

    private function useServiceThatCanMarkPaid(): void
    {
        $paidStatus = (new OrderStatus())->setId(OrderStatus::PAID);
        $statusRepo = $this->createMock(StubRepository::class);
        $statusRepo->method('find')->willReturn($paidStatus);
        $em = $this->createMock(\Doctrine\ORM\EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($this->connection);
        $em->method('getRepository')->willReturnCallback(function ($class) use ($statusRepo) {
            return $class === OrderStatus::class ? $statusRepo : $this->komojuOrderRepo;
        });
        $this->service = new WebhookService($em, $this->orderStateMachine, $this->logService, $this->purchaseFlow, $this->pointProcessor, $this->stockReduceProcessor, $this->mailService, $this->reservations, $this->mailExService);
    }

    public function testCancelledPaymentKeepsOrderWhileItsSessionCanStillBePaid()
    {
        [$order, $attempt] = $this->retryAttempt(OrderStatus::PENDING, 'pay_a');
        $this->reservations->expects($this->once())->method('sessionFor')->with($order, 'sess_retry')
            ->willReturn(['id' => 'sess_retry', 'status' => 'pending', 'expired' => false,
                'payment' => ['id' => 'pay_b', 'status' => 'pending']]);
        $this->pointProcessor->expects($this->never())->method('rollback');
        $this->stockReduceProcessor->expects($this->never())->method('rollback');

        $this->service->paymentCanceled($this->makeWebhookObject('pay_a', ['session' => 'sess_retry']));

        $this->assertSame(OrderStatus::PENDING, $order->getOrderStatus()->getId());
        $this->assertNull($attempt->getCanceledAt());
    }

    /** Order 10: payment A was cancelled, the customer paid again on the same session, B was captured. */
    public function testCaptureOfRetryPaymentOnSameSessionCompletesOrder()
    {
        [$order, $attempt] = $this->retryAttempt(OrderStatus::PENDING, 'pay_a');
        $this->useServiceThatCanMarkPaid();
        $logs = [];
        $this->logService->method('writeLog')->willReturnCallback(function ($api, $orderId, $msg, $protected = false) use (&$logs) {
            $logs[] = [$msg, $protected];
        });
        $this->purchaseFlow->expects($this->once())->method('commit')->with($order);
        $this->mailService->expects($this->once())->method('sendOrderMail')->with($order);
        $this->stockReduceProcessor->expects($this->never())->method('rollback');

        $this->service->paymentCaptured($this->makeWebhookObject('pay_b', [
            'session' => 'sess_retry', 'captured_at' => '2026-11-27T08:29:33Z',
        ]));

        $this->assertSame(OrderStatus::PAID, $order->getOrderStatus()->getId());
        $this->assertSame('pay_b', $attempt->getKomojuPaymentId(), 'refunds must target the captured payment');
        $this->assertTrue($attempt->isCaptured());
        $this->assertContains(['payment pay_a superseded by pay_b on the same session', true], $logs);
        $this->assertContains(['payment captured', true], $logs);
    }

    public function testLateCancelOfSupersededPaymentLeavesPaidOrderAlone()
    {
        [$order, $attempt] = $this->retryAttempt(OrderStatus::PAID, 'pay_b');
        $attempt->setCapturedAt(new \DateTime('2026-11-27 08:29:33'));
        $this->reservations->expects($this->never())->method('sessionFor');
        $this->pointProcessor->expects($this->never())->method('rollback');
        $this->stockReduceProcessor->expects($this->never())->method('rollback');
        $this->orderStateMachine->expects($this->never())->method('apply');

        $this->service->paymentCanceled($this->makeWebhookObject('pay_a', ['session' => 'sess_retry']));

        $this->assertSame(OrderStatus::PAID, $order->getOrderStatus()->getId());
        $this->assertNull($attempt->getCanceledAt());
    }

    public function testCancelReleasesOrderOnceItsSessionCannotBePaid()
    {
        [$order, $attempt] = $this->retryAttempt(OrderStatus::PENDING, 'pay_a');
        $this->reservations->method('sessionFor')->willReturn(['id' => 'sess_retry', 'status' => 'completed',
            'payment' => ['id' => 'pay_a', 'status' => 'cancelled']]);
        $this->entityManager->method('find')->willReturn((new OrderStatus())->setId(OrderStatus::CANCEL));
        $this->pointProcessor->expects($this->once())->method('rollback')->with($order);
        $this->stockReduceProcessor->expects($this->once())->method('rollback')->with($order);

        $this->service->paymentCanceled($this->makeWebhookObject('pay_a', ['session' => 'sess_retry']));

        $this->assertSame(OrderStatus::CANCEL, $order->getOrderStatus()->getId());
        $this->assertNotNull($attempt->getCanceledAt());
    }

    public function testCaptureOfPaymentFromAnotherSessionIsRejected()
    {
        [$order, $attempt] = $this->retryAttempt(OrderStatus::PENDING, 'pay_a');
        $this->logService->expects($this->once())->method('writeLog')
            ->with('webhook[captured]', 140, 'rejected: payment mismatch');
        $this->purchaseFlow->expects($this->never())->method('commit');

        $this->service->paymentCaptured($this->makeWebhookObject('pay_x', ['session' => 'sess_other']));

        $this->assertSame('pay_a', $attempt->getKomojuPaymentId());
        $this->assertFalse($attempt->isCaptured());
        $this->assertSame(OrderStatus::PENDING, $order->getOrderStatus()->getId());
    }

    public function testSessionLookupFailureLeavesCancelForRedelivery()
    {
        [$order, $attempt] = $this->retryAttempt(OrderStatus::PENDING, 'pay_a');
        $this->reservations->method('sessionFor')->willThrowException(new \RuntimeException('KOMOJU session lookup failed: code=503'));
        $this->stockReduceProcessor->expects($this->never())->method('rollback');

        try {
            $this->service->paymentCanceled($this->makeWebhookObject('pay_a', ['session' => 'sess_retry']));
            $this->fail('the webhook must fail so KOMOJU redelivers it');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('lookup failed', $e->getMessage());
        }
        $this->assertSame(OrderStatus::PENDING, $order->getOrderStatus()->getId());
        $this->assertNull($attempt->getCanceledAt());
    }

    public function testSecondCaptureOnSessionIsFlaggedForReviewNotApplied()
    {
        [$order, $attempt] = $this->retryAttempt(OrderStatus::PAID, 'pay_a');
        $attempt->setCapturedAt(new \DateTime('2026-11-27 08:29:33'));
        $this->logService->expects($this->once())->method('writeLog')
            ->with('webhook[captured]', 140, 'captured payment pay_b not applied: order attempt is closed; review and refund in KOMOJU', true);
        $this->purchaseFlow->expects($this->never())->method('commit');
        $this->mailService->expects($this->never())->method('sendOrderMail');

        $this->service->paymentCaptured($this->makeWebhookObject('pay_b', ['session' => 'sess_retry']));

        $this->assertSame('pay_a', $attempt->getKomojuPaymentId());
    }

    /** The shop hears about money it must refund before the customer asks; once per payment. */
    public function testUnappliedCaptureEmailsShopOnceAcrossRedeliveries()
    {
        [$order, $attempt] = $this->retryAttempt(OrderStatus::PAID, 'pay_a');
        $attempt->setCapturedAt(new \DateTime('2026-11-27 08:29:33'));
        $logRepo = $this->createMock(StubRepository::class);
        $logRepo->method('findOneBy')->willReturnOnConsecutiveCalls(null, new KomojuLog());
        $em = $this->createMock(\Doctrine\ORM\EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($this->connection);
        $em->method('getRepository')->willReturnCallback(function ($class) use ($logRepo) {
            return $class === KomojuLog::class ? $logRepo : $this->komojuOrderRepo;
        });
        $service = new WebhookService($em, $this->orderStateMachine, $this->logService, $this->purchaseFlow, $this->pointProcessor, $this->stockReduceProcessor, $this->mailService, $this->reservations, $this->mailExService);
        $this->mailExService->expects($this->once())->method('sendUnappliedPaymentMail')->with($order, 'pay_b', 7160, 'JPY');
        $this->mailService->expects($this->never())->method('sendOrderMail');

        $event = $this->makeWebhookObject('pay_b', ['session' => 'sess_retry', 'amount' => 7160, 'currency' => 'JPY']);
        $service->paymentCaptured($event);
        $service->paymentCaptured($event);
    }

    public function testShopMailFailureIsLoggedWithoutFailingWebhook()
    {
        [, $attempt] = $this->retryAttempt(OrderStatus::PAID, 'pay_a');
        $attempt->setCapturedAt(new \DateTime('2026-11-27 08:29:33'));
        $this->mailExService->method('sendUnappliedPaymentMail')->willThrowException(new \RuntimeException('smtp down'));
        $logs = [];
        $this->logService->method('writeLog')->willReturnCallback(function ($api, $orderId, $msg, $protected = false) use (&$logs) {
            $logs[] = [$api, $orderId, $msg, $protected];
        });

        $this->service->paymentCaptured($this->makeWebhookObject('pay_b', ['session' => 'sess_retry']));

        $this->assertContains(['webhook[captured]', 140, 'shop notification for payment pay_b failed: smtp down', true], $logs);
    }

    /** A redelivered capture of the payment already applied (or refunded) is no news to the shop. */
    public function testReplayOfAppliedCaptureSendsNoShopMail()
    {
        [$order, $attempt] = $this->retryAttempt(OrderStatus::CANCEL, 'pay_a');
        $attempt->setCapturedAt(new \DateTime('2026-11-27 08:29:33'));
        $this->mailExService->expects($this->never())->method('sendUnappliedPaymentMail');

        $this->service->paymentCaptured($this->makeWebhookObject('pay_a', ['session' => 'sess_retry']));

        $this->assertSame(OrderStatus::CANCEL, $order->getOrderStatus()->getId());
    }
}
