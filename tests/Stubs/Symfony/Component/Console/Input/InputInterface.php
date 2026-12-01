<?php

namespace Symfony\Component\Console\Input;

interface InputInterface
{
    public function getOption(string $name);
}
