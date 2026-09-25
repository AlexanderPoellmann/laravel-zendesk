<?php

use AlexanderPoellmann\LaravelZendesk\Exceptions\ZendeskException;

it('uploads the file contents using the requested authentication mode', function (string $method, bool $authenticated): void {
    $path = tempnam(sys_get_temp_dir(), 'zendesk-test-');
    file_put_contents($path, 'file contents');
    $this->fakeZendesk([['upload' => [
        'token' => 'upload-token',
        'expires_at' => '2026-09-26T00:00:00Z',
        'attachments' => [],
    ]]]);

    try {
        $response = zendesk()->{$method}($path, 'text/plain', 'contact form.txt');

        expect($response->token)->toBe('upload-token')
            ->and($response->expires_at)->toBe('2026-09-26T00:00:00Z');
        $request = $this->assertZendeskRequest('POST', 'uploads.json', authenticated: $authenticated);
        expect((string) $request->getBody())->toBe('file contents')
            ->and(rawurldecode($request->getUri()->getQuery()))->toBe('filename=contact form.txt');
    } finally {
        // The real upstream client keeps the upload stream in its debug state.
        foreach ($this->zendeskHistory as $transaction) {
            $transaction['request']->getBody()->close();
        }
        unlink($path);
    }
})->with([
    'legacy anonymous alias' => ['uploadAttachment', false],
    'explicit anonymous upload' => ['uploadAnonymousAttachment', false],
    'authenticated upload' => ['uploadAuthenticatedAttachment', true],
]);

it('fails before making an api call when an attachment is missing', function (): void {
    $this->fakeZendesk([]);

    expect(fn () => zendesk()->uploadAttachment(__DIR__.'/missing.txt', 'text/plain', 'missing.txt'))
        ->toThrow(ZendeskException::class, 'does not exist or is not a file');
    expect($this->zendeskHistory)->toBe([]);
});
