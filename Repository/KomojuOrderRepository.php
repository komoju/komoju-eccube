<?php

namespace Plugin\Komoju42\Repository;

// use Symfony\Bridge\Doctrine\RegistryInterface;
use Doctrine\Persistence\ManagerRegistry as RegistryInterface;
use Eccube\Repository\AbstractRepository;
use Eccube\Entity\Master\OrderStatus;
use Plugin\Komoju42\Entity\KomojuOrder;

class KomojuOrderRepository extends AbstractRepository{
    
    public function __construct(RegistryInterface $registry){
        parent::__construct($registry, KomojuOrder::class);
    }    

    /**
     * Only the latest attempt can hold the reservation, even if its replacement
     * is too young, already settled, or beyond this sweep's upper bound.
     *
     * @return KomojuOrder[]
     */
    public function findOpenPendingAttempts(int $afterId, int $upperId, int $limit, \DateTimeInterface $createdBefore): array{
        return $this->createQueryBuilder('ko')
            ->innerJoin('ko.Order', 'o')
            ->addSelect('o')
            ->where('ko.id > :afterId AND ko.id <= :upperId')
            ->andWhere("ko.komoju_session_id <> ''")
            ->andWhere('NOT EXISTS (SELECT newer.id FROM ' . KomojuOrder::class . ' newer
                WHERE newer.Order = ko.Order AND newer.id > ko.id)')
            ->andWhere('ko.canceled_at IS NULL')
            ->andWhere('ko.captured_at IS NULL')
            ->andWhere('ko.created_at < :createdBefore')
            ->andWhere('IDENTITY(o.OrderStatus) = :pending')
            ->setParameter('afterId', $afterId)
            ->setParameter('upperId', $upperId)
            ->setParameter('createdBefore', $createdBefore)
            ->setParameter('pending', OrderStatus::PENDING)
            ->orderBy('ko.id', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }
}