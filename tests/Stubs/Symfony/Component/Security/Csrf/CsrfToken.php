<?php

namespace Symfony\Component\Security\Csrf;

/** Minimal CsrfToken stub exposing its value. */
class CsrfToken
{
    private $id;
    private $value;

    public function __construct(string $id, string $value)
    {
        $this->id = $id;
        $this->value = $value;
    }

    public function getId() { return $this->id; }
    public function getValue() { return $this->value; }
}
