<?php

use AlexanderPoellmann\LaravelZendesk\Auth\AuthMethod;
use AlexanderPoellmann\LaravelZendesk\Exceptions\ConfigurationException;
use AlexanderPoellmann\LaravelZendesk\Exceptions\ZendeskException;

it('defaults to client_credentials when the auth method is unset', function (mixed $value): void {
    expect(AuthMethod::fromConfig($value))->toBe(AuthMethod::ClientCredentials);
})->with([
    'null' => [null],
    'empty' => [''],
    'whitespace' => ['   '],
]);

it('parses each supported auth method', function (string $value, AuthMethod $expected): void {
    expect(AuthMethod::fromConfig($value))->toBe($expected);
})->with([
    'client_credentials' => ['client_credentials', AuthMethod::ClientCredentials],
    'token' => ['token', AuthMethod::Token],
    'api_token' => ['api_token', AuthMethod::ApiToken],
    'case and whitespace' => [' API_TOKEN ', AuthMethod::ApiToken],
]);

it('rejects the removed auth methods and names the replacement', function (string $value, array $expected): void {
    expect(fn () => AuthMethod::fromConfig($value))->toThrow(
        function (ConfigurationException $exception) use ($value, $expected): void {
            expect($exception)->toBeInstanceOf(ZendeskException::class)
                ->and($exception->getMessage())->toContain("[{$value}] is no longer supported")
                ->and($exception->getMessage())->toContain('ZENDESK_AUTH_METHOD');

            foreach ($expected as $fragment) {
                expect($exception->getMessage())->toContain($fragment);
            }
        },
    );
})->with([
    'basic' => ['basic', ['Use [api_token] instead', '[client_credentials]']],
    'oauth' => ['oauth', ['Use [token] instead']],
    'auto' => ['auto', ['[client_credentials], [token] or [api_token] explicitly', '[client_credentials] is recommended']],
]);

it('rejects unknown auth methods', function (mixed $value, string $shown): void {
    expect(fn () => AuthMethod::fromConfig($value))->toThrow(
        ConfigurationException::class,
        "Unsupported Zendesk authentication method [{$shown}] (laravel-zendesk.auth, ZENDESK_AUTH_METHOD). Use [client_credentials], [token] or [api_token].",
    );
})->with([
    'unknown string' => ['magic', 'magic'],
    'integer' => [1, 'int'],
    'boolean' => [true, 'bool'],
]);
