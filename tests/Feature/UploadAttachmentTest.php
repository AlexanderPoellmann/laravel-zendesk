<?php

use AlexanderPoellmann\LaravelZendesk\Data\AttachmentData;
use AlexanderPoellmann\LaravelZendesk\Exceptions\ZendeskException;
use Illuminate\Support\Facades\Http;

it('uploads the file contents with its MIME type using the requested authentication mode', function (string $method, bool $authenticated): void {
    $path = tempnam(sys_get_temp_dir(), 'zendesk-test-');
    file_put_contents($path, 'file contents');
    $this->fakeZendesk([['upload' => [
        'token' => 'upload-token',
        'expires_at' => '2026-09-26T00:00:00Z',
        'attachments' => [],
    ]]]);

    try {
        $response = zendesk()->uploads()->{$method}(new AttachmentData($path, 'text/plain', 'contact form.txt'));
    } finally {
        unlink($path);
    }

    expect($response->token)->toBe('upload-token')
        ->and($response->expires_at)->toBe('2026-09-26T00:00:00Z');
    $request = $this->assertZendeskRequest('POST', 'uploads.json', authenticated: $authenticated);
    expect($request->body())->toBe('file contents')
        ->and($request->header('Content-Type'))->toBe(['text/plain'])
        ->and($request->toPsrRequest()->getUri()->getQuery())->toBe('filename=contact%20form.txt');
})->with([
    'anonymous upload' => ['createAnonymous', false],
    'authenticated upload' => ['create', true],
]);

it('sends the type v0.2 sent when no MIME type is given', function (): void {
    $this->fakeZendesk([['upload' => ['token' => 'upload-token', 'expires_at' => '2026-09-26T00:00:00Z', 'attachments' => []]]]);

    zendesk()->uploads()->createAnonymous(new AttachmentData(__FILE__, ' ', 'test.php'));

    expect($this->assertZendeskRequest('POST', 'uploads.json', authenticated: false)->header('Content-Type'))->toBe(['application/binary']);
});

it('fails before making an api call when an attachment is missing', function (string $method): void {
    $this->fakeZendesk([]);

    expect(fn () => zendesk()->uploads()->{$method}(new AttachmentData(__DIR__.'/missing.txt', 'text/plain', 'missing.txt')))
        ->toThrow(ZendeskException::class, 'does not exist or is not a file');
    Http::assertNothingSent();
})->with(['createAnonymous', 'create']);
