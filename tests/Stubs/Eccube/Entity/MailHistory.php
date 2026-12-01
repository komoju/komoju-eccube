<?php

namespace Eccube\Entity;

/** setX($v) stores, getX() reads back. */
class MailHistory
{
    private $fields = [];

    public function __call($method, $args)
    {
        $field = lcfirst(substr($method, 3));
        if (strpos($method, 'set') === 0) { $this->fields[$field] = $args[0]; return $this; }
        return $this->fields[$field] ?? null;
    }
}
