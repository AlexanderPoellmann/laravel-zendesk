<?php

namespace AlexanderPoellmann\LaravelZendesk\Tests\Fixtures;

use AlexanderPoellmann\LaravelZendesk\Contracts\TokenProvider;

class RecordingTokenProvider implements TokenProvider
{
    public int $forgotten = 0;

    /** @var list<string> The tokens forget() received, in order. */
    public array $rejected = [];

    public function token(): string
    {
        return 'provided-token';
    }

    public function forget(#[\SensitiveParameter] string $rejected): void
    {
        $this->forgotten++;
        $this->rejected[] = $rejected;
    }
}
