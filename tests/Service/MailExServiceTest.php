<?php

namespace Tests\Komoju42\Service;

use Doctrine\ORM\EntityManagerInterface;
use Eccube\Common\EccubeConfig;
use Eccube\Entity\BaseInfo;
use Eccube\Entity\MailHistory;
use Eccube\Entity\MailTemplate;
use Eccube\Entity\Order;
use Eccube\Repository\AbstractRepository;
use Eccube\Repository\BaseInfoRepository;
use Eccube\Repository\MailHistoryRepository;
use Eccube\Repository\MailTemplateRepository;
use PHPUnit\Framework\TestCase;
use Plugin\Komoju42\Service\MailExService;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use Twig\Environment;

class MailExServiceTest extends TestCase
{
    private $entityManager;
    private $mailer;
    private $history;
    private $twig;

    public function testUnappliedPaymentAlertGoesToTheShopOnly()
    {
        $this->mailer->expects($this->once())->method('send')->with($this->callback(fn (Email $mail) =>
            $mail->getTo() === ['shop@example.com'] && $mail->getBcc() === null
            && strpos($mail->getSubject(), '[彩のジェラート] ') === 0));
        $this->history->expects($this->never())->method('save');

        $this->service(null)->sendUnappliedPaymentMail((new Order())->setEmail('customer@example.com'), 'pay_1', 4080, 'jpy');
    }

    public function testRefundLinkMailGoesToTheCustomerWithHtmlAndIsRecordedInHistory()
    {
        $order = (new Order())->setEmail('customer@example.com');
        $templates = $this->createMock(AbstractRepository::class);
        $templates->method('findOneBy')->willReturn((new MailTemplate())->setFileName('refund.twig')->setMailSubject('返金のご案内'));
        $this->entityManager->method('getRepository')->with(MailTemplate::class)->willReturn($templates);
        $this->twig->method('render')->willReturnCallback(fn ($name, $context) =>
            ($name === 'refund.html.twig' ? 'HTML ' : 'TEXT ') . $context['redirect_url']);
        $this->mailer->expects($this->once())->method('send')->with($this->callback(fn (Email $mail) =>
            $mail->getTo() === ['customer@example.com'] && $mail->getBcc() === ['shop@example.com']
            && $mail->getTextBody() === 'TEXT https://r' && $mail->getHtmlBody() === 'HTML https://r'));
        $this->history->expects($this->once())->method('save')->with($this->callback(fn (MailHistory $history) =>
            $history->getOrder() === $order && $history->getMailSubject() === '[彩のジェラート] 返金のご案内'
            && $history->getMailBody() === 'TEXT https://r' && $history->getMailHtmlBody() === 'HTML https://r'));

        $this->service('refund.html.twig')->sendRefundRedirectMail($order, 'https://r');
    }

    private function service(?string $htmlTemplate): MailExService
    {
        $baseInfo = (new BaseInfo())->setShopName('彩のジェラート')->setEmail01('shop@example.com')
            ->setEmail03('reply@example.com')->setEmail04('bounce@example.com');
        $baseInfos = $this->createMock(BaseInfoRepository::class);
        $baseInfos->method('get')->willReturn($baseInfo);
        $service = $this->getMockBuilder(MailExService::class)->setConstructorArgs([
            $this->entityManager, $this->mailer, $this->createMock(MailTemplateRepository::class), $this->history,
            $baseInfos, $this->createMock(EventDispatcherInterface::class), $this->twig, $this->createMock(EccubeConfig::class),
        ])->onlyMethods(['getHtmlTemplate'])->getMock();
        $service->method('getHtmlTemplate')->willReturn($htmlTemplate);
        return $service;
    }

    protected function setUp(): void
    {
        $this->entityManager = $this->createMock(EntityManagerInterface::class);
        $this->mailer = $this->createMock(MailerInterface::class);
        $this->history = $this->createMock(MailHistoryRepository::class);
        $this->twig = $this->createMock(Environment::class);
    }
}
