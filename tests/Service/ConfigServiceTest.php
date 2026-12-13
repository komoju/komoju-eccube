<?php

namespace Tests\Komoju42\Service;

use Plugin\Komoju42\Entity\KomojuConfig;
use Plugin\Komoju42\Entity\KomojuPay;
use Plugin\Komoju42\Service\ConfigService;
use Plugin\Komoju42\Service\KomojuClientFactory;
use Plugin\Komoju42\Service\Method\KomojuPayment;
use Plugin\Komoju42\KomojuClient;
use Eccube\Common\EccubeConfig;
use Eccube\Entity\Payment;
use Eccube\Entity\MailTemplate;
use Eccube\Entity\PaymentOption;
use PHPUnit\Framework\TestCase;
use Eccube\Entity\Delivery;
use Tests\Komoju42\Support\QueryRecorder;

class ConfigServiceTest extends TestCase
{
    private $entityManager;
    private $eccubeConfig;
    private $clientFactory;
    private $service;

    protected function setUp(): void
    {
        $this->entityManager = $this->createMock(\Doctrine\ORM\EntityManagerInterface::class);
        $this->eccubeConfig = $this->createMock(EccubeConfig::class);
        $this->clientFactory = $this->createMock(KomojuClientFactory::class);
        $this->service = new ConfigService($this->entityManager, $this->eccubeConfig, $this->clientFactory);
    }

    // --- syncPaymentMethods ---

    public function testSyncEmptyKeyReturnsFalse()
    {
        $this->assertFalse($this->service->syncPaymentMethods(''));
    }

    public function testSyncNullKeyReturnsFalse()
    {
        $this->assertFalse($this->service->syncPaymentMethods(null));
    }

    public function testSyncApiFailureReturnsFalse()
    {
        $client = $this->createMock(KomojuClient::class);
        $client->method('getPaymentMethods')->willReturn(null);
        $client->method('getStatusCode')->willReturn(500);

        $this->clientFactory->method('create')->willReturn($client);

        $this->assertFalse($this->service->syncPaymentMethods('sk_test'));
    }

    public function testSyncApiNon200ReturnsFalse()
    {
        $client = $this->createMock(KomojuClient::class);
        $client->method('getPaymentMethods')->willReturn(['data' => []]);
        $client->method('getStatusCode')->willReturn(401);

        $this->clientFactory->method('create')->willReturn($client);

        $this->assertFalse($this->service->syncPaymentMethods('sk_bad'));
    }

    public function testSyncApiEmptyResponseReturnsFalse()
    {
        $client = $this->createMock(KomojuClient::class);
        $client->method('getPaymentMethods')->willReturn([]);
        $client->method('getStatusCode')->willReturn(200);

        $this->clientFactory->method('create')->willReturn($client);

        $this->assertFalse($this->service->syncPaymentMethods('sk_test'));
    }

    public function testSyncApiNonArrayDataReturnsFalse()
    {
        $client = $this->createMock(KomojuClient::class);
        $client->method('getPaymentMethods')->willReturn(['data' => 'not_array']);
        $client->method('getStatusCode')->willReturn(200);

        $this->clientFactory->method('create')->willReturn($client);

        $this->assertFalse($this->service->syncPaymentMethods('sk_test'));
    }

    /** @dataProvider invalidSyncResponses */
    public function testInvalidSyncNeverAppliesEvenTheValidPrefix(array $response): void
    {
        $client = $this->createMock(KomojuClient::class);
        $client->method('getStatusCode')->willReturn(200);
        $client->method('getPaymentMethods')->willReturn($response);
        $this->clientFactory->method('create')->willReturn($client);
        $this->entityManager->expects($this->never())->method('flush');
        $this->recordWrites();
        $existing = (new KomojuPay())->setName('credit_card')->setDispName('Original');
        $this->repositories([KomojuPay::class => ['findBy' => [$existing]]]);

        $this->assertFalse($this->service->syncPaymentMethods('sk'));
        $this->assertSame('Original', $existing->getDispName());
        $this->assertSame([], $this->persisted);
        $this->assertSame([], $this->removed);
    }

    public function invalidSyncResponses(): array
    {
        $card = ['type_slug' => 'credit_card', 'name_en' => 'Updated'];
        return [
            'empty envelope' => [['data' => []]],
            'null envelope' => [['data' => null]],
            'duplicate slug' => [[$card, $card]],
            'missing slug' => [['data' => [$card, ['name_en' => 'Unknown']]]],
            'missing label' => [[$card, ['type_slug' => 'wallet']]],
            'invalid label' => [[$card, ['type_slug' => 'wallet', 'name_ja' => ['Wallet']]]],
            'invalid row' => [[$card, null]],
        ];
    }

    public function testSyncDoesNotRetireAPaymentSharedWithAnAvailableSlug(): void
    {
        $payment = (new Payment())->setId(10)->setVisible(true)->setMethodClass(KomojuPayment::class);
        $card = (new KomojuPay())->setName('credit_card')->setPayment($payment)->setDispName('Original');
        $legacy = (new KomojuPay())->setName('legacy_card')->setPayment($payment);
        $this->repositories([KomojuPay::class => ['findBy' => [$card, $legacy]]]);
        $client = $this->createMock(KomojuClient::class);
        $client->method('getStatusCode')->willReturn(200);
        $client->method('getPaymentMethods')->willReturn([['type_slug' => 'credit_card', 'name_en' => 'Updated']]);
        $this->clientFactory->method('create')->willReturn($client);
        $this->entityManager->expects($this->never())->method('flush');
        $this->entityManager->expects($this->never())->method('remove');

        $this->assertFalse($this->service->syncPaymentMethods('sk'));
        $this->assertTrue($payment->isVisible());
        $this->assertSame('Original', $card->getDispName());
        $this->assertSame($payment, $legacy->getPayment());
    }

    /** @dataProvider foreignMappings */
    public function testForeignMappingBlocksTheEntireSync(string $slug): void
    {
        $card = (new KomojuPay())->setName('credit_card')->setDispName('Original')
            ->setPayment((new Payment())->setId(10)->setMethodClass(KomojuPayment::class));
        $foreign = (new Payment())->setId(11)->setVisible(true)->setMethodClass('Other');
        $mapping = (new KomojuPay())->setName($slug)->setPayment($foreign);
        $this->repositories([KomojuPay::class => ['findBy' => [$card, $mapping]]]);
        $client = $this->createMock(KomojuClient::class);
        $client->method('getStatusCode')->willReturn(200);
        $client->method('getPaymentMethods')->willReturn([
            ['type_slug' => 'credit_card', 'name_en' => 'Updated'],
            ['type_slug' => 'paypay', 'name_en' => 'PayPay'],
        ]);
        $this->clientFactory->method('create')->willReturn($client);
        $this->entityManager->expects($this->never())->method('flush');
        $this->recordWrites();

        $this->assertFalse($this->service->syncPaymentMethods('sk'));
        $this->assertSame([], $this->persisted);
        $this->assertSame([], $this->removed);
        $this->assertSame('Original', $card->getDispName());
        $this->assertSame($foreign, $mapping->getPayment());
        $this->assertTrue($foreign->isVisible());
    }

    public function foreignMappings(): array
    {
        return ['still offered' => ['paypay'], 'being retired' => ['legacy']];
    }

    // --- getConfigData ---

    public function testGetConfigDataDelegatesToRepo()
    {
        $expectedConfig = ['secret_key' => 'sk_123', 'publishable_key' => 'pk_123'];

        $configRepo = $this->createMock(StubConfigRepository::class);
        $configRepo->method('getConfigByOrder')->willReturn($expectedConfig);

        $this->entityManager->method('getRepository')
            ->with(KomojuConfig::class)
            ->willReturn($configRepo);

        $result = $this->service->getConfigData(null);
        $this->assertEquals($expectedConfig, $result);
    }

    public function testGetConfigDataPassesOrder()
    {
        $order = new \Eccube\Entity\Order();
        $order->setId(42);

        $configRepo = $this->createMock(StubConfigRepository::class);
        $configRepo->expects($this->once())
            ->method('getConfigByOrder')
            ->with($order)
            ->willReturn(['secret_key' => 'sk_for_order']);

        $this->entityManager->method('getRepository')
            ->with(KomojuConfig::class)
            ->willReturn($configRepo);

        $result = $this->service->getConfigData($order);
        $this->assertEquals('sk_for_order', $result['secret_key']);
    }

    // --- hasPaymentMethods ---

    public function testHasPaymentMethodsTrue()
    {
        $pay = new KomojuPay();
        $repo = $this->createMock(StubRepository::class);
        $repo->method('findBy')->willReturn([$pay]);

        $this->entityManager->method('getRepository')
            ->with(KomojuPay::class)
            ->willReturn($repo);

        $this->assertTrue($this->service->hasPaymentMethods());
    }

    public function testHasPaymentMethodsFalse()
    {
        $repo = $this->createMock(StubRepository::class);
        $repo->method('findBy')->willReturn([]);

        $this->entityManager->method('getRepository')
            ->with(KomojuPay::class)
            ->willReturn($repo);

        $this->assertFalse($this->service->hasPaymentMethods());
    }

    public function testResumeOnlySelectedMethodsPreservesShopSettingsAndPendingSnapshots()
    {
        $selected = (new Payment())->setId(10)->setMethodClass(KomojuPayment::class)
            ->setMethod('Shop card')->setVisible(false)->setSortNo(9)
            ->setCharge(350)->setRuleMin(1500)->setRuleMax(75000);
        $unassigned = (new Payment())->setId(11)->setMethodClass(KomojuPayment::class)
            ->setMethod('Shop konbini')->setVisible(false);
        $hidden = (new Payment())->setId(12)->setMethodClass(KomojuPayment::class)->setVisible(false);
        $visible = (new Payment())->setId(13)->setMethodClass(KomojuPayment::class)->setVisible(true);
        $foreign = (new Payment())->setId(14)->setMethodClass('OtherPayment')->setVisible(false);
        $orphan = (new Payment())->setId(15)->setMethodClass(KomojuPayment::class)->setVisible(false);
        $card = (new KomojuPay())->setName('credit_card')->setDispName('API card')
            ->setSortNo(1)->setEnabled(false)->setPayment($selected)->setVisibilityBeforeDisable(false);
        $konbini = (new KomojuPay())->setName('konbini')->setPayment($unassigned)->setVisibilityBeforeDisable(false);
        $hiddenMethod = (new KomojuPay())->setPayment($hidden)->setVisibilityBeforeDisable(false);
        $visibleMethod = (new KomojuPay())->setPayment($visible)->setVisibilityBeforeDisable(true);
        $foreignMethod = (new KomojuPay())->setPayment($foreign)->setVisibilityBeforeDisable(false);
        $untouched = [$hidden, $visible, $foreign, $orphan, $hiddenMethod, $visibleMethod, $foreignMethod];
        $before = serialize($untouched);
        $delivery = (new Delivery())->setId(1)->setVisible(true);
        $option = (new PaymentOption())->setPayment($selected)->setDelivery($delivery);
        $delivery->addPaymentOption($option);
        $setup = ['methods' => [
            ['id' => 10, 'name' => 'Shop card', 'visible' => true, 'has_delivery' => true],
            ['id' => 11, 'name' => 'Shop konbini', 'visible' => true, 'has_delivery' => false],
        ], 'ready' => true, 'show_resume' => false];
        $this->entityManager->method('createQueryBuilder')->willReturn(new QueryRecorder(['getResult' => [$card, $konbini]]));
        $connection = $this->connection(0);
        $connection->method('fetchAllAssociative')->willReturn($setup['methods']);
        $connection->expects($this->exactly(2))->method('beginTransaction');
        $connection->expects($this->exactly(2))->method('commit');
        $connection->expects($this->never())->method('rollBack');
        $this->entityManager->expects($this->exactly(3))->method('flush');
        $this->entityManager->expects($this->never())->method('remove');
        $this->availableMethods();
        $this->repositories([
            KomojuConfig::class => ['getConfigByOrder' => ['secret_key' => 'sk_saved']],
            KomojuPay::class => ['findBy' => [$card, $konbini, $hiddenMethod, $visibleMethod]],
            MailTemplate::class => ['findOneBy' => new MailTemplate()],
        ]);

        for ($attempt = 0; $attempt < 2; $attempt++) {
            $this->assertSame($setup, $this->service->resumePaymentMethods([10, 11, 10]));
            $this->assertTrue($selected->isVisible());
            $this->assertTrue($unassigned->isVisible());
            $this->assertNull($card->getVisibilityBeforeDisable());
            $this->assertNull($konbini->getVisibilityBeforeDisable());
            $this->assertSame($before, serialize($untouched));
            $this->assertSame(['Shop card', 9, 350, 1500, 75000, KomojuPayment::class], [
                $selected->getMethod(), $selected->getSortNo(), $selected->getCharge(),
                $selected->getRuleMin(), $selected->getRuleMax(), $selected->getMethodClass(),
            ]);
            $this->assertSame(['credit_card', 'API card', 1, false, $selected], [
                $card->getName(), $card->getDispName(), $card->getSortNo(), $card->isEnabled(), $card->getPayment(),
            ]);
            $this->assertSame([$option], $delivery->getPaymentOptions());
            $this->assertSame($delivery, $option->getDelivery());
            $this->assertSame($selected, $option->getPayment());
        }

        $this->service->enablePlugin();
        $this->assertTrue($selected->isVisible(), 'An old hidden snapshot must not undo explicit resumption.');
        $this->assertTrue($unassigned->isVisible());
        $this->assertFalse($hidden->isVisible());
        $this->assertTrue($visible->isVisible());
    }

    /** @dataProvider invalidResumeSelections */
    public function testResumeRejectsMalformedSelectionBeforeDatabaseAccess(array $selection)
    {
        $this->entityManager->expects($this->never())->method('getConnection');
        $this->entityManager->expects($this->never())->method('createQueryBuilder');
        $this->entityManager->expects($this->never())->method('flush');
        $this->expectException(\InvalidArgumentException::class);

        $this->service->resumePaymentMethods($selection);
    }

    public function invalidResumeSelections(): array
    {
        return [
            'empty' => [[]],
            'zero' => [[0]],
            'negative' => [[-1]],
            'numeric string' => [['10']],
            'decimal' => [[10.0]],
            'true' => [[true]],
            'false' => [[false]],
            'null' => [[null]],
            'nested array' => [[[10]]],
            'valid followed by invalid' => [[10, '11']],
        ];
    }

    /** @dataProvider unavailableResumeSelections */
    public function testResumeRejectsEntireSelectionWhenAnyIdIsUnavailable(array $selection)
    {
        $this->availableMethods();
        $this->repositories([KomojuConfig::class => ['getConfigByOrder' => ['secret_key' => 'sk_saved']]]);
        $payment = (new Payment())->setId(10)->setMethodClass(KomojuPayment::class)->setVisible(false);
        $pay = (new KomojuPay())->setName('credit_card')->setPayment($payment)->setVisibilityBeforeDisable(false);
        $found = in_array(10, $selection, true) ? [$pay] : [];
        $this->entityManager->method('createQueryBuilder')->willReturn(new QueryRecorder(['getResult' => $found]));
        $connection = $this->connection(0);
        $connection->method('isTransactionActive')->willReturn(true);
        $connection->expects($this->once())->method('beginTransaction');
        $connection->expects($this->once())->method('rollBack');
        $connection->expects($this->never())->method('commit');
        $this->entityManager->expects($this->never())->method('persist');
        $this->entityManager->expects($this->never())->method('flush');

        try {
            $this->service->resumePaymentMethods($selection);
            $this->fail('No part of an unavailable selection may be resumed.');
        } catch (\InvalidArgumentException $e) {
            $this->assertFalse($payment->isVisible());
            $this->assertFalse($pay->getVisibilityBeforeDisable());
        }
    }

    public function unavailableResumeSelections(): array
    {
        return [
            'unknown alone' => [[999]],
            'known and unknown' => [[10, 999]],
            'known and foreign' => [[10, 14]],
            'orphan' => [[15]],
        ];
    }

    /** @dataProvider ambiguousMappings */
    public function testAmbiguousPaymentBlocksTheWholeResumeBatch(string $alias, bool $reverse): void
    {
        $this->availableMethods();
        $this->repositories([KomojuConfig::class => ['getConfigByOrder' => ['secret_key' => 'sk_saved']]]);
        $card = (new Payment())->setId(10)->setVisible(false);
        $other = (new Payment())->setId(11)->setVisible(false);
        $pays = [
            (new KomojuPay())->setPayment($other)->setName('konbini')->setVisibilityBeforeDisable(false),
            (new KomojuPay())->setPayment($card)->setName('credit_card'),
            (new KomojuPay())->setPayment($card)->setName($alias),
        ];
        $this->entityManager->method('createQueryBuilder')->willReturn(new QueryRecorder([
            'getResult' => $reverse ? array_reverse($pays) : $pays,
        ]));
        $this->connection(0)->method('isTransactionActive')->willReturn(true);
        $this->entityManager->expects($this->never())->method('flush');

        try {
            $this->service->resumePaymentMethods([10, 11]);
            $this->fail('Conflicting slugs cannot be resumed.');
        } catch (\InvalidArgumentException $e) {
            $this->assertFalse($card->isVisible());
            $this->assertFalse($other->isVisible());
            $this->assertFalse($pays[0]->getVisibilityBeforeDisable());
        }
    }

    public function ambiguousMappings(): array
    {
        return [['legacy_card', false], ['legacy_card', true], ['konbini', false], ['konbini', true]];
    }

    // --- disablePlugin ---

    public function testDisableAndEnableRestoreShopVisibilityWithoutChangingDeliveryChoices()
    {
        $visible = (new Payment())->setId(1)->setMethodClass(KomojuPayment::class)->setVisible(true)->setMethod('Shop card name');
        $hidden = (new Payment())->setId(2)->setMethodClass(KomojuPayment::class)->setVisible(false);
        $orphan = (new Payment())->setId(3)->setVisible(true);
        $card = (new KomojuPay())->setName('credit_card')->setEnabled(false)->setPayment($visible);
        $konbini = (new KomojuPay())->setName('konbini')->setEnabled(true)->setPayment($hidden);
        $delivery = (new Delivery())->setId(1);
        $option = (new PaymentOption())->setPayment($visible)->setDelivery($delivery);
        $delivery->addPaymentOption($option);
        $this->repositories([
            KomojuPay::class => ['findBy' => [$card, $konbini]],
            Payment::class => ['findBy' => [$visible, $hidden, $orphan]],
            MailTemplate::class => ['findOneBy' => new MailTemplate()],
        ]);

        for ($cycle = 0; $cycle < 2; $cycle++) {
            for ($attempt = 0; $attempt < 2; $attempt++) {
                $this->service->disablePlugin();
                $this->assertFalse($visible->isVisible());
                $this->assertFalse($hidden->isVisible());
                $this->assertFalse($orphan->isVisible());
                $this->assertTrue($card->getVisibilityBeforeDisable());
                $this->assertFalse($konbini->getVisibilityBeforeDisable());
                $this->assertFalse($card->isEnabled());
                $this->assertTrue($konbini->isEnabled());
            }
            $this->service->enablePlugin();
            $this->assertTrue($visible->isVisible());
            $this->assertFalse($hidden->isVisible());
            $this->assertFalse($orphan->isVisible());
            $this->assertNull($card->getVisibilityBeforeDisable());
            $this->assertNull($konbini->getVisibilityBeforeDisable());
            $this->assertSame('Shop card name', $visible->getMethod());
            $this->assertSame([$option], $delivery->getPaymentOptions());
        }

        $visible->setVisible(false);
        $hidden->setVisible(true);
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $this->service->enablePlugin();
            $this->assertFalse($visible->isVisible());
            $this->assertTrue($hidden->isVisible());
        }
    }

    public function testLifecycleIgnoresForeignPaymentAndDiscardsStaleSnapshot(): void
    {
        $foreign = (new Payment())->setId(10)->setMethodClass('OtherProvider')->setVisible(true);
        $mapping = (new KomojuPay())->setPayment($foreign);
        $this->repositories([
            KomojuPay::class => ['findBy' => [$mapping]],
            Payment::class => ['findBy' => []],
            MailTemplate::class => ['findOneBy' => new MailTemplate()],
        ]);
        $this->service->disablePlugin();
        $this->assertTrue($foreign->isVisible());
        $this->assertNull($mapping->getVisibilityBeforeDisable());

        $mapping->setVisibilityBeforeDisable(true);
        $foreign->setVisible(false);
        $this->service->enablePlugin();
        $this->assertFalse($foreign->isVisible());
        $this->assertNull($mapping->getVisibilityBeforeDisable());
    }

    public function testDisablePluginNoPayments()
    {
        $this->repositories([
            KomojuPay::class => ['findBy' => []],
            Payment::class => ['findBy' => []],
        ]);

        $this->entityManager->expects($this->never())->method('persist');

        $this->service->disablePlugin();
    }

    public function testEnableWithoutSnapshotIgnoresStaleLegacyEnabled()
    {
        $methods = [];
        foreach ([false, true] as $enabled) {
            foreach ([false, true] as $visible) {
                $payment = (new Payment())->setVisible($visible);
                $methods[] = (new KomojuPay())->setEnabled($enabled)->setPayment($payment);
            }
        }
        $this->repositories([
            KomojuPay::class => ['findBy' => $methods],
            MailTemplate::class => ['findOneBy' => new MailTemplate()],
        ]);

        $this->service->enablePlugin();

        $this->assertSame([false, true, false, true], array_map(fn ($pay) => $pay->getPayment()->isVisible(), $methods));
    }

    public function testEnableWithoutPaymentsStillInitializesMailTemplate()
    {
        $this->repositories([
            KomojuPay::class => ['findBy' => []],
            MailTemplate::class => ['findOneBy' => null],
        ]);
        $this->recordWrites();

        $this->service->enablePlugin();

        $template = $this->persisted[0];
        $this->assertInstanceOf(MailTemplate::class, $template);
        $this->assertSame(ConfigService::MAIL_TEMPLATE_REFUND_REDIRECT, $template->getName());
        $this->assertSame('Komoju42/Resource/template/mail/refund_redirect.twig', $template->getFileName());
    }

    public function testMissingLinksDoNotPreventHidingOrphanedPayments()
    {
        $unlinked = new KomojuPay();
        $missing = (new KomojuPay())->setPaymentId(99)->setVisibilityBeforeDisable(true);
        $orphan = (new Payment())->setId(3)->setVisible(true);
        $this->repositories([
            KomojuPay::class => ['findBy' => [$unlinked, $missing]],
            Payment::class => ['findBy' => [$orphan]],
            MailTemplate::class => ['findOneBy' => new MailTemplate()],
        ]);

        $this->service->disablePlugin();
        $this->assertFalse($orphan->isVisible());
        $this->assertNull($unlinked->getVisibilityBeforeDisable());
        $this->assertTrue($missing->getVisibilityBeforeDisable());

        $this->service->enablePlugin();
        $this->assertFalse($orphan->isVisible());
        $this->assertNull($missing->getVisibilityBeforeDisable());
    }

    /** @dataProvider mappingChanges */
    public function testChangingMappingDiscardsPendingVisibility(bool $byId, bool $clear)
    {
        $original = (new Payment())->setId(1)->setVisible(true);
        $replacement = (new Payment())->setId(2)->setVisible(false);
        $method = (new KomojuPay())->setPayment($original);
        $this->repositories([
            KomojuPay::class => ['findBy' => [$method]],
            Payment::class => ['findBy' => [$original, $replacement]],
            MailTemplate::class => ['findOneBy' => new MailTemplate()],
        ]);
        $this->service->disablePlugin();

        if ($byId) {
            $method->setPaymentId($clear ? null : $replacement->getId());
        } else {
            $method->setPayment($clear ? null : $replacement);
        }
        $this->assertNull($method->getVisibilityBeforeDisable());
        $method->setPayment($replacement);
        $this->service->enablePlugin();

        $this->assertFalse($replacement->isVisible());
    }

    public function mappingChanges(): array
    {
        return [
            'unlink' => [false, true],
            'replace' => [false, false],
            'clear id' => [true, true],
            'replace id' => [true, false],
        ];
    }

    public function testKeepingSameMappingPreservesPendingVisibility()
    {
        $payment = (new Payment())->setId(1)->setMethodClass(KomojuPayment::class)->setVisible(true);
        $method = (new KomojuPay())->setPayment($payment);
        $this->repositories([
            KomojuPay::class => ['findBy' => [$method]],
            Payment::class => ['findBy' => [$payment]],
            MailTemplate::class => ['findOneBy' => new MailTemplate()],
        ]);
        $this->service->disablePlugin();
        $method->setPaymentId(1)->setPayment($payment);
        $this->service->enablePlugin();

        $this->assertTrue($payment->isVisible());
    }

    public function testRetireReferencedPaymentHidesInsteadOfDeleting()
    {
        $payment = new Payment();
        $payment->setId(267);
        $payment->setVisible(true);
        $options = $this->createMock(StubConfigRepository::class);
        $options->method('findBy')->willReturn([]);
        $connection = $this->createMock(\Doctrine\DBAL\Connection::class);
        $connection->expects($this->once())->method('fetchOne')
            ->with('SELECT COUNT(*) FROM dtb_order WHERE payment_id = ?', [267])
            ->willReturn(5);
        $this->entityManager->method('getConnection')->willReturn($connection);
        $this->entityManager->method('getRepository')->with(PaymentOption::class)->willReturn($options);
        $this->entityManager->expects($this->once())->method('persist')->with($payment);
        $this->entityManager->expects($this->never())->method('remove');

        (new TestableConfigService($this->entityManager, $this->eccubeConfig, $this->clientFactory))
            ->retire($payment);

        $this->assertFalse($payment->isVisible());
    }

    public function testRetireUnreferencedPaymentDeletesIt()
    {
        $payment = new Payment();
        $payment->setId(268);
        $options = $this->createMock(StubConfigRepository::class);
        $options->method('findBy')->willReturn([]);
        $connection = $this->createMock(\Doctrine\DBAL\Connection::class);
        $connection->method('fetchOne')->willReturn(0);
        $this->entityManager->method('getConnection')->willReturn($connection);
        $this->entityManager->method('getRepository')->with(PaymentOption::class)->willReturn($options);
        $this->entityManager->expects($this->never())->method('persist');
        $this->entityManager->expects($this->once())->method('remove')->with($payment);

        (new TestableConfigService($this->entityManager, $this->eccubeConfig, $this->clientFactory))
            ->retire($payment);
    }

    public function testSyncRenamesReordersAddsDisabledMethodsAndRetiresDroppedOnes()
    {
        $konbini = (new KomojuPay())->setName('konbini')->setDispName('旧名')->setSortNo(5);
        $droppedPayment = (new Payment())->setId(9)->setVisible(true)->setMethodClass(KomojuPayment::class);
        $dropped = (new KomojuPay())->setName('linepay')->setPayment($droppedPayment);
        $client = $this->createMock(KomojuClient::class);
        $client->method('getStatusCode')->willReturn(200);
        $client->method('getPaymentMethods')->willReturn([
            ['type_slug' => 'paypay', 'name_ja' => 'PayPay', 'name_en' => 'PayPay'],
            ['type_slug' => 'konbini', 'name_ja' => '', 'name_en' => 'Konbini'],
        ]);
        $this->clientFactory->method('create')->with('sk')->willReturn($client);
        $this->repositories([KomojuPay::class => ['findBy' => [$konbini, $dropped]], PaymentOption::class => ['findBy' => []]]);
        $this->entityManager->method('createQueryBuilder')->willReturn(new QueryRecorder(['getSingleScalarResult' => 7]));
        $this->connection(1);
        $this->recordWrites();

        $this->assertTrue($this->service(['createPaymentsForKomojuPays'])->syncPaymentMethods('sk'));

        [$added] = array_values(array_filter($this->persisted, fn ($e) => $e instanceof KomojuPay && $e->getName() === 'paypay'));
        $this->assertSame([8, 'PayPay', 1, false], [$added->getId(), $added->getDispName(), $added->getSortNo(), $added->isEnabled()]);
        $this->assertSame(['Konbini', 2], [$konbini->getDispName(), $konbini->getSortNo()]);
        $this->assertSame([$dropped], $this->removed);
        $this->assertNull($dropped->getPayment());
        $this->assertFalse($droppedPayment->isVisible(), 'a dropped method that has orders is hidden, not deleted');
    }

    public function testNewPaymentsAreHiddenAndExistingShopSettingsArePreserved()
    {
        $hidden = (new Payment())->setId(3)->setMethod('Shop name')->setVisible(false)
            ->setCharge(250)->setRuleMin(1000)->setRuleMax(50000)->setSortNo(7);
        $linked = (new KomojuPay())->setName('konbini')->setDispName('コンビニ')->setEnabled(true)->setPayment($hidden);
        $visible = (new Payment())->setId(4)->setVisible(true);
        $card = (new KomojuPay())->setName('credit_card')->setEnabled(false)->setPayment($visible);
        $new = (new KomojuPay())->setName('paypay')->setDispName('PayPay')->setEnabled(true);
        $delivery = (new Delivery())->setId(1)->setVisible(true);
        $option = (new PaymentOption())->setPayment($visible)->setDelivery($delivery);
        $delivery->addPaymentOption($option);
        $this->repositories([
            KomojuPay::class => ['findBy' => [$linked, $card, $new]],
            Payment::class => ['findOneBy' => $hidden],
            Delivery::class => ['findBy' => [$delivery]],
        ]);

        $this->service(['cleanupOrphanedPayments'])->createPaymentsForKomojuPays();

        $created = $new->getPayment();
        $this->assertSame([KomojuPayment::class, 'PayPay', false, 8], [$created->getMethodClass(), $created->getMethod(), $created->isVisible(), $created->getSortNo()]);
        $this->assertSame([$option], $delivery->getPaymentOptions());
        $this->assertSame(['Shop name', false, 250, 1000, 50000, 7], [$hidden->getMethod(), $hidden->isVisible(), $hidden->getCharge(), $hidden->getRuleMin(), $hidden->getRuleMax(), $hidden->getSortNo()]);
        $this->assertTrue($visible->isVisible());
    }

    public function testSyncPreservesShopChoicesAndAddsOnlyHiddenUnassignedMethods()
    {
        $cardPayment = (new Payment())->setId(10)->setMethodClass(KomojuPayment::class)->setMethod('Shop card')->setVisible(true)->setSortNo(8);
        $hiddenPayment = (new Payment())->setId(11)->setMethodClass(KomojuPayment::class)->setMethod('Shop konbini')->setVisible(false);
        $methods = [
            (new KomojuPay())->setId(1)->setName('credit_card')->setEnabled(false)->setPayment($cardPayment),
            (new KomojuPay())->setId(2)->setName('konbini')->setEnabled(true)->setPayment($hiddenPayment),
        ];
        $delivery = (new Delivery())->setId(1)->setVisible(true);
        $option = (new PaymentOption())->setPayment($cardPayment)->setDelivery($delivery);
        $delivery->addPaymentOption($option);
        $client = $this->createMock(KomojuClient::class);
        $client->method('getStatusCode')->willReturn(200);
        $client->method('getPaymentMethods')->willReturn(['data' => [
            ['type_slug' => 'credit_card', 'name_ja' => 'カード', 'name_en' => 'Card'],
            ['type_slug' => 'konbini', 'name_ja' => 'コンビニ', 'name_en' => 'Konbini'],
            ['type_slug' => 'paypay', 'name_ja' => 'PayPay', 'name_en' => 'PayPay'],
            ['type_slug' => 'merpay', 'name_ja' => 'メルペイ', 'name_en' => 'Merpay'],
        ]]);
        $this->clientFactory->method('create')->willReturn($client);
        $this->repositories([
            KomojuPay::class => ['findBy' => function () use (&$methods) { return $methods; }],
            Payment::class => ['findOneBy' => $cardPayment],
            Delivery::class => ['findBy' => [$delivery]],
        ]);
        $this->entityManager->method('createQueryBuilder')->willReturnCallback(function () use (&$methods) {
            return new QueryRecorder(['getSingleScalarResult' => count($methods)]);
        });
        $this->entityManager->method('persist')->willReturnCallback(function ($entity) use (&$methods) {
            if ($entity instanceof KomojuPay && !in_array($entity, $methods, true)) {
                $methods[] = $entity;
            }
        });

        for ($attempt = 0; $attempt < 2; $attempt++) {
            $this->assertTrue($this->service(['cleanupOrphanedPayments'])->syncPaymentMethods('sk'));
            $this->assertSame([1, 2, 3, 4], array_map(fn ($pay) => $pay->getId(), $methods));
            $this->assertSame([true, false, false, false], array_map(fn ($pay) => $pay->getPayment()->isVisible(), $methods));
            $this->assertSame('Shop card', $cardPayment->getMethod());
            $this->assertSame('Shop konbini', $hiddenPayment->getMethod());
            $this->assertSame([$option], $delivery->getPaymentOptions());
        }
    }

    public function testFailedSyncLeavesExistingPaymentSelectionUntouched()
    {
        $payment = (new Payment())->setId(1)->setVisible(true)->setMethod('Shop card');
        $method = (new KomojuPay())->setId(1)->setName('credit_card')->setPayment($payment);
        $this->repositories([KomojuPay::class => ['findBy' => [$method]]]);
        $client = $this->createMock(KomojuClient::class);
        $client->method('getStatusCode')->willReturn(500);
        $client->method('getPaymentMethods')->willReturn(null);
        $this->clientFactory->method('create')->willReturn($client);
        $this->recordWrites();

        $this->assertFalse($this->service->syncPaymentMethods('sk'));

        $this->assertSame([], $this->persisted);
        $this->assertSame([], $this->removed);
        $this->assertSame($payment, $method->getPayment());
        $this->assertTrue($payment->isVisible());
        $this->assertSame('Shop card', $payment->getMethod());
    }

    public function testOrphanDisplayNameMatchingAnActiveSlugDoesNotMoveOrders()
    {
        $active = (new Payment())->setId(10)->setMethodClass(KomojuPayment::class)->setVisible(true);
        $historical = (new Payment())->setId(20)->setMethodClass(KomojuPayment::class)->setMethod('konbini')->setVisible(true);
        $unused = (new Payment())->setId(30)->setMethodClass(KomojuPayment::class);
        $this->repositories([
            KomojuPay::class => ['findBy' => [(new KomojuPay())->setName('konbini')->setPayment($active)]],
            Payment::class => ['findBy' => [$active, $historical, $unused]],
            PaymentOption::class => ['findBy' => []],
        ]);
        $connection = $this->createMock(\Doctrine\DBAL\Connection::class);
        $connection->method('fetchOne')->willReturnCallback(fn ($sql, $params) => $params[0] === 20 ? 1 : 0);
        $connection->expects($this->never())->method('executeStatement');
        $this->entityManager->method('getConnection')->willReturn($connection);
        $this->recordWrites();

        $this->service()->cleanup();

        $this->assertTrue($active->isVisible());
        $this->assertFalse($historical->isVisible());
        $this->assertSame([$unused], $this->removed);
    }

    private $persisted = [];
    private $removed = [];

    private function service(array $skip = []): TestableConfigService
    {
        $service = new TestableConfigService($this->entityManager, $this->eccubeConfig, $this->clientFactory);
        $service->skip = $skip;
        return $service;
    }

    /** @param array<string, array<string, mixed>> $results repository class => [method => result or Closure] */
    private function repositories(array $results): void
    {
        $map = [];
        foreach ($results as $class => $methods) {
            $repository = $this->createMock(StubConfigRepository::class);
            foreach ($methods as $method => $result) {
                $repository->method($method)->willReturnCallback($result instanceof \Closure ? $result : fn () => $result);
            }
            $map[] = [$class, $repository];
        }
        $this->entityManager->method('getRepository')->willReturnMap($map);
    }

    private function availableMethods(): void
    {
        $client = $this->createMock(KomojuClient::class);
        $client->method('getPaymentMethods')->willReturn([
            ['type_slug' => 'credit_card'], ['type_slug' => 'konbini'],
        ]);
        $client->method('getStatusCode')->willReturn(200);
        $this->clientFactory->method('create')->with('sk_saved')->willReturn($client);
    }

    private function connection(int $ordersPerPayment): \Doctrine\DBAL\Connection
    {
        $connection = $this->createMock(\Doctrine\DBAL\Connection::class);
        $connection->method('fetchOne')->willReturn($ordersPerPayment);
        $this->entityManager->method('getConnection')->willReturn($connection);
        return $connection;
    }

    private function recordWrites(): void
    {
        $this->entityManager->method('persist')->willReturnCallback(function ($entity) { $this->persisted[] = $entity; });
        $this->entityManager->method('remove')->willReturnCallback(function ($entity) { $this->removed[] = $entity; });
    }
}

class TestableConfigService extends ConfigService
{
    /** Chained steps to skip so a test isolates one: 'createPaymentsForKomojuPays', 'cleanupOrphanedPayments'. */
    public $skip = [];

    public function retire(Payment $Payment)
    {
        $this->retirePayment($Payment);
    }

    public function cleanup()
    {
        parent::cleanupOrphanedPayments();
    }

    public function createPaymentsForKomojuPays()
    {
        if (!in_array(__FUNCTION__, $this->skip, true)) { parent::createPaymentsForKomojuPays(); }
    }

    protected function cleanupOrphanedPayments()
    {
        if (!in_array(__FUNCTION__, $this->skip, true)) { parent::cleanupOrphanedPayments(); }
    }
}

/**
 * @internal Stub for mocking repository methods
 */
class StubConfigRepository
{
    public function getConfigByOrder($order = null) { return []; }
    public function get() { return null; }
    public function find($id) { return null; }
    public function findOneBy(array $criteria) { return null; }
    public function findBy(array $criteria, ?array $orderBy = null) { return []; }
}
