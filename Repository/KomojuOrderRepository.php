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
     * Unsettled session attempts of 決済処理中 orders created before $createdBefore,
     * in id order after $afterId, so a batch run cannot revisit one record.
     *
     * @return KomojuOrder[]
     */
    public function findOpenPendingAttempts(int $afterId, int $limit, \DateTimeInterface $createdBefore): array{
        return $this->createQueryBuilder('ko')
            ->innerJoin('ko.Order', 'o')
            ->where('ko.id > :afterId')
            ->andWhere('ko.komoju_session_id IS NOT NULL')
            ->andWhere('ko.canceled_at IS NULL')
            ->andWhere('ko.captured_at IS NULL')
            ->andWhere('ko.created_at < :createdBefore')
            ->andWhere('IDENTITY(o.OrderStatus) = :pending')
            ->setParameter('afterId', $afterId)
            ->setParameter('createdBefore', $createdBefore)
            ->setParameter('pending', OrderStatus::PENDING)
            ->orderBy('ko.id', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }
}