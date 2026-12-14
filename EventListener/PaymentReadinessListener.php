<?php

namespace Plugin\Komoju42\EventListener;

use Eccube\Event\TemplateEvent;
use Eccube\Repository\PluginRepository;
use Plugin\Komoju42\Service\ConfigService;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

class PaymentReadinessListener implements EventSubscriberInterface
{
    private $configService;
    private $pluginRepository;

    public function __construct(ConfigService $configService, PluginRepository $pluginRepository)
    {
        $this->configService = $configService;
        $this->pluginRepository = $pluginRepository;
    }

    public static function getSubscribedEvents(): array
    {
        return [
            '@admin/index.twig' => 'onAdminTemplate',
            '@admin/Store/plugin.twig' => 'onAdminTemplate',
        ];
    }

    public function onAdminTemplate(TemplateEvent $event): void
    {
        // EC-CUBE renders the redirect after disabling with the previous
        // container, so the stored plugin state decides whether to warn.
        $plugin = $this->pluginRepository->findByCode('Komoju42');
        if (!$plugin || !$plugin->isEnabled()) {
            return;
        }
        $pending = $this->configService->isPaymentUpgradePending();
        if ($pending || !$this->configService->getPaymentSetup()['ready']) {
            $event->setParameter('komoju_upgrade_pending', $pending);
            $event->addSnippet('@Komoju42/admin/payment_readiness.twig');
        }
    }
}
