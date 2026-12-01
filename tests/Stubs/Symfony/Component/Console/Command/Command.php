<?php

namespace Symfony\Component\Console\Command;

use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/** Runs configure() on construction and execute() from run(), like the real Command. */
class Command
{
    public function __construct($name = null) { $this->configure(); }
    protected function configure() {}
    public function setName($name) { return $this; }
    public function setDescription($description) { return $this; }
    public function addOption(...$args) { return $this; }
    public function run(InputInterface $input, OutputInterface $output) { return $this->execute($input, $output); }
}
