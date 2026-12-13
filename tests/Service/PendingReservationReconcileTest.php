<?php

namespace Tests\Komoju42\Service;

use Doctrine\ORM\EntityManagerInterface;
use Eccube\Entity\Master\OrderStatus;
use Eccube\Entity\Order;
use Eccube\Service\PurchaseFlow\Processor\PointProcessor;
use Eccube\Service\PurchaseFlow\Processor\StockReduceProcessor;
use PHPUnit\Framework\TestCase;
use Plugin\Komoju42\Entity\KomojuOrder;
use Plugin\Komoju42\KomojuClient;
use Plugin\Komoju42\Repository\KomojuOrderRepository;
use Plugin\Komoju42\Service\ConfigService;
use Plugin\Komoju42\Service\KomojuClientFactory;
use Plugin\Komoju42\Service\LogService;
use Plugin\Komoju42\Service\PendingReservationService;

/** komoju:payments:reconcile releases stock for customers who never come back. */
class PendingReservationReconcileTest extends TestCase
{
    /** @var KomojuOrder[] */
    private $attempts = [];
    private $sessions = [];
    private $lastSession;
    private $pointProcessor;
    private $stockProcessor;

    private function attempt(int $id, string $sessionId, int $statusId = OrderStatus::PENDING): KomojuOrder
    {
        $order = (new Order())->setId(500 + $id)->setOrderStatus((new OrderStatus())->setId($statusId));
        $attempt = new KomojuOrder();
        $property = new \ReflectionProperty(KomojuOrder::class, 'id');
        if (PHP_VERSION_ID < 80100) {
            $property->setAccessible(true);
        }
        $property->setValue($attempt, $id);
        $attempt->setOrder($order);
        $attempt->setKomojuSessionId($sessionId);
        return $this->attempts[$id] = $attempt;
    }

    private function service(): PendingReservationService
    {
        $repo = $this->getMockBuilder(KomojuOrderRepository::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['findOpenPendingAttempts', 'findOneBy'])
            ->getMock();
        // The repository query owns the filtering; the cursor and batch size are what matter here.
        $repo->method('findOpenPendingAttempts')->willReturnCallback(function ($afterId, $limit) {
            $next = array_filter($this->attempts, static function ($attempt) use ($afterId) {
                return $attempt->getId() > $afterId;
            });
            ksort($next);
            return array_slice(array_values($next), 0, $limit);
        });
        $repo->method('findOneBy')->willReturnCallback(function ($criteria) {
            foreach ($this->attempts as $attempt) {
                if ($attempt->getOrder() === ($criteria['Order'] ?? null)) {
                    return $attempt;
                }
            }
            return null;
        });
        $connection = $this->createMock(\Doctrine\DBAL\Connection::class);
        $connection->method('executeStatement')->willReturn(1);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($connection);
        $em->method('getRepository')->willReturn($repo);
        $em->method('find')->willReturn((new OrderStatus())->setId(OrderStatus::CANCEL));

        $client = $this->createMock(KomojuClient::class);
        $client->method('getSession')->willReturnCallback(function ($id) {
            $this->lastSession = $id;
            return $this->sessions[$id] ?? null;
        });
        $client->method('getStatusCode')->willReturnCallback(function () {
            return isset($this->sessions[$this->lastSession]) ? 200 : 503;
        });
        $client->expects($this->never())->method('cancelSession');
        $factory = $this->createMock(KomojuClientFactory::class);
        $factory->method('create')->willReturn($client);
        $config = $this->createMock(ConfigService::class);
        $config->method('getConfigData')->willReturn(['secret_key' => 'sk_test']);
        $this->pointProcessor = $this->createMock(PointProcessor::class);
        $this->stockProcessor = $this->createMock(StockReduceProcessor::class);

        $shoppingFlow = static function () {
            throw new \RuntimeException('Shopping validators require an HTTP session');
        };
        return new PendingReservationService($em, $shoppingFlow,
            $this->pointProcessor, $this->stockProcessor,
            $this->createMock(LogService::class), $config, $factory);
    }

    public function testRestoresStockAndPointsOnceWithoutACustomerSession()
    {
        $service = $this->service();
        $before = new \DateTime();
        $this->assertSame(['checked' => 0, 'released' => 0, 'failed' => 0], $service->reconcileOpen($before, 1, 1));

        $attempt = $this->attempt(1, 'sess_cancelled');
        $this->sessions['sess_cancelled'] = ['status' => 'cancelled', 'payment' => null];
        $this->pointProcessor->expects($this->once())->method('rollback')->with($attempt->getOrder());
        $this->stockProcessor->expects($this->once())->method('rollback')->with($attempt->getOrder());

        $this->assertSame(['checked' => 1, 'released' => 1, 'failed' => 0], $service->reconcileOpen($before, 1, 1));
        $this->assertNotNull($attempt->getCanceledAt());
        $this->assertSame(OrderStatus::CANCEL, $attempt->getOrder()->getOrderStatus()->getId());
        $this->assertFalse($service->cancel($attempt, $attempt->getOrder()));
    }

    public function testReleasesOnlySessionsThatCanNoLongerBePaid()
    {
        $expired = $this->attempt(1, 'sess_expired');
        $live = $this->attempt(2, 'sess_live');
        $unreachable = $this->attempt(3, 'sess_unreachable');
        $paymentDead = $this->attempt(4, 'sess_dead');
        $this->sessions = [
            'sess_expired' => ['id' => 'sess_expired', 'status' => 'pending', 'expired' => true, 'payment' => null],
            'sess_live' => ['id' => 'sess_live', 'status' => 'pending', 'expired' => false, 'payment' => ['status' => 'pending']],
            'sess_dead' => ['id' => 'sess_dead', 'status' => 'completed', 'payment' => ['status' => 'expired']],
        ];
        $service = $this->service();
        $this->stockProcessor->expects($this->exactly(2))->method('rollback');

        $result = $service->reconcileOpen(new \DateTime(), 2, 100);

        $this->assertSame(['checked' => 4, 'released' => 2, 'failed' => 1], $result);
        $this->assertSame(OrderStatus::CANCEL, $expired->getOrder()->getOrderStatus()->getId());
        $this->assertSame(OrderStatus::CANCEL, $paymentDead->getOrder()->getOrderStatus()->getId());
        $this->assertSame(OrderStatus::PENDING, $live->getOrder()->getOrderStatus()->getId());
        $this->assertSame(OrderStatus::PENDING, $unreachable->getOrder()->getOrderStatus()->getId());
        $this->assertNull($live->getCanceledAt());
    }

    public function testStopsAtTheRunLimit()
    {
        foreach ([1, 2, 3] as $id) {
            $this->attempt($id, 'sess_' . $id);
            $this->sessions['sess_' . $id] = ['id' => 'sess_' . $id, 'status' => 'cancelled', 'payment' => null];
        }
        $service = $this->service();

        $result = $service->reconcileOpen(new \DateTime(), 50, 2);

        $this->assertSame(['checked' => 2, 'released' => 2, 'failed' => 0], $result);
        $this->assertSame(OrderStatus::PENDING, $this->attempts[3]->getOrder()->getOrderStatus()->getId());
    }
}
