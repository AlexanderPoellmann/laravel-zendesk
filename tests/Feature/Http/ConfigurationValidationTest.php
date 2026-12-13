<?php

use AlexanderPoellmann\LaravelZendesk\Exceptions\ConfigurationException;
use AlexanderPoellmann\LaravelZendesk\Http\ZendeskConnection;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    config()->set('laravel-zendesk', [
        'subdomain' => 'example',
        'auth' => 'token',
        'token' => 'test-token',
    ]);
    Http::fake();
});

function zendeskConfigError(): ConfigurationException
{
    try {
        app(ZendeskConnection::class)->apiUrl('tickets.json');
    } catch (ConfigurationException $exception) {
        Http::assertNothingSent();

        return $exception;
    }

    test()->fail('No ConfigurationException was thrown.');
}

it('accepts a valid subdomain', function (string $value, string $host): void {
    config()->set('laravel-zendesk.subdomain', $value);

    expect(app(ZendeskConnection::class)->apiUrl('tickets.json'))->toBe("https://{$host}/api/v2/tickets.json");
})->with([
    'plain' => ['acme', 'acme.zendesk.com'],
    'hyphen and digits' => ['acme-support2', 'acme-support2.zendesk.com'],
    'upper case' => ['ACME-Support', 'acme-support.zendesk.com'],
    'padded' => ["  acme\n", 'acme.zendesk.com'],
    'one character' => ['a', 'a.zendesk.com'],
    '63 characters' => [str_repeat('a', 63), str_repeat('a', 63).'.zendesk.com'],
]);

it('rejects an invalid subdomain and names ZENDESK_SUBDOMAIN', function (string $value, string $message): void {
    config()->set('laravel-zendesk.subdomain', $value);

    expect(zendeskConfigError()->getMessage())->toBe($message);
})->with([
    'full hostname' => ['acme.zendesk.com', 'Invalid Zendesk subdomain [acme.zendesk.com] (laravel-zendesk.subdomain, ZENDESK_SUBDOMAIN). Set only the subdomain: ZENDESK_SUBDOMAIN=acme.'],
    'URL' => ['https://Acme.zendesk.com/', 'Invalid Zendesk subdomain [https://Acme.zendesk.com/] (laravel-zendesk.subdomain, ZENDESK_SUBDOMAIN). Set only the subdomain: ZENDESK_SUBDOMAIN=acme.'],
    'leading hyphen' => ['-acme', 'Invalid Zendesk subdomain [-acme] (laravel-zendesk.subdomain, ZENDESK_SUBDOMAIN). Use only letters, digits and hyphens, such as ZENDESK_SUBDOMAIN=acme for acme.zendesk.com.'],
    'trailing hyphen' => ['acme-', 'Invalid Zendesk subdomain [acme-] (laravel-zendesk.subdomain, ZENDESK_SUBDOMAIN). Use only letters, digits and hyphens, such as ZENDESK_SUBDOMAIN=acme for acme.zendesk.com.'],
    'underscore' => ['acme_support', 'Invalid Zendesk subdomain [acme_support] (laravel-zendesk.subdomain, ZENDESK_SUBDOMAIN). Use only letters, digits and hyphens, such as ZENDESK_SUBDOMAIN=acme for acme.zendesk.com.'],
    'inner space' => ['acme support', 'Invalid Zendesk subdomain [acme support] (laravel-zendesk.subdomain, ZENDESK_SUBDOMAIN). Use only letters, digits and hyphens, such as ZENDESK_SUBDOMAIN=acme for acme.zendesk.com.'],
    'user info' => ['user@acme', 'Invalid Zendesk subdomain [user@acme] (laravel-zendesk.subdomain, ZENDESK_SUBDOMAIN). Use only letters, digits and hyphens, such as ZENDESK_SUBDOMAIN=acme for acme.zendesk.com.'],
    '64 characters' => [str_repeat('a', 64), 'Invalid Zendesk subdomain ['.str_repeat('a', 64).'] (laravel-zendesk.subdomain, ZENDESK_SUBDOMAIN). Use only letters, digits and hyphens, such as ZENDESK_SUBDOMAIN=acme for acme.zendesk.com.'],
    'trailing newline inside' => ["acme\nevil", "Invalid Zendesk subdomain [acme\nevil] (laravel-zendesk.subdomain, ZENDESK_SUBDOMAIN). Use only letters, digits and hyphens, such as ZENDESK_SUBDOMAIN=acme for acme.zendesk.com."],
]);

it('accepts a plain hostname', function (string $hostname): void {
    config()->set('laravel-zendesk.hostname', $hostname);

    expect(app(ZendeskConnection::class)->apiUrl('tickets.json'))->toBe("https://example.{$hostname}/api/v2/tickets.json");
})->with(['zendesk.com', 'zendesk-staging.example.co.uk', 'localhost', 'ZENDESK.COM']);

it('rejects a hostname that is not a plain DNS name and names ZENDESK_HOSTNAME', function (string $hostname): void {
    config()->set('laravel-zendesk.hostname', $hostname);

    expect(zendeskConfigError()->getMessage())
        ->toBe("Invalid Zendesk hostname [{$hostname}] (laravel-zendesk.hostname, ZENDESK_HOSTNAME). Use a plain hostname such as zendesk.com, without scheme, port or path; set a port in ZENDESK_PORT.");
})->with([
    'scheme' => ['https://zendesk.com'],
    'path' => ['zendesk.com/api'],
    'port' => ['zendesk.com:8443'],
    'user info' => ['evil.com@zendesk.com'],
    'fragment' => ['evil.com#zendesk.com'],
    'query' => ['evil.com?zendesk.com'],
    'whitespace' => ['zendesk .com'],
    'leading dot' => ['.zendesk.com'],
    'trailing dot' => ['zendesk.com.'],
    'empty label' => ['zendesk..com'],
    'underscore' => ['zen_desk.com'],
]);

it('accepts a numeric timeout greater than 0', function (mixed $value, float $expected): void {
    config()->set('laravel-zendesk.timeout', $value);
    config()->set('laravel-zendesk.connect_timeout', $value);

    $options = app(ZendeskConnection::class)->anonymous()->getOptions();

    expect($options['timeout'])->toBe($expected)
        ->and($options['connect_timeout'])->toBe($expected);
})->with([
    'int' => [30, 30.0],
    'float' => [2.5, 2.5],
    'numeric string' => ['30', 30.0],
    'decimal string' => [' 0.5 ', 0.5],
]);

it('uses the default timeouts when none are set', function (mixed $value): void {
    config()->set('laravel-zendesk.timeout', $value);
    config()->set('laravel-zendesk.connect_timeout', $value);

    $options = app(ZendeskConnection::class)->anonymous()->getOptions();

    expect($options['timeout'])->toBe(30.0)
        ->and($options['connect_timeout'])->toBe(5.0);
})->with([null, '']);

it('rejects a timeout that is not a number greater than 0 and names its variable', function (string $key, string $env, mixed $value, string $shown): void {
    config()->set("laravel-zendesk.{$key}", $value);

    expect(zendeskConfigError()->getMessage())
        ->toBe("Invalid Zendesk timeout [{$shown}] (laravel-zendesk.{$key}, {$env}). Use a number of seconds greater than 0.");
})->with([
    ['timeout', 'ZENDESK_TIMEOUT'],
    ['connect_timeout', 'ZENDESK_CONNECT_TIMEOUT'],
])->with([
    'zero' => [0, '0'],
    'zero string' => ['0', '0'],
    'negative' => ['-5', '-5'],
    'not numeric' => ['thirty', 'thirty'],
    'unit' => ['30s', '30s'],
    'infinite' => ['1e999', '1e999'],
    'bool' => [true, 'bool'],
]);

it('accepts a port from 1 to 65535', function (mixed $value, string $origin): void {
    config()->set('laravel-zendesk.port', $value);

    expect(app(ZendeskConnection::class)->apiUrl('x'))->toBe("{$origin}/api/v2/x");
})->with([
    'int' => [8443, 'https://example.zendesk.com:8443'],
    'string' => ['8443', 'https://example.zendesk.com:8443'],
    'lowest' => [1, 'https://example.zendesk.com:1'],
    'highest' => ['65535', 'https://example.zendesk.com:65535'],
    'scheme default' => ['443', 'https://example.zendesk.com'],
    'null' => [null, 'https://example.zendesk.com'],
    'empty' => ['', 'https://example.zendesk.com'],
]);

it('rejects an invalid port and names ZENDESK_PORT', function (mixed $value, string $shown): void {
    config()->set('laravel-zendesk.port', $value);

    expect(zendeskConfigError()->getMessage())
        ->toBe("Invalid Zendesk port [{$shown}] (laravel-zendesk.port, ZENDESK_PORT). Use a whole number from 1 to 65535, or leave it empty for the scheme's port.");
})->with([
    'zero' => [0, '0'],
    'too high' => [65536, '65536'],
    'negative' => ['-1', '-1'],
    'not numeric' => ['https', 'https'],
    'decimal' => ['443.5', '443.5'],
    'float' => [443.0, '443'],
]);

it('validates the configuration without sending a request', function (): void {
    app(ZendeskConnection::class)->validate();

    Http::assertNothingSent();
});

it('reports a missing credential from validate()', function (): void {
    config()->set('laravel-zendesk.auth', 'client_credentials');

    expect(fn () => app(ZendeskConnection::class)->validate())
        ->toThrow(ConfigurationException::class, 'Set ZENDESK_CLIENT_ID.');
    Http::assertNothingSent();
});

it('rejects a setting of the token request that is not valid UTF-8 without showing it', function (string $key, string $env): void {
    config()->set('laravel-zendesk', [
        'subdomain' => 'example',
        'auth' => 'client_credentials',
        'client_id' => 'client-id',
        'client_secret' => 'client-secret-value',
        'scope' => 'read write',
        $key => "setting-value-\xFC",
    ]);

    expect(fn () => zendesk()->users()->me())
        ->toThrow(ConfigurationException::class, "Invalid Zendesk configuration value [laravel-zendesk.{$key}] ({$env}): it is not valid UTF-8.");
    Http::assertNothingSent();
})->with([
    ['client_id', 'ZENDESK_CLIENT_ID'],
    ['client_secret', 'ZENDESK_CLIENT_SECRET'],
    ['scope', 'ZENDESK_SCOPE'],
]);
