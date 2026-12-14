<?php

namespace Tests\Komoju42\EventListener;

use Eccube\Entity\Plugin;
use Eccube\Event\TemplateEvent;
use Eccube\Repository\PluginRepository;
use PHPUnit\Framework\TestCase;
use Plugin\Komoju42\EventListener\PaymentReadinessListener;
use Plugin\Komoju42\Service\ConfigService;

class PaymentReadinessListenerTest extends TestCase
{
    /** @dataProvider paymentSetups */
    public function testReadinessNoticeIsOnlyAddedWhenCheckoutIsNotReady(array $setup)
    {
        $configService = $this->createMock(ConfigService::class);
        $configService->expects($this->once())->method('getPaymentSetup')->willReturn($setup);
        $configService->expects($this->never())->method('resumePaymentMethods');
        $configService->expects($this->never())->method('syncPaymentMethods');
        $configService->expects($this->never())->method('saveConfig');
        $event = $this->createMock(TemplateEvent::class);
        $event->expects($setup['ready'] ? $this->never() : $this->once())
            ->method('addSnippet')->with('@Komoju42/admin/payment_readiness.twig');

        (new PaymentReadinessListener($configService, $this->plugins((new Plugin())->setEnabled(true))))->onAdminTemplate($event);
    }

    public function testIncompleteUpgradeWarnsWithoutQueryingMissingPaymentTables(): void
    {
        $service = $this->createMock(ConfigService::class);
        $service->method('isPaymentUpgradePending')->willReturn(true);
        $service->expects($this->never())->method('getPaymentSetup');
        $event = $this->createMock(TemplateEvent::class);
        $event->expects($this->once())->method('setParameter')->with('komoju_upgrade_pending', true);
        $event->expects($this->once())->method('addSnippet')->with('@Komoju42/admin/payment_readiness.twig');

        (new PaymentReadinessListener($service, $this->plugins((new Plugin())->setEnabled(true))))->onAdminTemplate($event);
    }

    /** @dataProvider inactivePlugins */
    public function testNoticeIsNotShownWhenPluginIsDisabledOrUninstalled(?Plugin $plugin)
    {
        // The page rendered right after disabling still runs this listener.
        $configService = $this->createMock(ConfigService::class);
        $configService->expects($this->never())->method('getPaymentSetup');
        $event = $this->createMock(TemplateEvent::class);
        $event->expects($this->never())->method('addSnippet');

        (new PaymentReadinessListener($configService, $this->plugins($plugin)))->onAdminTemplate($event);
    }

    public function inactivePlugins(): array
    {
        return ['disabled' => [(new Plugin())->setEnabled(false)], 'not installed' => [null]];
    }

    private function plugins(?Plugin $plugin): PluginRepository
    {
        $repository = $this->createMock(PluginRepository::class);
        $repository->expects($this->once())->method('findByCode')->with('Komoju42')->willReturn($plugin);
        return $repository;
    }

    public function paymentSetups(): array
    {
        return [
            'no linked methods' => [['methods' => [], 'ready' => false]],
            'hidden assigned method' => [[
                'methods' => [['id' => 11, 'name' => 'Credit card', 'visible' => false, 'has_delivery' => true]],
                'ready' => false,
            ]],
            'visible method without active delivery' => [[
                'methods' => [['id' => 11, 'name' => 'Credit card', 'visible' => true, 'has_delivery' => false]],
                'ready' => false,
            ]],
            'visible assigned method' => [[
                'methods' => [['id' => 11, 'name' => 'Credit card', 'visible' => true, 'has_delivery' => true]],
                'ready' => true,
            ]],
            'one available method suffices' => [[
                'methods' => [
                    ['id' => 11, 'name' => 'Credit card', 'visible' => true, 'has_delivery' => true],
                    ['id' => 12, 'name' => 'PayPay', 'visible' => false, 'has_delivery' => false],
                ],
                'ready' => true,
            ]],
        ];
    }

}
