<?php

namespace Tests\Komoju42\Service;

use Doctrine\ORM\EntityManagerInterface;
use Eccube\Service\PurchaseFlow\Processor\PointProcessor;
use Eccube\Service\PurchaseFlow\Processor\StockReduceProcessor;
use Eccube\Service\PurchaseFlow\PurchaseFlow;
use PHPUnit\Framework\TestCase;
use Plugin\Komoju42\Service\ConfigService;
use Plugin\Komoju42\Service\KomojuClientFactory;
use Plugin\Komoju42\Service\LogService;
use Plugin\Komoju42\Service\PendingReservationService;

/**
 * paymentDeadOrAbsent() is the one place that decides whether a payment could
 * still succeed; isReleasable(), the admin release action, and the customer
 * return/checkout path all depend on it to never interrupt a live payment
 * (card 3DS challenge, a wallet app awaiting approval, a konbini payment still
 * within its deadline).
 */
class PendingReservationServiceTest extends TestCase
{
    private function service(): PendingReservationService
    {
        return new PendingReservationService(
            $this->createMock(EntityManagerInterface::class),
            fn () => $this->createMock(PurchaseFlow::class),
            $this->createMock(PointProcessor::class),
            $this->createMock(StockReduceProcessor::class),
            $this->createMock(LogService::class),
            $this->createMock(ConfigService::class),
            $this->createMock(KomojuClientFactory::class)
        );
    }

    /** @dataProvider paymentProvider */
    public function testPaymentDeadOrAbsent(array $session, bool $expected)
    {
        $this->assertSame($expected, $this->service()->paymentDeadOrAbsent($session));
    }

    public function paymentProvider(): array
    {
        return [
            'payment key missing entirely' => [[], false],
            'no payment ever created' => [['payment' => null], true],
            'pending: a 3DS challenge or wallet app may still succeed' => [['payment' => ['status' => 'pending']], false],
            'captured: money already taken' => [['payment' => ['status' => 'captured']], false],
            'authorized: money already taken' => [['payment' => ['status' => 'authorized']], false],
            'failed' => [['payment' => ['status' => 'failed']], true],
            'cancelled' => [['payment' => ['status' => 'cancelled']], true],
            'expired' => [['payment' => ['status' => 'expired']], true],
            'unknown status: treated as still able to complete' => [['payment' => ['status' => 'something_new']], false],
        ];
    }

    /** @dataProvider releasableProvider */
    public function testIsReleasable(array $session, bool $expected)
    {
        $this->assertSame($expected, $this->service()->isReleasable($session));
    }

    public function releasableProvider(): array
    {
        return [
            'unsubmitted checkout, session cancelled' => [['status' => 'cancelled', 'payment' => null], true],
            'session completed, payment dead' => [['status' => 'completed', 'payment' => ['status' => 'expired']], true],
            'session still open, nothing submitted yet: not releasable' => [['status' => 'pending', 'expired' => false, 'payment' => null], false],
            'session expired with no payment' => [['status' => 'pending', 'expired' => true, 'payment' => null], true],
            'session cancelled, payment still pending (asynchronous cancel in flight)' => [['status' => 'cancelled', 'payment' => ['status' => 'pending']], false],
            'session expired but payment pending: never releasable while a payment could still succeed' => [['status' => 'pending', 'expired' => true, 'payment' => ['status' => 'pending']], false],
            'money already taken' => [['status' => 'completed', 'payment' => ['status' => 'captured']], false],
            'payment key missing from the response' => [['status' => 'cancelled'], false],
        ];
    }
}
