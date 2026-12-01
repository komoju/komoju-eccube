<?php

namespace Symfony\Component\Mime;

class Address
{
    private $address;

    public function __construct(string $address, string $name = '') { $this->address = $address; }
    public function getAddress() { return $this->address; }
}
