<?php

namespace Tests\Komoju42\Controller;

use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Plugin\Komoju42\Controller\Admin\ConfigController;
use Plugin\Komoju42\Exception\PaymentAvailabilityException;
use Plugin\Komoju42\Service\ConfigService;
use Plugin\Komoju42\Service\RepairService;
use Symfony\Component\HttpFoundation\Request;

class ConfigControllerTest extends TestCase
{
    private $controller;
    private $repairService;
    private $configService;
    private $entityManager;
    private $flashes = [];

    protected function setUp(): void
    {
        $this->repairService = $this->createMock(RepairService::class);
        $this->configService = $this->createMock(ConfigService::class);
        $this->configService->expects($this->never())->method('syncPaymentMethods');
        $this->configService->expects($this->never())->method('saveConfig');
        $this->entityManager = $this->createMock(EntityManagerInterface::class);
        $this->controller = $this->makeController($this->configService);
    }

    private function makeController(ConfigService $service): ConfigController
    {
        $controller = $this->getMockBuilder(ConfigController::class)
            ->setConstructorArgs([
                $this->entityManager,
                $service,
                $this->repairService,
            ])
            ->onlyMethods(['isCsrfTokenValid', 'addSuccess', 'addWarning'])
            ->addMethods(['createForm', 'render'])
            ->getMock();
        foreach (['addSuccess' => 'success', 'addWarning' => 'warning'] as $method => $type) {
            $controller->method($method)->willReturnCallback(function ($message, $namespace) use ($type) {
                $this->flashes[] = [$type, $message, $namespace];
            });
        }
        return $controller;
    }

    public function testInterruptedUpgradeRedirectsSettingsAndBlocksStalePosts(): void
    {
        $this->configService->method('isPaymentUpgradePending')->willReturn(true);
        $this->configService->expects($this->never())->method('getConfigData');
        $this->configService->expects($this->never())->method('resumePaymentMethods');
        $this->repairService->expects($this->never())->method('repair');
        $this->controller->method('isCsrfTokenValid')->willReturn(true);
        $request = new Request([], ['X-CSRF-Token' => 'valid-token'], '{"payment_ids":[11]}');
        $this->assertSame('/route/admin_store_plugin', $this->controller->index($request)->getTargetUrl());
        foreach (['syncPaymentMethods', 'resumePaymentMethods', 'repair'] as $action) {
            $response = $this->controller->$action($request);
            $this->assertSame(503, $response->getStatusCode());
            $this->assertSame('komoju_payment.admin.config.upgrade_pending', $response->getData()['message']);
        }
    }

    /** @dataProvider syncOutcomes */
    public function testSaveRedirectsWithoutRenderingOrRepeatingSync(bool $synced, array $flashes): void
    {
        $service = $this->createMock(ConfigService::class);
        $service->expects($this->once())->method('saveConfig')->with(['secret_key' => 'new'])->willReturn($synced);
        $service->expects($this->never())->method('getAvailablePaymentSetup');
        $controller = $this->makeController($service);
        $controller->method('createForm')->willReturn(new class {
            public function handleRequest($request) {}
            public function isSubmitted() { return true; }
            public function isValid() { return true; }
            public function getData() { return ['secret_key' => 'new']; }
        });

        $response = $controller->index(new Request());

        $this->assertSame('/route/Komoju42_admin_config', $response->getTargetUrl());
        $this->assertSame($flashes, $this->flashes);
    }

    public function syncOutcomes(): array
    {
        return [
            [true, []],
            [false, [['warning', 'komoju_payment.admin.config.sync_failed', 'admin']]],
        ];
    }

    public function testReadyCheckoutSkipsRecoveryLookupEvenWithHiddenMethods(): void
    {
        $this->prepareSettingsPage();
        $setup = ['methods' => [
            ['id' => 11, 'name' => 'PayPay', 'visible' => true, 'has_delivery' => true],
            ['id' => 12, 'name' => 'Shop card', 'visible' => false, 'has_delivery' => true],
        ], 'ready' => true];
        $this->configService->method('getPaymentSetup')->willReturn($setup);
        $this->configService->expects($this->never())->method('getAvailablePaymentSetup');

        $response = $this->controller->index(new Request());

        $this->assertTrue($response->getData()['payment_setup']['ready']);
        $this->assertNull($response->getData()['resume_error']);
    }

    /** @dataProvider availabilityErrors */
    public function testSettingsFailureNeverFallsBackToUnverifiedChoices(string $message): void
    {
        $this->prepareSettingsPage();
        $this->configService->method('getAvailablePaymentSetup')
            ->willThrowException(new PaymentAvailabilityException($message));
        $this->configService->method('getPaymentSetup')->willReturn([
            'methods' => [['id' => 11, 'name' => 'Unverified card', 'visible' => true, 'has_delivery' => false]],
            'ready' => false,
        ]);

        $response = $this->controller->index(new Request());

        $this->assertSame(['methods' => [], 'ready' => false], $response->getData()['payment_setup']);
        $this->assertSame($message, $response->getData()['resume_error']);
    }

    public function testSettingsPageUsesVerifiedChoices(): void
    {
        $this->prepareSettingsPage();
        $setup = ['methods' => [['id' => 11, 'name' => 'Shop card', 'visible' => false, 'has_delivery' => true]], 'ready' => false];
        $this->configService->method('getPaymentSetup')->willReturn(['methods' => [], 'ready' => false]);
        $this->configService->method('getAvailablePaymentSetup')->willReturn($setup);

        $response = $this->controller->index(new Request());

        $this->assertSame($setup, $response->getData()['payment_setup']);
        $this->assertNull($response->getData()['resume_error']);
    }

    private function prepareSettingsPage(): void
    {
        $form = new class {
            public function handleRequest($request) {}
            public function isSubmitted() { return false; }
            public function createView() { return []; }
        };
        $repository = new class {
            public function findBy(array $criteria, array $orderBy = []) { return []; }
        };
        $this->entityManager->method('getRepository')->willReturn($repository);
        $this->controller->method('createForm')->willReturn($form);
        $this->controller->method('render')->willReturnCallback(function ($template, array $parameters) {
            return new \Symfony\Component\HttpFoundation\JsonResponse($parameters);
        });
    }

    /** @dataProvider availabilityErrors */
    public function testResumeReportsUnavailableVerificationWithoutSuccess(string $message): void
    {
        $this->controller->method('isCsrfTokenValid')->willReturn(true);
        $this->configService->method('resumePaymentMethods')
            ->willThrowException(new PaymentAvailabilityException($message));

        $response = $this->controller->resumePaymentMethods(new Request(
            [], ['X-CSRF-Token' => 'valid-token'], '{"payment_ids":[11]}'
        ));

        $this->assertSame(503, $response->getStatusCode());
        $this->assertSame(['success' => false, 'message' => $message], $response->getData());
        $this->assertSame([], $this->flashes, 'Failed resumption must not report success after reload.');
    }

    public function availabilityErrors(): array
    {
        return [
            'missing saved credentials' => ['komoju_payment.admin.config.resume.credentials_required'],
            'failed API lookup' => ['komoju_payment.admin.config.resume.check_failed'],
        ];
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

    /** @dataProvider resumeResults */
    public function testResumeReportsResultAsAdminAlertsForTheReloadedPage(array $setup, array $expectedFlashes)
    {
        $this->controller->expects($this->once())->method('isCsrfTokenValid')
            ->with('Komoju_config', 'valid-token')->willReturn(true);
        $this->configService->expects($this->once())->method('resumePaymentMethods')
            ->with([11, 12])->willReturn($setup);
        $this->configService->expects($this->never())->method('getPaymentSetup');
        $this->repairService->expects($this->never())->method('repair');

        $response = $this->controller->resumePaymentMethods(new Request(
            [], ['X-CSRF-Token' => 'valid-token'], '{"payment_ids":[11,12,11]}'
        ));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['success' => true, 'message' => 'komoju_payment.admin.config.resume.success'], $response->getData());
        $this->assertSame($expectedFlashes, $this->flashes);
    }

    public function resumeResults(): array
    {
        $methods = [
            ['id' => 11, 'name' => 'Credit card', 'visible' => true, 'has_delivery' => true],
            ['id' => 12, 'name' => 'PayPay', 'visible' => true, 'has_delivery' => true],
            ['id' => 13, 'name' => 'Unselected method', 'visible' => false, 'has_delivery' => false],
        ];
        $complete = ['methods' => $methods, 'ready' => true];
        $methods[1]['has_delivery'] = false;
        $partial = ['methods' => $methods, 'ready' => true];
        $methods[0]['has_delivery'] = false;

        $success = ['success', 'komoju_payment.admin.config.resume.success', 'admin'];
        $missing = 'komoju_payment.admin.config.resume.missing_delivery ';

        return [
            'all selected methods available' => [$complete, [$success]],
            'one selected method lacks active delivery' => [$partial, [$success, ['warning', $missing . 'PayPay', 'admin']]],
            'no selected methods available at checkout' => [
                ['methods' => $methods, 'ready' => false], [$success, ['warning', $missing . 'Credit card, PayPay', 'admin']],
            ],
        ];
    }

    /** @dataProvider invalidTokens */
    public function testResumeRejectsInvalidCsrfBeforeReadingSelection(?string $token)
    {
        $this->controller->expects($this->once())->method('isCsrfTokenValid')
            ->with('Komoju_config', $token)->willReturn(false);
        $this->configService->expects($this->never())->method('resumePaymentMethods');
        $this->repairService->expects($this->never())->method('repair');

        $headers = $token === null ? [] : ['X-CSRF-Token' => $token];
        $response = $this->controller->resumePaymentMethods(new Request([], $headers, 'not JSON'));

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame([
            'success' => false,
            'message' => 'Invalid CSRF token.',
        ], $response->getData());
    }

    /** @dataProvider invalidResumeBodies */
    public function testResumeRejectsMalformedSelectionsWithoutCallingService(string $body)
    {
        $this->controller->method('isCsrfTokenValid')->willReturn(true);
        $this->configService->expects($this->never())->method('resumePaymentMethods');
        $this->repairService->expects($this->never())->method('repair');

        $response = $this->controller->resumePaymentMethods(new Request(
            [], ['X-CSRF-Token' => 'valid-token'], $body
        ));

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame([
            'success' => false,
            'message' => 'komoju_payment.admin.config.resume.invalid_selection',
        ], $response->getData());
        $this->assertSame([], $this->flashes);
    }

    public function invalidResumeBodies(): array
    {
        return [
            'empty body' => [''],
            'malformed JSON' => ['{"payment_ids":[11]'],
            'null body' => ['null'],
            'scalar body' => ['true'],
            'array body' => ['[{"payment_ids":[11]}]'],
            'missing selection' => ['{}'],
            'null selection' => ['{"payment_ids":null}'],
            'scalar selection' => ['{"payment_ids":11}'],
            'object selection' => ['{"payment_ids":{"0":11}}'],
            'empty selection' => ['{"payment_ids":[]}'],
            'zero ID' => ['{"payment_ids":[11,0]}'],
            'negative ID' => ['{"payment_ids":[11,-1]}'],
            'numeric string ID' => ['{"payment_ids":[11,"12"]}'],
            'fractional ID' => ['{"payment_ids":[11,12.5]}'],
            'floating point ID' => ['{"payment_ids":[11,12.0]}'],
            'boolean ID' => ['{"payment_ids":[11,true]}'],
            'null ID' => ['{"payment_ids":[11,null]}'],
            'nested array ID' => ['{"payment_ids":[11,[12]]}'],
            'object ID' => ['{"payment_ids":[11,{}]}'],
            'integer overflow' => ['{"payment_ids":[11,9223372036854775808]}'],
        ];
    }

    public function testResumeRejectsUnknownOrNonKomojuSelection()
    {
        $this->controller->method('isCsrfTokenValid')->willReturn(true);
        $this->configService->expects($this->once())->method('resumePaymentMethods')
            ->with([11, 99])->willThrowException(new \InvalidArgumentException('Unknown payment ID 99'));
        $this->repairService->expects($this->never())->method('repair');

        $response = $this->controller->resumePaymentMethods(new Request(
            [], ['X-CSRF-Token' => 'valid-token'], '{"payment_ids":[11,99]}'
        ));

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame([
            'success' => false,
            'message' => 'komoju_payment.admin.config.resume.invalid_selection',
        ], $response->getData());
        $this->assertSame([], $this->flashes);
    }

    /** @dataProvider resumeFailures */
    public function testResumeFailureDoesNotExposeInternalDetails(\Throwable $failure)
    {
        $this->controller->method('isCsrfTokenValid')->willReturn(true);
        $this->configService->expects($this->once())->method('resumePaymentMethods')
            ->with([11])->willThrowException($failure);
        $this->repairService->expects($this->never())->method('repair');

        $response = $this->controller->resumePaymentMethods(new Request(
            [], ['X-CSRF-Token' => 'valid-token'], '{"payment_ids":[11]}'
        ));

        $this->assertSame(500, $response->getStatusCode());
        $this->assertSame([
            'success' => false,
            'message' => 'komoju_payment.admin.config.resume.failed',
        ], $response->getData());
        $this->assertSame([], $this->flashes);
    }

    public function resumeFailures(): array
    {
        return [
            'database exception' => [new \RuntimeException('SQLSTATE: database write failed')],
            'unexpected error' => [new \Error('Internal implementation details')],
        ];
    }
}
