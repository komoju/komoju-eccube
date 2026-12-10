<?php

namespace Tests\Komoju42;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\AbstractSchemaManager;
use Doctrine\ORM\EntityManagerInterface;
use Eccube\Common\EccubeConfig;
use Eccube\Entity\Delivery;
use Eccube\Entity\MailTemplate;
use Eccube\Entity\Payment;
use Eccube\Entity\PaymentOption;
use Plugin\Komoju42\Entity\KomojuConfig;
use Plugin\Komoju42\Entity\KomojuPay;
use Plugin\Komoju42\PluginManager;
use Plugin\Komoju42\Service\Method\KomojuPayment;
use Psr\Container\ContainerInterface;
use PHPUnit\Framework\TestCase;
use Tests\Komoju42\Support\QueryRecorder;

class PluginManagerTest extends TestCase
{
    private $manager;
    private $container;
    private $methods = [];
    private $payments = [];
    private $options = [];
    private $deliveries = [];

    protected function setUp(): void
    {
        $this->manager = new PluginManager();
        $em = $this->createMock(EntityManagerInterface::class);
        $connection = $this->createMock(Connection::class);
        $schema = $this->createMock(AbstractSchemaManager::class);
        $schema->method('tablesExist')->willReturn(true);
        $connection->method('createSchemaManager')->willReturn($schema);
        $em->method('getConnection')->willReturn($connection);
        $em->method('find')->willReturn(new KomojuConfig());
        $em->method('createQueryBuilder')->willReturnCallback(function () {
            return new QueryRecorder([
                'getSingleScalarResult' => count($this->methods),
                'getSingleColumnResult' => array_map(fn ($pay) => $pay->getPaymentId(), $this->methods),
                'getArrayResult' => [],
            ]);
        });
        $em->method('persist')->willReturnCallback(function ($entity) {
            if ($entity instanceof KomojuPay && !in_array($entity, $this->methods, true)) {
                $this->methods[] = $entity;
            } elseif ($entity instanceof Payment && !in_array($entity, $this->payments, true)) {
                $entity->setId(count($this->payments) + 1);
                $this->payments[] = $entity;
            } elseif ($entity instanceof PaymentOption && !in_array($entity, $this->options, true)) {
                $this->options[] = $entity;
            }
        });
        $em->method('getRepository')->willReturnCallback(function ($class) {
            $repo = $this->createMock(LifecycleRepository::class);
            $repo->method('findBy')->willReturnCallback(function () use ($class) {
                switch ($class) {
                    case KomojuPay::class: return $this->methods;
                    case Payment::class: return $this->payments;
                    case PaymentOption::class: return $this->options;
                    case Delivery::class: return $this->deliveries;
                }
                return [];
            });
            $repo->method('findOneBy')->willReturnCallback(function ($criteria) use ($class) {
                if ($class === MailTemplate::class) {
                    return new MailTemplate();
                }
                if ($class === KomojuPay::class) {
                    foreach ($this->methods as $pay) {
                        if ($pay->getName() === $criteria['name']) {
                            return $pay;
                        }
                    }
                }
                return null;
            });
            return $repo;
        });
        $doctrine = new class($em) {
            private $em;
            public function __construct($em) { $this->em = $em; }
            public function getManager() { return $this->em; }
        };
        $this->container = $this->createMock(ContainerInterface::class);
        $this->container->method('get')->willReturnMap([
            ['doctrine', $doctrine],
            ['doctrine.orm.entity_manager', $em],
            [EccubeConfig::class, $this->createMock(EccubeConfig::class)],
        ]);
    }

    public function testRepeatedUpdatesKeepOnlyCreditCardAndPayPayWithShopSettings(): void
    {
        // A shop may enable a synchronized payment in EC-CUBE while the legacy
        // plugin flag is still false. That flag must not override the shop.
        $card = $this->addMethod('credit_card', true, false);
        $paypay = $this->addMethod('paypay', true, false);
        $before = $this->snapshot();

        for ($attempt = 0; $attempt < 2; $attempt++) {
            $this->manager->update(['code' => 'Komoju42'], $this->container);
            $this->assertSame($before, $this->snapshot());
            $this->assertSame([$card, $paypay], $this->payments);
            $this->assertSame(['credit_card', 'paypay'], array_map(fn ($pay) => $pay->getName(), $this->methods));
        }
    }

    public function testUpdatePreservesHiddenPaymentsDespiteLegacyEnabledFlag(): void
    {
        $this->addMethod('credit_card', true, true);
        $this->addMethod('paypay', true, true);
        $this->addMethod('konbini', false, true);
        $before = $this->snapshot();

        $this->manager->update(['code' => 'Komoju42'], $this->container);

        $this->assertSame($before, $this->snapshot());
        $this->assertFalse($this->payments[2]->getVisible());
    }

    public function testDisableUpdateEnableRestoresExactlyThePreviousSelection(): void
    {
        $this->addMethod('credit_card', true, false);
        $this->addMethod('paypay', true, true);
        $this->addMethod('konbini', false, true);
        $before = $this->snapshot();

        for ($attempt = 0; $attempt < 2; $attempt++) {
            $this->manager->disable([], $this->container);
            $this->manager->update(['code' => 'Komoju42'], $this->container);
            $this->assertSame([false, false, false], array_map(fn ($pay) => $pay->getVisible(), $this->payments));
            $this->manager->enable([], $this->container);
            $this->assertSame($before, $this->snapshot());
            $this->assertSame(['credit_card', 'paypay', 'konbini'], array_map(fn ($pay) => $pay->getName(), $this->methods));
        }
    }

    public function testFreshEnableAndUpdateDoNotOfferUnverifiedPaymentMethods(): void
    {
        $this->manager->enable([], $this->container);
        $this->manager->update(['code' => 'Komoju42'], $this->container);

        $this->assertSame([], $this->methods);
        $this->assertSame([], $this->payments);
        $this->assertSame([], $this->options);
    }

    public function testEnableAndUpdateDoNotRecreateAMissingPayment(): void
    {
        $method = (new KomojuPay())->setId(1)->setName('konbini')->setEnabled(true);
        $this->methods[] = $method;

        $this->manager->enable([], $this->container);
        $this->manager->update(['code' => 'Komoju42'], $this->container);

        $this->assertSame([$method], $this->methods);
        $this->assertNull($method->getPayment());
        $this->assertSame([], $this->payments);
        $this->assertSame([], $this->options);
    }

    private function addMethod(string $slug, bool $visible, bool $enabled): Payment
    {
        $id = count($this->payments) + 1;
        $payment = (new Payment())->setId($id)->setMethod('Shop ' . $slug)
            ->setMethodClass(KomojuPayment::class)->setVisible($visible)
            ->setSortNo(10 - $id)->setCharge(100)->setRuleMin(1000)->setRuleMax(50000);
        $this->payments[] = $payment;
        $this->methods[] = (new KomojuPay())->setId($id)->setName($slug)
            ->setDispName($slug)->setEnabled($enabled)->setPayment($payment);
        $delivery = (new Delivery())->setId($id)->setVisible(true);
        $option = (new PaymentOption())->setPayment($payment)->setPaymentId($id)
            ->setDelivery($delivery)->setDeliveryId($id);
        $delivery->addPaymentOption($option);
        $this->deliveries[] = $delivery;
        $this->options[] = $option;
        return $payment;
    }

    private function snapshot(): array
    {
        return [
            array_map(fn ($pay) => [
                $pay->getId(), $pay->getMethod(), $pay->getVisible(),
                $pay->getSortNo(), $pay->getCharge(), $pay->getRuleMin(), $pay->getRuleMax(),
            ], $this->payments),
            array_map(fn ($option) => [$option->getPaymentId(), $option->getDeliveryId()], $this->options),
        ];
    }
}

class LifecycleRepository
{
    public function findBy(array $criteria, ?array $orderBy = null) { return []; }
    public function findOneBy(array $criteria, ?array $orderBy = null) { return null; }
}
