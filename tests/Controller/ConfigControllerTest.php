<?php

namespace Tests\Komoju42\Controller;

use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Plugin\Komoju42\Controller\Admin\ConfigController;
use Plugin\Komoju42\Service\ConfigService;
use Plugin\Komoju42\Service\RepairService;
use Symfony\Component\HttpFoundation\Request;

class ConfigControllerTest extends TestCase
{
    private $controller;
    private $repairService;

    protected function setUp(): void
    {
        $this->repairService = $this->createMock(RepairService::class);
        $this->controller = $this->getMockBuilder(ConfigController::class)
            ->setConstructorArgs([
                $this->createMock(EntityManagerInterface::class),
                $this->createMock(ConfigService::class),
                $this->repairService,
            ])
            ->onlyMethods(['isCsrfTokenValid'])
            ->getMock();
    }

    /** @dataProvider repairResults */
    public function testRepairDistinguishesPartialRestorationFromCompletion(array $pendingMethods, bool $complete, string $messageKey)
    {
        $summary = [
            'orders_restored' => 2,
            'orders_relinked' => 1,
            'orphans_deleted' => 1,
            'config_restored' => true,
            'pending_methods' => $pendingMethods,
        ];
        $this->controller->expects($this->once())->method('isCsrfTokenValid')
            ->with('Komoju_config', 'valid-token')->willReturn(true);
        $this->repairService->expects($this->once())->method('repair')->willReturn($summary);

        $response = $this->controller->repair(new Request([], ['X-CSRF-Token' => 'valid-token']));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame([
            'success' => true,
            'complete' => $complete,
            'summary' => $summary,
            'message' => $messageKey,
        ], $response->getData());
    }

    public function repairResults(): array
    {
        return [
            'awaiting payment sync' => [['linepay', 'paypay'], false, 'komoju_payment.admin.config.repair.incomplete'],
            'all orders repaired' => [[], true, 'komoju_payment.admin.config.repair.success'],
        ];
    }

    /** @dataProvider invalidTokens */
    public function testRepairRejectsInvalidCsrfBeforeRestoringData(?string $token)
    {
        $this->controller->expects($this->once())->method('isCsrfTokenValid')
            ->with('Komoju_config', $token)->willReturn(false);
        $this->repairService->expects($this->never())->method('repair');

        $headers = $token === null ? [] : ['X-CSRF-Token' => $token];
        $response = $this->controller->repair(new Request([], $headers));

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame([
            'success' => false,
            'complete' => false,
            'message' => 'Invalid CSRF token.',
        ], $response->getData());
    }

    public function invalidTokens(): array
    {
        return ['missing token' => [null], 'invalid token' => ['invalid-token']];
    }

    public function testRepairFailureIsNotReportedAsComplete()
    {
        $this->controller->method('isCsrfTokenValid')->willReturn(true);
        $this->repairService->expects($this->once())->method('repair')
            ->willThrowException(new \RuntimeException('Repair failed'));

        $response = $this->controller->repair(new Request([], ['X-CSRF-Token' => 'valid-token']));

        $this->assertSame(500, $response->getStatusCode());
        $this->assertSame([
            'success' => false,
            'complete' => false,
            'message' => 'Repair failed',
        ], $response->getData());
    }
}
