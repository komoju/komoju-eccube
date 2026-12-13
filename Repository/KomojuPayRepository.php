<?php

namespace Plugin\Komoju42\Repository;

use Eccube\Repository\AbstractRepository;
// use Symfony\Bridge\Doctrine\RegistryInterface;
use Doctrine\Persistence\ManagerRegistry as RegistryInterface;
use Eccube\Entity\Payment;
use Plugin\Komoju42\Entity\KomojuPay;

class KomojuPayRepository extends AbstractRepository{
    /**
     * KomojuPayRepository constructor.
     *
     * @param RegistryInterface $registry
     */
    public function __construct(RegistryInterface $registry)
    {
        parent::__construct($registry, KomojuPay::class);
    }
    public function getEnabledMethods(){
        return $this->findBy(['enabled' =>  true]);
    }
    public function getEnabledMethodsString(){
        $methods = $this->getEnabledMethods();

        $arr = [];
        foreach($methods as $method){
            $arr[] = $method->getName();
        }
        return $arr;
    }
    public function findByPayment(Payment $payment): ?KomojuPay{
        // Legacy duplicates are safe only when every row names the same method.
        $match = null;
        foreach($this->findBy(['Payment' => $payment]) as $method){
            $slug = $method->getName();
            if(trim((string)$slug) === '' || ($match && $match->getName() !== $slug)){
                return null;
            }
            $match = $method;
        }
        return $match;
    }
}