<?php

namespace Tests\Komoju42\Repository;

use Eccube\Entity\Order;
use Eccube\Event\EventArgs;
use PHPUnit\Framework\TestCase;
use Plugin\Komoju42\Entity\KomojuConfig;
use Plugin\Komoju42\KomojuEvent;
use Plugin\Komoju42\Repository\KomojuConfigRepository;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

class KomojuConfigRepositoryTest extends TestCase
{
    public function testMissingConfigurationFailsInsteadOfPayingWithoutKeys()
    {
        $this->expectException(\RuntimeException::class);
        $this->repository([], $this->createMock(EventDispatcherInterface::class))->getConfigByOrder();
    }

    public function testReturnsTheFirstConfigAndOffersItToListeners()
    {
        $order = new Order();
        $config = (new KomojuConfig())->setPublishableKey('pk')->setSecretKey('sk')->setMerchantUuid('m')
            ->setWebhookSecret('wh')->setCaptureOn(1)->setLogRetentionDays(90)->setLoggingEnabled(false)
            ->setOrderNumberFormat('ECC-{order_id}');
        $expected = [
            'publishable_key' => 'pk', 'secret_key' => 'sk', 'merchant_uuid' => 'm', 'webhook_secret' => 'wh',
            'capture_on' => true, 'log_retention_days' => 90, 'logging_enabled' => false,
            'order_number_format' => 'ECC-{order_id}',
        ];
        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher->expects($this->once())->method('dispatch')->with(
            $this->callback(fn (EventArgs $e) => $e->getArgument('Order') === $order && $e->getArgument('KomojuConfig') === $expected),
            KomojuEvent::EVENT_KOMOJU_CONFIG_LOAD
        );

        $this->assertSame($expected, $this->repository([$config, new KomojuConfig()], $dispatcher)->getConfigByOrder($order));
    }

    private function repository(array $rows, EventDispatcherInterface $dispatcher): KomojuConfigRepository
    {
        $repository = $this->getMockBuilder(KomojuConfigRepository::class)
            ->disableOriginalConstructor()->onlyMethods(['findBy'])->getMock();
        $repository->method('findBy')->willReturn($rows);
        $property = new \ReflectionProperty(KomojuConfigRepository::class, 'eventDispatcher');
        if (PHP_VERSION_ID < 80100) {
            $property->setAccessible(true);
        }
        $property->setValue($repository, $dispatcher);
        return $repository;
    }
}
