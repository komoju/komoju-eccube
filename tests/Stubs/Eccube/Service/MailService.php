<?php

namespace Eccube\Service;

/**
 * Minimal stub of EC-CUBE's order confirmation mail service for unit tests
 * without a full EC-CUBE install.
 */
class MailService
{
    protected $mailer;
    protected $twig;
    protected $BaseInfo;

    /** EC-CUBE 4.3's 7-argument signature; keeps what subclasses read. */
    public function __construct($mailer = null, $mailTemplateRepository = null, $mailHistoryRepository = null, $baseInfoRepository = null, $eventDispatcher = null, $twig = null, $eccubeConfig = null)
    {
        $this->mailer = $mailer;
        $this->twig = $twig;
        $this->BaseInfo = $baseInfoRepository ? $baseInfoRepository->get() : null;
    }

    public function getHtmlTemplate($templateName)
    {
        return null;
    }

    public function sendOrderMail(\Eccube\Entity\Order $Order)
    {
    }
}
