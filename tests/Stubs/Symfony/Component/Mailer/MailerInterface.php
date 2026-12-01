<?php

namespace Symfony\Component\Mailer;

interface MailerInterface
{
    public function send($message, $envelope = null);
}
