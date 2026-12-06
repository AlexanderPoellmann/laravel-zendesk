<?php

namespace AlexanderPoellmann\LaravelZendesk\Tests\Fixtures;

use AlexanderPoellmann\LaravelZendesk\Contracts\TokenProvider;

class RecordingTokenProvider implements TokenProvider
{
    public int $forgotten = 0;

    public function token(): string
    {
        return 'provided-token';
    }

    public function forget(): void
    {
        $this->forgotten++;
    }
}
