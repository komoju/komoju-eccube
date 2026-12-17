<?php

namespace Tests\Komoju42\Service;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Eccube\Entity\Master\OrderStatus;
use Eccube\Entity\Order;
use Eccube\Service\PurchaseFlow\Processor\PointProcessor;
use Eccube\Service\PurchaseFlow\Processor\StockReduceProcessor;
use PDO;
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
    private $path;
    private $db;
    private $requests = [];
    private $clock = 0.0;
    private $onLookup;
    private $setupSeconds = 0.0;

    protected function setUp(): void
    {
        $this->path = tempnam(sys_get_temp_dir(), 'komoju-queue-');
        $this->db = new PDO('sqlite:' . $this->path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->db->exec('CREATE TABLE plg_komoju_config (id INTEGER PRIMARY KEY, reconcile_cursor INTEGER, reconcile_upper_id INTEGER)');
        $this->db->exec('INSERT INTO plg_komoju_config VALUES (1, 0, 0)');
        $this->db->exec('CREATE TABLE plg_komoju_order (id INTEGER PRIMARY KEY, canceled_at TEXT, captured_at TEXT)');
    }

    protected function tearDown(): void
    {
        $this->db = null;
        unlink($this->path . '.komoju-reconcile.lock');
        unlink($this->path);
    }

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
        $this->db->prepare('INSERT INTO plg_komoju_order (id) VALUES (?)')->execute([$id]);
        return $this->attempts[$id] = $attempt;
    }

    private function service(): PendingReservationService
    {
        $repo = $this->getMockBuilder(KomojuOrderRepository::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['findOpenPendingAttempts', 'findOneBy'])
            ->getMock();
        // The repository query owns the filtering; the cursor and batch size are what matter here.
        $repo->method('findOpenPendingAttempts')->willReturnCallback(function ($afterId, $upperId, $limit) {
            $next = array_filter($this->attempts, static function ($attempt) use ($afterId, $upperId) {
                return $attempt->getId() > $afterId && $attempt->getId() <= $upperId && !$attempt->getCanceledAt();
            });
            ksort($next);
            return array_slice(array_values($next), 0, $limit);
        });
        $repo->method('findOneBy')->willReturnCallback(function ($criteria) {
            return $this->attempts[$criteria['Order']->getId() - 500];
        });
        $connection = $this->createMock(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn(new class {
            public function getName() { return 'sqlite'; }
        });
        $connection->method('fetchAssociative')->willReturnCallback(fn ($sql) => $this->db->query($sql)->fetch(PDO::FETCH_ASSOC));
        $connection->method('fetchOne')->willReturnCallback(fn ($sql) => $this->db->query($sql)->fetchColumn());
        $connection->method('update')->willReturnCallback(function ($table, $data, $where) {
            $statement = $this->db->prepare("UPDATE $table SET reconcile_cursor = ?, reconcile_upper_id = ? WHERE id = ?");
            $statement->execute([$data['reconcile_cursor'], $data['reconcile_upper_id'], $where['id']]);
            return $statement->rowCount();
        });
        $connection->method('executeStatement')->willReturnCallback(function ($sql, $params) {
            $statement = $this->db->prepare($sql);
            $statement->execute($params);
            return $statement->rowCount();
        });
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($connection);
        $em->method('contains')->willReturn(true);
        $em->method('getRepository')->willReturn($repo);
        $em->method('find')->willReturn((new OrderStatus())->setId(OrderStatus::CANCEL));

        $client = $this->createMock(KomojuClient::class);
        $client->method('getSession')->willReturnCallback(function ($id, $timeoutMs) {
            $this->requests[] = [$id, $timeoutMs];
            if ($this->onLookup) {
                ($this->onLookup)();
            }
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
        $config->method('getConfigData')->willReturnCallback(function () {
            $this->clock += $this->setupSeconds;
            return ['secret_key' => 'sk_test'];
        });
        $this->pointProcessor = $this->createMock(PointProcessor::class);
        $this->stockProcessor = $this->createMock(StockReduceProcessor::class);

        $shoppingFlow = static function () {
            throw new \RuntimeException('Shopping validators require an HTTP session');
        };
        $service = $this->getMockBuilder(PendingReservationService::class)
            ->setConstructorArgs([$em, $shoppingFlow, $this->pointProcessor, $this->stockProcessor,
                $this->createMock(LogService::class), $config, $factory])
            ->onlyMethods(['now'])->getMock();
        $service->method('now')->willReturnCallback(fn () => $this->clock);
        return $service;
    }

    public function testRestoresStockAndPointsOnceWithoutACustomerSession()
    {
        $service = $this->service();
        $before = new \DateTime();
        $this->assertSame('complete', $service->reconcileOpen($before, 1, 1)['stop_reason']);

        $attempt = $this->attempt(1, 'sess_cancelled');
        $this->sessions['sess_cancelled'] = ['status' => 'cancelled', 'payment' => null];
        $this->pointProcessor->expects($this->once())->method('rollback')->with($attempt->getOrder());
        $this->stockProcessor->expects($this->once())->method('rollback')->with($attempt->getOrder());

        $result = $service->reconcileOpen($before, 1, 1);
        $this->assertSame([1, 1, 0, 'complete'], [$result['checked'], $result['released'], $result['failed'], $result['stop_reason']]);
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

        $this->assertSame([4, 2, 1, 1, 0], [$result['checked'], $result['released'], $result['failed'], $result['held'], $result['expired_pending']]);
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

        $this->assertSame([2, 2, 0, 'limit'], [$result['checked'], $result['released'], $result['failed'], $result['stop_reason']]);
        $this->assertSame(OrderStatus::PENDING, $this->attempts[3]->getOrder()->getOrderStatus()->getId());
    }

    public function testBlockedFirstFiveHundredCannotStarveLaterOrdersOrExtendTheSweep()
    {
        $this->db->beginTransaction();
        for ($id = 1; $id <= 500; ++$id) {
            $this->attempt($id, 'held_' . $id);
            $this->sessions['held_' . $id] = ['status' => 'pending', 'expired' => true, 'payment' => ['status' => 'pending']];
        }
        $later = $this->attempt(501, 'later');
        $this->db->commit();
        $this->sessions['later'] = ['status' => 'cancelled', 'payment' => null];
        $before = new \DateTime();
        $first = $this->service()->reconcileOpen($before, 50, 500);
        $this->assertSame([500, 500, 500, 501, 'limit'], [
            $first['held'], $first['expired_pending'], $first['cursor'], $first['upper_id'], $first['stop_reason'],
        ]);
        $this->assertNull($later->getCanceledAt());
        $new = $this->attempt(502, 'new');
        $this->sessions['new'] = ['status' => 'completed', 'payment' => ['status' => 'failed']];
        $second = $this->service()->reconcileOpen($before, 50, 500);
        $this->assertSame([1, 1, 'complete'], [$second['checked'], $second['released'], $second['stop_reason']]);
        $this->assertNotNull($later->getCanceledAt());
        $this->assertNull($new->getCanceledAt());
        $this->assertSame('later', $this->requests[500][0]);

        $this->sessions['held_1'] = ['status' => 'completed', 'payment' => ['status' => 'captured']];
        $third = $this->service()->reconcileOpen($before, 50, 501);
        $this->assertSame('held_1', $this->requests[501][0]);
        $this->assertSame([499, 1, 'complete'], [$third['expired_pending'], $third['released'], $third['stop_reason']]);
        $this->assertNull($this->attempts[1]->getCanceledAt());
        $this->assertNotNull($new->getCanceledAt());
    }

    public function testFailedLookupAdvancesAndIsRetriedOnlyAfterWrapping()
    {
        $first = $this->attempt(4, 'offline');
        $last = $this->attempt(8, 'ready');
        $this->sessions['ready'] = ['status' => 'cancelled', 'payment' => null];
        $before = new \DateTime();
        $result = $this->service()->reconcileOpen($before, 10, 1);
        $this->assertSame([1, 4], [$result['failed'], $result['cursor']]);
        $this->sessions['offline'] = $this->sessions['ready'];
        $this->service()->reconcileOpen($before, 10, 1);
        $this->assertNull($first->getCanceledAt());
        $this->assertNotNull($last->getCanceledAt());
        $this->service()->reconcileOpen($before, 10, 1);
        $this->assertNotNull($first->getCanceledAt());
        $this->assertSame(['offline', 'ready', 'offline'], array_column($this->requests, 0));
    }

    public function testBudgetExpiresMidBatchAndLeavesUnvisitedAttemptsForNextRun()
    {
        foreach (['one', 'two', 'three'] as $i => $id) {
            $this->attempt($i + 1, $id);
            $this->sessions[$id] = ['status' => 'pending', 'payment' => null];
        }
        $this->onLookup = function () { $this->clock += 0.5; };
        $before = new \DateTime();
        $first = $this->service()->reconcileOpen($before, 10, 10, 1);
        $this->assertSame([['one', 1000], ['two', 500]], $this->requests);
        $this->assertSame(['runtime', 2], [$first['stop_reason'], $first['cursor']]);
        $next = $this->service()->reconcileOpen($before, 10, 10, 1);
        $this->assertSame(['complete', 1, 'three'], [$next['stop_reason'], $next['checked'], $this->requests[2][0]]);
    }

    public function testBudgetSpentBeforeLookupDoesNotCountOrAdvanceTheAttempt()
    {
        $this->attempt(7, 'ready');
        $this->sessions['ready'] = ['status' => 'cancelled', 'payment' => null];
        $this->setupSeconds = 1;
        $before = new \DateTime();
        $first = $this->service()->reconcileOpen($before, 10, 10, 1);
        $this->assertSame([0, 0, 'runtime'], [$first['checked'], $first['cursor'], $first['stop_reason']]);
        $this->assertSame([], $this->requests);
        $this->assertSame(1, $this->service()->reconcileOpen($before, 10, 10, 2)['released']);
    }

    public function testOverlappingWorkerSkipsAndNextRunAcquiresTheLock()
    {
        $this->attempt(1, 'held');
        $this->sessions['held'] = ['status' => 'pending', 'payment' => null];
        $before = new \DateTime();
        $other = $this->service();
        $overlap = false;
        $this->onLookup = function () use ($before, $other, &$overlap) {
            $this->onLookup = null;
            $overlap = $other->reconcileOpen($before, 1, 1);
        };
        $this->service()->reconcileOpen($before, 1, 1);
        $this->assertNull($overlap);
        $this->assertSame(1, $other->reconcileOpen($before, 1, 1)['held']);
        $this->assertCount(2, $this->requests);
    }
}
