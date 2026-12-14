<?php

namespace Eccube\Event;

class TemplateEvent
{
    public function setParameter($key, $value)
    {
    }

    public function addSnippet($snippet, $include = true)
    {
        // Tests mock snippet registration without loading the EC-CUBE renderer.
    }
}
