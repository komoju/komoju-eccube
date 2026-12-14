<?php

namespace Eccube\Entity;

class Plugin
{
    private $enabled = false;

    public function isEnabled() { return $this->enabled; }
    public function setEnabled($enabled) { $this->enabled = $enabled; return $this; }
}
