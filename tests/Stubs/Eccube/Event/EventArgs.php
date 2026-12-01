<?php

namespace Eccube\Event;

class EventArgs
{
    private $arguments;

    public function __construct(array $arguments = []) { $this->arguments = $arguments; }
    public function getArgument($key) { return $this->arguments[$key]; }
}
