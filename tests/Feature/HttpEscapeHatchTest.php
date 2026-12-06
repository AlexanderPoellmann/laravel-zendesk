<?php

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

it('sends an authenticated request to the API base URL', function (): void {
    Http::fake(['*/api/v2/*' => Http::response(['tags' => ['vip']])]);

    $response = zendesk()->http()->put('tickets/42/tags.json', ['tags' => ['vip']]);

    expect($response->json('tags'))->toBe(['vip']);
    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request->method() === 'PUT'
        && $request->url() === 'https://example.zendesk.com/api/v2/tickets/42/tags.json'
        && $request->header('Authorization') === ['Bearer test-token']
        && $request->header('Accept') === ['application/json']
        && $request->data() === ['tags' => ['vip']]);
});

it('sends an anonymous request without credentials', function (): void {
    Http::fake(['*/api/v2/*' => Http::response(['locales' => []])]);

    zendesk()->anonymousHttp()->get('locales/public.json');

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://example.zendesk.com/api/v2/locales/public.json'
        && ! $request->hasHeader('Authorization'));
});

it('includes a custom port in the base URL', function (): void {
    config()->set('laravel-zendesk.port', 8443);
    Http::fake(['*/api/v2/*' => Http::response([])]);

    zendesk()->http()->get('tickets.json');

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://example.zendesk.com:8443/api/v2/tickets.json');
});

it('does not follow redirects', function (Closure $request): void {
    $options = [];
    Http::fake(function (Request $request, array $requestOptions) use (&$options) {
        $options = $requestOptions;

        return Http::response('', 302, ['Location' => 'https://elsewhere.example/']);
    });

    $response = $request()->get('tickets.json');

    expect($options['allow_redirects'])->toBeFalse()
        ->and($response->status())->toBe(302);
    Http::assertSentCount(1);
})->with([
    'http' => [fn (): PendingRequest => zendesk()->http()],
    'anonymousHttp' => [fn (): PendingRequest => zendesk()->anonymousHttp()],
]);

it('adds no retries and maps no errors', function (): void {
    Http::fake(['*/api/v2/*' => Http::sequence()->push(['error' => 'Failed'], 503)->push(['ticket' => ['id' => 42]])]);

    $response = zendesk()->http()->get('tickets/42.json');

    expect($response->status())->toBe(503);
    Http::assertSentCount(1);
});

it('returns a new request each time', function (): void {
    expect(zendesk()->http())->not->toBe(zendesk()->http())
        ->and(zendesk()->anonymousHttp())->not->toBe(zendesk()->anonymousHttp());
});
