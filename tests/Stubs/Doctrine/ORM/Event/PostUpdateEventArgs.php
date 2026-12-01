<?php

namespace Doctrine\ORM\Event;

class PostUpdateEventArgs
{
    private $object;

    public function __construct($object, $objectManager) { $this->object = $object; }
    public function getObject() { return $this->object; }
}
