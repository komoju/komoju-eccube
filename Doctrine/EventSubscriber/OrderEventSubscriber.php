<?php

namespace Plugin\Komoju42\Doctrine\EventSubscriber;

use Doctrine\Common\EventSubscriber;
use Doctrine\ORM\Event\PostUpdateEventArgs;
use Doctrine\ORM\EntityManagerInterface;
use Eccube\Entity\Order;
use Eccube\Entity\Master\OrderStatus;
use Plugin\Komoju42\Service\Method\KomojuPayment;
use Plugin\Komoju42\Service\KomojuService;

// The redirect after an archive upload can still run the 1.2/1.3.0 container,
// which requires a Doctrine subscriber before it can even load the admin user.
class OrderEventSubscriber implements EventSubscriber
{
    protected $komoju_service;
    protected $entityManager;

    public function __construct(EntityManagerInterface $entityManager, KomojuService $komojuService){
        $this->entityManager = $entityManager;
        $this->komoju_service = $komojuService;
    }

    public function getSubscribedEvents(): array
    {
        return ['postUpdate'];
    }

    public function postUpdate(PostUpdateEventArgs $args){
        $Order = $args->getObject();
        if(!$Order instanceof Order){
            return;
        }
        $payment = $Order->getPayment();
        if(!$payment || $payment->getMethodClass() !== KomojuPayment::class){
            return;
        }
        if($Order->getOrderStatus()->getId() == OrderStatus::CANCEL){
            $this->komoju_service->cancelKomojuOrderByOrder($Order);
        }
    }
}