<?php

namespace Doctrine\ORM;

interface EntityManagerInterface
{
    public function find($entityName, $id);
    public function persist($entity);
    public function remove($entity);
    public function flush($entity = null);
    public function getRepository($entityName);
    public function clear($entityName = null);
    public function contains($entity);
    public function getConnection();
    public function createQueryBuilder();
    public function lock($entity, $lockMode, $lockVersion = null);
    public function refresh($entity);
    public function isOpen();
}
