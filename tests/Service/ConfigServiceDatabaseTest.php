<?php

namespace Tests\Komoju42\Service;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Eccube\Common\EccubeConfig;
use Eccube\Entity\Payment;
use PDO;
use PHPUnit\Framework\TestCase;
use Plugin\Komoju42\Entity\KomojuPay;
use Plugin\Komoju42\Exception\PaymentAvailabilityException;
use Plugin\Komoju42\KomojuClient;
use Plugin\Komoju42\Service\ConfigService;
use Plugin\Komoju42\Service\KomojuClientFactory;
use Plugin\Komoju42\Service\Method\KomojuPayment;
use Tests\Komoju42\Support\QueryRecorder;

class ConfigServiceDatabaseTest extends TestCase
{
    private $db;
    private $service;
    private $entityManager;
    private $failureStage;
    private $flushed = false;
    private $configRepository;
    private $apiResponse = [['type_slug' => 'credit_card'], ['type_slug' => 'konbini'], ['type_slug' => 'wallet']];
    private $apiStatus = 200;
    private $apiKeys = [];

    protected function setUp(): void
    {
        $this->db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->db->exec('PRAGMA foreign_keys = ON');
        $this->db->exec('CREATE TABLE dtb_payment (id INTEGER PRIMARY KEY, payment_method TEXT, method_class TEXT, visible INTEGER NOT NULL, sort_no INTEGER)');
        $this->db->exec('CREATE TABLE dtb_delivery (id INTEGER PRIMARY KEY, visible INTEGER NOT NULL)');
        $this->db->exec('CREATE TABLE dtb_payment_option (payment_id INTEGER REFERENCES dtb_payment(id), delivery_id INTEGER REFERENCES dtb_delivery(id), PRIMARY KEY (payment_id, delivery_id))');
        $this->db->exec('CREATE TABLE plg_komoju_payments (name TEXT PRIMARY KEY, payment_id INTEGER REFERENCES dtb_payment(id), visibility_before_disable INTEGER)');
        foreach ([10 => 'Shop card', 11 => 'Shop konbini', 12 => 'Shop wallet', 14 => 'Unlinked KOMOJU'] as $id => $name) {
            $this->statement('INSERT INTO dtb_payment VALUES (?, ?, ?, ?, ?)', [$id, $name, KomojuPayment::class, $id === 14 ? 1 : 0, 20 - $id]);
        }
        $this->db->exec("INSERT INTO dtb_payment VALUES (13, 'Foreign method', 'OtherPayment', 1, 9)");
        $this->db->exec('INSERT INTO dtb_delivery VALUES (1, 1), (2, 0), (3, 1)');
        $this->db->exec('INSERT INTO dtb_payment_option VALUES (10, 1), (11, 2), (13, 1), (14, 1)');
        $this->db->exec("INSERT INTO plg_komoju_payments VALUES ('credit_card', 10, 0), ('konbini', 11, 0), ('wallet', 12, 1), ('foreign', 13, 1), ('missing', NULL, NULL)");

        $connection = $this->createMock(Connection::class);
        $connection->method('fetchAllAssociative')->willReturnCallback(function ($sql, $params = []) {
            if ($this->failureStage === 'read' && $this->flushed) {
                throw new \RuntimeException('Setup read failed');
            }
            return $this->statement($sql, $params)->fetchAll(PDO::FETCH_ASSOC);
        });
        $connection->method('beginTransaction')->willReturnCallback(function () { return $this->db->beginTransaction(); });
        $connection->method('commit')->willReturnCallback(function () {
            if ($this->failureStage === 'commit') {
                throw new \RuntimeException('Commit failed');
            }
            return $this->db->commit();
        });
        $connection->method('rollBack')->willReturnCallback(function () { return $this->db->rollBack(); });
        $connection->method('isTransactionActive')->willReturnCallback(function () { return $this->db->inTransaction(); });
        $this->entityManager = $this->createMock(EntityManagerInterface::class);
        $this->entityManager->method('getConnection')->willReturn($connection);
        $this->configRepository = new class {
            public $secretKey = 'sk_saved';
            public function getConfigByOrder($order = null) { return ['secret_key' => $this->secretKey]; }
        };
        $this->entityManager->method('getRepository')->willReturn($this->configRepository);
        $client = $this->createMock(KomojuClient::class);
        $client->method('getPaymentMethods')->willReturnCallback(function () {
            if ($this->apiResponse instanceof \Exception) {
                throw $this->apiResponse;
            }
            return $this->apiResponse;
        });
        $client->method('getStatusCode')->willReturnCallback(function () { return $this->apiStatus; });
        $factory = $this->createMock(KomojuClientFactory::class);
        $factory->method('create')->willReturnCallback(function ($key) use ($client) {
            $this->apiKeys[] = $key;
            return $client;
        });
        $this->service = new ConfigService($this->entityManager, $this->createMock(EccubeConfig::class), $factory);
    }

    public function testLegacyHiddenSetupUsesShopNamesWithoutSelectingOrChangingAnything(): void
    {
        $before = $this->databaseState();

        $this->assertSame(['methods' => [
            ['id' => 10, 'name' => 'Shop card', 'visible' => false, 'has_delivery' => true],
            ['id' => 11, 'name' => 'Shop konbini', 'visible' => false, 'has_delivery' => false],
            ['id' => 12, 'name' => 'Shop wallet', 'visible' => false, 'has_delivery' => false],
        ], 'ready' => false, 'show_resume' => true], $this->service->getPaymentSetup());
        $this->assertSame($before, $this->databaseState());
        $this->assertSame([], $this->apiKeys, 'Dashboard readiness must not contact KOMOJU.');
    }

    /** @dataProvider readinessStates */
    public function testReadinessNeedsTheSamePaymentVisibleAndAssignedToVisibleDelivery(bool $paymentVisible, bool $deliveryVisible, bool $expected): void
    {
        // Card remains hidden but assigned to an active delivery. Foreign and
        // unlinked payments remain visible and assigned; neither makes us ready.
        $this->statement('UPDATE dtb_payment SET visible = ? WHERE id = 11', [(int) $paymentVisible]);
        $this->statement('UPDATE dtb_delivery SET visible = ? WHERE id = 2', [(int) $deliveryVisible]);

        $setup = $this->service->getPaymentSetup();

        $this->assertSame($expected, $setup['ready']);
        $this->assertTrue($setup['show_resume'], 'The hidden card must remain recoverable.');
        $this->assertSame($paymentVisible, $setup['methods'][1]['visible']);
        $this->assertSame($deliveryVisible, $setup['methods'][1]['has_delivery']);
    }

    public function readinessStates(): array
    {
        return [
            'hidden payment and hidden delivery' => [false, false, false],
            'hidden payment and active delivery' => [false, true, false],
            'visible payment and hidden delivery' => [true, false, false],
            'visible payment and active delivery' => [true, true, true],
        ];
    }

    public function testVisibleUnassignedMethodDoesNotBorrowAnotherMethodsDelivery(): void
    {
        $this->db->exec('UPDATE dtb_payment SET visible = 1 WHERE id = 12');

        $setup = $this->service->getPaymentSetup();

        $this->assertFalse($setup['ready']);
        $this->assertSame(['id' => 12, 'name' => 'Shop wallet', 'visible' => true, 'has_delivery' => false], $setup['methods'][2]);
    }

    public function testMultipleDeliveriesStillShowEachPaymentOnce(): void
    {
        $this->db->exec('INSERT INTO dtb_payment_option VALUES (10, 2), (10, 3)');
        $this->db->exec('UPDATE dtb_payment SET visible = 1 WHERE id = 10');

        $setup = $this->service->getPaymentSetup();

        $this->assertSame([10, 11, 12], array_column($setup['methods'], 'id'));
        $this->assertTrue($setup['methods'][0]['has_delivery']);
        $this->assertTrue($setup['ready']);
    }

    public function testNoLinkedKomojuMethodsIsNotReady(): void
    {
        $this->db->exec('DELETE FROM plg_komoju_payments WHERE payment_id IN (10, 11, 12)');

        $this->assertSame(['methods' => [], 'ready' => false, 'show_resume' => true], $this->service->getPaymentSetup());
    }

    /** @dataProvider availableResponses */
    public function testRecoveryChoicesOnlyIncludeRegisteredAvailableMethods($response, array $expectedIds): void
    {
        $this->apiResponse = $response;
        // An unavailable visible method is preserved, not silently hidden or offered.
        $this->db->exec('UPDATE dtb_payment SET visible = 1 WHERE id = 11');
        $this->db->exec('UPDATE dtb_delivery SET visible = 1 WHERE id = 2');
        $before = $this->databaseState();

        $setup = $this->service->getAvailablePaymentSetup();

        $this->assertSame($expectedIds, array_column($setup['methods'], 'id'));
        $this->assertFalse($setup['ready']);
        $this->assertSame($before, $this->databaseState());
        $this->assertSame(['sk_saved'], $this->apiKeys);
        if ($expectedIds) {
            $this->assertSame(['id' => 10, 'name' => 'Shop card', 'visible' => false, 'has_delivery' => true], $setup['methods'][0]);
        }
    }

    public function availableResponses(): array
    {
        $methods = [
            ['type_slug' => 'credit_card'], ['type_slug' => 'wallet'],
            ['type_slug' => 'new_method'], ['type_slug' => 'foreign'], ['type_slug' => 'missing'],
        ];
        return [
            'flat response' => [$methods, [10, 12]],
            'wrapped response' => [['data' => $methods], [10, 12]],
            'no enabled methods' => [[], []],
            'no enabled methods wrapped' => [['data' => []], []],
            'only unregistered method' => [[['type_slug' => 'new_method']], []],
        ];
    }

    public function testConflictingMappingsAreNeitherReadyNorOfferedEvenIfOneSlugIsAvailable(): void
    {
        $this->db->exec("INSERT INTO plg_komoju_payments VALUES ('legacy_card', 10, 1)");
        $this->db->exec('UPDATE dtb_payment SET visible = 1 WHERE id = 10');
        $this->apiResponse = [['type_slug' => 'credit_card']];
        $before = $this->databaseState();
        $this->assertFalse($this->service->getPaymentSetup()['ready']);
        $this->assertSame(['methods' => [], 'ready' => false, 'show_resume' => true], $this->service->getAvailablePaymentSetup());
        $this->assertSame($before, $this->databaseState());
    }

    /** @dataProvider availabilityFailures */
    public function testLookupFailuresBlockRenderingAndResumptionWithoutChangingSettings($response, int $status): void
    {
        $this->apiResponse = $response;
        $this->apiStatus = $status;
        $before = $this->databaseState();
        foreach (['getAvailablePaymentSetup' => [], 'resumePaymentMethods' => [[10, 11]]] as $method => $args) {
            try {
                $this->service->$method(...$args);
                $this->fail('Unverified payment methods must not be offered or resumed.');
            } catch (PaymentAvailabilityException $e) {
                $this->assertSame('komoju_payment.admin.config.resume.check_failed', $e->getMessage());
                $this->assertSame($before, $this->databaseState());
                $this->assertFalse($this->db->inTransaction());
            }
        }
    }

    public function availabilityFailures(): array
    {
        return [
            'invalid credentials' => [[['type_slug' => 'credit_card']], 401],
            'forbidden' => [[], 403],
            'API outage' => [[], 503],
            'transport exception' => [new \RuntimeException('Sensitive upstream details'), 0],
            'empty body' => [null, 200],
            'non-JSON body' => ['invalid', 200],
            'malformed envelope' => [['data' => null], 200],
            'non-array methods' => [['data' => 'invalid'], 200],
            'missing slug' => [[['name' => 'Unknown']], 200],
            'empty slug' => [[['type_slug' => '']], 200],
            'blank slug' => [[['type_slug' => '  ']], 200],
            'duplicate slug' => [[['type_slug' => 'credit_card'], ['type_slug' => 'credit_card']], 200],
            'not a list' => [['error' => ['type_slug' => 'credit_card']], 200],
            'invalid slug type' => [[['type_slug' => []]], 200],
            'partially malformed response' => [[['type_slug' => 'credit_card'], null], 200],
        ];
    }

    public function testMissingCredentialsNeverOfferOrResumeUnverifiedMethods(): void
    {
        $this->configRepository->secretKey = '';
        $before = $this->databaseState();
        foreach (['getAvailablePaymentSetup' => [], 'resumePaymentMethods' => [[10]]] as $method => $args) {
            try {
                $this->service->$method(...$args);
                $this->fail('Saved credentials are required.');
            } catch (PaymentAvailabilityException $e) {
                $this->assertSame('komoju_payment.admin.config.resume.credentials_required', $e->getMessage());
                $this->assertSame($before, $this->databaseState());
            }
        }
        $this->assertSame([], $this->apiKeys);
    }

    /** @dataProvider changedAvailability */
    public function testSubmissionRechecksCurrentCredentialsAndRejectsTheWholeStaleSelection(array $response): void
    {
        $this->assertSame([10, 11, 12], array_column($this->service->getAvailablePaymentSetup()['methods'], 'id'));
        $this->configRepository->secretKey = 'sk_changed';
        $this->apiResponse = $response;
        $this->prepareSelectedEntities();
        $before = $this->databaseState();
        try {
            $this->service->resumePaymentMethods([10, 11]);
            $this->fail('A stale selection must not partially enable payments.');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame($before, $this->databaseState());
            $this->assertSame(['sk_saved', 'sk_changed'], $this->apiKeys);
            $this->assertFalse($this->db->inTransaction());
        }
    }

    public function changedAvailability(): array
    {
        return [
            'one method removed' => [[['type_slug' => 'credit_card']]],
            'all methods removed' => [[]],
        ];
    }

    public function testResumeReturnsCommittedSetupWithoutAssigningMissingDeliveries(): void
    {
        $this->apiResponse = [['type_slug' => 'credit_card'], ['type_slug' => 'konbini']];
        $this->prepareSelectedEntities();
        $this->entityManager->expects($this->never())->method('clear');
        $before = $this->databaseState();

        $setup = $this->service->resumePaymentMethods([10, 11]);

        $this->assertSame(['methods' => [
            ['id' => 10, 'name' => 'Shop card', 'visible' => true, 'has_delivery' => true],
            ['id' => 11, 'name' => 'Shop konbini', 'visible' => true, 'has_delivery' => false],
        ], 'ready' => true, 'show_resume' => false], $setup);
        $this->assertSame([10, 11, 12], array_column($this->service->getPaymentSetup()['methods'], 'id'));
        $after = $this->databaseState();
        $this->assertSame($before['dtb_delivery'], $after['dtb_delivery']);
        $this->assertSame($before['dtb_payment_option'], $after['dtb_payment_option']);
        $snapshots = $this->statement('SELECT visibility_before_disable FROM plg_komoju_payments ORDER BY rowid')->fetchAll(PDO::FETCH_COLUMN);
        $this->assertSame([null, null, 1, 1, null], array_map(fn ($v) => $v === null ? null : (int) $v, $snapshots));
        $this->assertFalse($this->db->inTransaction());
    }

    /** @dataProvider transactionFailures */
    public function testFailureRollsBackVisibilityAndSnapshotsForEverySelectedMethod(string $stage): void
    {
        $this->prepareSelectedEntities();
        $this->failureStage = $stage;
        $this->entityManager->expects($this->once())->method('clear');
        $before = $this->databaseState();

        try {
            $this->service->resumePaymentMethods([10, 11]);
            $this->fail('A failed recovery must not be reported as successful.');
        } catch (\RuntimeException $e) {
            $this->assertSame($before, $this->databaseState());
            $this->assertFalse($this->db->inTransaction());
        }
    }

    public function transactionFailures(): array
    {
        return [
            'flush after first payment' => ['flush'],
            'setup read after flush' => ['read'],
            'commit after flush' => ['commit'],
        ];
    }

    private function prepareSelectedEntities(): void
    {
        $pays = [];
        foreach (['credit_card' => 10, 'konbini' => 11] as $name => $id) {
            $payment = (new Payment())->setId($id)->setMethodClass(KomojuPayment::class)->setVisible(false);
            $pays[] = (new KomojuPay())->setName($name)->setPayment($payment)->setVisibilityBeforeDisable(false);
        }
        $this->entityManager->method('createQueryBuilder')->willReturn(new QueryRecorder(['getResult' => $pays]));
        // Stand in for ORM change-set persistence while executing real database
        // writes, including a partial flush that requires the outer transaction.
        $this->entityManager->method('flush')->willReturnCallback(function () use ($pays) {
            foreach ($pays as $pay) {
                $this->statement('UPDATE dtb_payment SET visible = ? WHERE id = ?', [(int) $pay->getPayment()->isVisible(), $pay->getPayment()->getId()]);
                $this->statement('UPDATE plg_komoju_payments SET visibility_before_disable = ? WHERE name = ?', [$pay->getVisibilityBeforeDisable(), $pay->getName()]);
                if ($this->failureStage === 'flush') {
                    throw new \RuntimeException('Flush failed after writing one payment');
                }
            }
            $this->flushed = true;
        });
    }

    private function statement(string $sql, array $params = []): \PDOStatement
    {
        $statement = $this->db->prepare($sql);
        $statement->execute($params);
        return $statement;
    }

    private function databaseState(): array
    {
        $state = [];
        foreach (['dtb_payment', 'dtb_delivery', 'dtb_payment_option', 'plg_komoju_payments'] as $table) {
            $state[$table] = $this->statement('SELECT * FROM ' . $table . ' ORDER BY rowid')->fetchAll(PDO::FETCH_ASSOC);
        }
        return $state;
    }
}
