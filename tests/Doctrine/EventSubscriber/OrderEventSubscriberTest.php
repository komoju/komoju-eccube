<?php

namespace Tests\Komoju42\Doctrine\EventSubscriber;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PostUpdateEventArgs;
use Eccube\Entity\Master\OrderStatus;
use Eccube\Entity\Order;
use Eccube\Entity\Payment;
use PHPUnit\Framework\TestCase;
use Plugin\Komoju42\Doctrine\EventSubscriber\OrderEventSubscriber;
use Plugin\Komoju42\Service\KomojuService;
use Plugin\Komoju42\Service\Method\KomojuPayment;

class OrderEventSubscriberTest extends TestCase
{
    /** @dataProvider updates */
    public function testCancelsTheKomojuPaymentOnlyWhenAKomojuOrderIsCancelled($object, bool $cancels)
    {
        $service = $this->createMock(KomojuService::class);
        $service->expects($cancels ? $this->once() : $this->never())->method('cancelKomojuOrderByOrder')->with($object);

        (new OrderEventSubscriber($this->createMock(EntityManagerInterface::class), $service))
            ->postUpdate(new PostUpdateEventArgs($object, null));
    }

    public function updates(): array
    {
        return [
            'cancelled KOMOJU order' => [self::order(KomojuPayment::class, OrderStatus::CANCEL), true],
            'KOMOJU order not cancelled' => [self::order(KomojuPayment::class, OrderStatus::PAID), false],
            'cancelled order paid another way' => [self::order('Eccube\Service\Payment\Method\Cash', OrderStatus::CANCEL), false],
            'cancelled order without payment' => [self::order(null, OrderStatus::CANCEL), false],
            'other entity' => [new \stdClass(), false],
        ];
    }

    private static function order(?string $methodClass, int $status): Order
    {
        return (new Order())
            ->setPayment($methodClass ? (new Payment())->setMethodClass($methodClass) : null)
            ->setOrderStatus((new OrderStatus())->setId($status));
    }
}
