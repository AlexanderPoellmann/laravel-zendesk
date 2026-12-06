<?php

namespace AlexanderPoellmann\LaravelZendesk\Tests\Fixtures;

use AlexanderPoellmann\LaravelZendesk\Contracts\TokenProvider;

/** Returns a new token after every forget(), like a provider that can refresh. */
class RotatingTokenProvider implements TokenProvider
{
    public int $forgotten = 0;

    /** @var list<string> The tokens forget() received, in order. */
    public array $rejected = [];

    public function token(): string
    {
        return 'rotating-token-'.$this->forgotten;
    }

    public function forget(#[\SensitiveParameter] string $rejected): void
    {
        $this->forgotten++;
        $this->rejected[] = $rejected;
    }
}
