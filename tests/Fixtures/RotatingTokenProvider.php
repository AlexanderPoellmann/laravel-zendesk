<?php

namespace AlexanderPoellmann\LaravelZendesk\Tests\Fixtures;

use AlexanderPoellmann\LaravelZendesk\Contracts\TokenProvider;

/** Returns a new token after every forget(), like a provider that can refresh. */
class RotatingTokenProvider implements TokenProvider
{
    public int $forgotten = 0;

    public function token(): string
    {
        return 'rotating-token-'.$this->forgotten;
    }

    public function forget(): void
    {
        $this->forgotten++;
    }
}
