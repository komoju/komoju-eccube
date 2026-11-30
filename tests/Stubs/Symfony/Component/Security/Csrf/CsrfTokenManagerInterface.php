<?php

namespace Symfony\Component\Security\Csrf;

/** Minimal CsrfTokenManagerInterface stub for listener tests. */
interface CsrfTokenManagerInterface
{
    public function getToken(string $tokenId);
}
