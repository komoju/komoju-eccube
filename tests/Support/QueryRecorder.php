<?php

namespace Tests\Komoju42\Support;

/** Fluent stand-in for a Doctrine QueryBuilder and its Query: records parameters, returns canned results. */
class QueryRecorder
{
    public $parameters = [];
    public $executed = false;
    private $results;

    public function __construct(array $results = []) { $this->results = $results; }

    public function __call($method, $args)
    {
        if ($method === 'setParameter') { $this->parameters[$args[0]] = $args[1]; }
        if ($method === 'execute') { $this->executed = true; }
        return array_key_exists($method, $this->results) ? $this->results[$method] : $this;
    }
}
