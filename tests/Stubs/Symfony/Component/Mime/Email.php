<?php

namespace Symfony\Component\Mime;

/** Records fields: subject()/text()/html() keep their value, address setters like to() their argument list. */
class Email
{
    private $fields = [];

    public function __call($method, $args)
    {
        if (strpos($method, 'get') === 0) { return $this->fields[lcfirst(substr($method, 3))] ?? null; }
        $this->fields[$method] = in_array($method, ['subject', 'text', 'html'], true) ? $args[0] : $args;
        return $this;
    }

    public function getTextBody() { return $this->fields['text'] ?? null; }
    public function getHtmlBody() { return $this->fields['html'] ?? null; }
}
