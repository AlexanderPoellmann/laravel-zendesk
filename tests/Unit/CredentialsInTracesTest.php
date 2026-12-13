<?php

use AlexanderPoellmann\LaravelZendesk\Exceptions\AuthenticationException;
use AlexanderPoellmann\LaravelZendesk\Exceptions\ConfigurationException;
use AlexanderPoellmann\LaravelZendesk\Exceptions\ConnectionException;
use AlexanderPoellmann\LaravelZendesk\Exceptions\NotFoundException;
use AlexanderPoellmann\LaravelZendesk\Exceptions\ServerException;
use AlexanderPoellmann\LaravelZendesk\Exceptions\UnexpectedResponseException;
use Symfony\Component\Process\Process;

/*
 * With zend.exception_ignore_args=0, as in development and in error reporters that collect frame
 * arguments, every exception records the arguments of each frame. The scenarios run in a fresh
 * PHP process with that setting (tests/Fixtures/credentials-in-traces.php) and report which
 * credentials appear in print_r() of the exception chain, its getTrace() and getTraceAsString().
 */

it('keeps credentials out of exception traces', function (): void {
    $process = new Process([
        PHP_BINARY,
        '-d', 'zend.exception_ignore_args=0',
        // Deprecations of the lowest dependency versions must not corrupt the JSON on stdout.
        '-d', 'display_errors=stderr',
        __DIR__.'/../Fixtures/credentials-in-traces.php',
        realpath(__DIR__.'/../../vendor/autoload.php'),
    ]);
    $process->setTimeout(120);
    $process->mustRun();

    $output = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

    expect($output['ignore_args'])->toBe('0')
        ->and(array_map(static fn (array $result): array => [
            'class' => $result['class'],
            'args_recorded' => $result['args_recorded'],
            'unused_responses' => $result['unused_responses'],
            'leaks' => $result['leaks'],
        ], $output['results']))->toBe([
            'token endpoint 401' => ['class' => AuthenticationException::class, 'args_recorded' => true, 'unused_responses' => 0, 'leaks' => []],
            'token endpoint connection failure' => ['class' => ConnectionException::class, 'args_recorded' => true, 'unused_responses' => 0, 'leaks' => []],
            'API 401 with refresh' => ['class' => AuthenticationException::class, 'args_recorded' => true, 'unused_responses' => 0, 'leaks' => []],
            'failing token refresh' => ['class' => AuthenticationException::class, 'args_recorded' => true, 'unused_responses' => 0, 'leaks' => []],
            'API 403 with an access token' => ['class' => AuthenticationException::class, 'args_recorded' => true, 'unused_responses' => 0, 'leaks' => []],
            'API 403 with an API token' => ['class' => AuthenticationException::class, 'args_recorded' => true, 'unused_responses' => 0, 'leaks' => []],
            'API connection failure with an access token' => ['class' => ConnectionException::class, 'args_recorded' => true, 'unused_responses' => 0, 'leaks' => []],
            'API connection failure with an API token' => ['class' => ConnectionException::class, 'args_recorded' => true, 'unused_responses' => 0, 'leaks' => []],
            'API transport error with a response' => ['class' => ServerException::class, 'args_recorded' => true, 'unused_responses' => 0, 'leaks' => []],
            'API 2xx without the expected body' => ['class' => UnexpectedResponseException::class, 'args_recorded' => true, 'unused_responses' => 0, 'leaks' => []],
            'find() with an unmappable ticket' => ['class' => UnexpectedResponseException::class, 'args_recorded' => true, 'unused_responses' => 0, 'leaks' => []],
            'find() with an unmappable ticket and a fixed token' => ['class' => UnexpectedResponseException::class, 'args_recorded' => true, 'unused_responses' => 0, 'leaks' => []],
            'find() with an unmappable ticket and an API token' => ['class' => UnexpectedResponseException::class, 'args_recorded' => true, 'unused_responses' => 0, 'leaks' => []],
            'find() with an unmappable requester' => ['class' => UnexpectedResponseException::class, 'args_recorded' => true, 'unused_responses' => 0, 'leaks' => []],
            'list() with an unmappable ticket' => ['class' => UnexpectedResponseException::class, 'args_recorded' => true, 'unused_responses' => 0, 'leaks' => []],
            'search() with an unmappable ticket' => ['class' => UnexpectedResponseException::class, 'args_recorded' => true, 'unused_responses' => 0, 'leaks' => []],
            'find() with an unmappable ticket inside withTimeout()' => ['class' => UnexpectedResponseException::class, 'args_recorded' => true, 'unused_responses' => 0, 'leaks' => []],
            'find() with an unmappable ticket inside withoutRetries()' => ['class' => UnexpectedResponseException::class, 'args_recorded' => true, 'unused_responses' => 0, 'leaks' => []],
            // Unused responses here prove that nothing was sent, not even the token request.
            'create() with invalid UTF-8 and an access token' => ['class' => InvalidArgumentException::class, 'args_recorded' => true, 'unused_responses' => 2, 'leaks' => []],
            'create() with invalid UTF-8 and an API token' => ['class' => InvalidArgumentException::class, 'args_recorded' => true, 'unused_responses' => 1, 'leaks' => []],
            'anonymous request with invalid UTF-8' => ['class' => InvalidArgumentException::class, 'args_recorded' => true, 'unused_responses' => 1, 'leaks' => []],
            'invalid UTF-8 in the client secret' => ['class' => ConfigurationException::class, 'args_recorded' => true, 'unused_responses' => 2, 'leaks' => []],
            'exception during the wait before a retry' => ['class' => RuntimeException::class, 'args_recorded' => true, 'unused_responses' => 0, 'leaks' => []],
            'custom token provider inside withTimeout()' => ['class' => NotFoundException::class, 'args_recorded' => true, 'unused_responses' => 0, 'leaks' => []],
        ]);
});
