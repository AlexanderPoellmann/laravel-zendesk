<?php

/*
 * Run by CredentialsInTracesTest in a fresh PHP process with zend.exception_ignore_args=0, so
 * every exception records its frame arguments. Each scenario boots a new application, sends
 * requests through Laravel's real HTTP client stack to a Guzzle MockHandler (which reports
 * transfer stats like the cURL handler, so responses carry their request), and prints, as
 * JSON, which credential strings appear in the exception chain.
 *
 * Usage: php -d zend.exception_ignore_args=0 credentials-in-traces.php <path to vendor/autoload.php>
 */

use AlexanderPoellmann\LaravelZendesk\Contracts\TokenProvider;
use AlexanderPoellmann\LaravelZendesk\Data\AnonymousRequestData;
use AlexanderPoellmann\LaravelZendesk\Data\AnonymousRequesterData;
use AlexanderPoellmann\LaravelZendesk\Data\TicketData;
use AlexanderPoellmann\LaravelZendesk\Zendesk;
use AlexanderPoellmann\LaravelZendesk\ZendeskServiceProvider;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Exception\ResponseTransferException;
use GuzzleHttp\Exception\TransferException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Sleep;
use Orchestra\Testbench\Foundation\Application;
use Psr\Http\Message\RequestInterface;
use Spatie\LaravelData\LaravelDataServiceProvider;

require $argv[1];

const CLIENT_SECRET = 'cs-9f2Kq7XwLm4Rt8Vb';
const ACCESS_TOKEN_1 = 'at1-H3nP6sYc2Dq9Lf';
const ACCESS_TOKEN_2 = 'at2-Z8mW4tGr7Bk1Ns';
const FIXED_TOKEN = 'ft-K6yM3pDn8Us5Gz';
const API_TOKEN = 'api-T5vQ2xJh9Pe3Cw';
const PROVIDER_TOKEN = 'pt-D7rX4bFk2Wy6Ju';
const USERNAME = 'agent@example.com';

/** "Müller" in ISO-8859-1, as in an email that was not converted: not valid UTF-8. */
const INVALID_UTF8 = "M\xFCller";

/** Sends every request of the application to one MockHandler. */
final class MockedFactory extends Factory
{
    public function __construct(private readonly MockHandler $handler)
    {
        parent::__construct();
    }

    public function createPendingRequest(): PendingRequest
    {
        return parent::createPendingRequest()->setHandler($this->handler);
    }
}

/** A token provider of the app: the token in a property and no __debugInfo(). */
final class AppTokenProvider implements TokenProvider
{
    private string $token = PROVIDER_TOKEN;

    public function token(): string
    {
        return $this->token;
    }

    public function forget(#[SensitiveParameter] string $rejected): void {}
}

/** A JSON response from the queue. */
function json(int $status, array $body): Response
{
    return new Response($status, ['Content-Type' => 'application/json'], json_encode($body, JSON_THROW_ON_ERROR));
}

/** A token endpoint response with a new access token. */
function token(string $token): Response
{
    return json(200, ['access_token' => $token, 'token_type' => 'bearer', 'scope' => 'read write']);
}

/** A connection failure created inside the handler stack, as the cURL handler does. */
function connectionFailure(int $errno): Closure
{
    return static fn (RequestInterface $request, array $options): ConnectException => new ConnectException(
        "cURL error {$errno}: Failed to connect",
        $request,
    );
}

/**
 * A transport error that carried a response, created inside the handler stack. Guzzle 8 has its
 * own exception for it; in Guzzle 7 it is a RequestException.
 */
function transportErrorWithResponse(int $status): Closure
{
    $class = class_exists(ResponseTransferException::class) ? ResponseTransferException::class : RequestException::class;

    return static fn (RequestInterface $request, array $options): TransferException => new $class(
        'cURL error 18: transfer closed with outstanding read data remaining',
        $request,
        json($status, ['error' => 'Partial']),
    );
}

/**
 * The config and the queued responses of a scenario. Kept out of scenario()'s arguments, which
 * the trace records.
 *
 * @return array{0: array<string, mixed>, 1: list<Response|Closure>}
 */
function setup(string $scenario): array
{
    $clientCredentials = ['auth' => 'client_credentials', 'client_id' => 'client-id', 'client_secret' => CLIENT_SECRET];
    $fixedToken = ['auth' => 'token', 'token' => FIXED_TOKEN];
    $apiToken = ['auth' => 'api_token', 'username' => USERNAME, 'token' => API_TOKEN];
    // A subject of the wrong type: the ticket cannot be mapped.
    $unmappable = ['id' => 42, 'subject' => ['not a string']];
    $created = json(201, ['ticket' => ['id' => 42]]);

    return match ($scenario) {
        'token endpoint 401' => [$clientCredentials, [
            json(401, ['error' => 'invalid_client', 'error_description' => 'Client authentication failed']),
        ]],
        'token endpoint connection failure' => [$clientCredentials, [
            connectionFailure(6), connectionFailure(6), connectionFailure(6),
        ]],
        'API 401 with refresh' => [$clientCredentials, [
            token(ACCESS_TOKEN_1), json(401, ['error' => 'Unauthorized']), token(ACCESS_TOKEN_2), json(401, ['error' => 'Unauthorized']),
        ]],
        'failing token refresh' => [$clientCredentials, [
            token(ACCESS_TOKEN_1), json(401, ['error' => 'Unauthorized']), json(401, ['error' => 'invalid_client']),
        ]],
        'API 403 with an access token' => [$clientCredentials, [
            token(ACCESS_TOKEN_1), json(403, ['error' => ['title' => 'Forbidden', 'message' => 'No access']]),
        ]],
        'API 403 with an API token' => [$apiToken, [
            json(403, ['error' => ['title' => 'Forbidden', 'message' => 'No access']]),
        ]],
        'API connection failure with an access token' => [$clientCredentials, [
            token(ACCESS_TOKEN_1), connectionFailure(28),
        ]],
        'API connection failure with an API token' => [$apiToken, [
            connectionFailure(7),
        ]],
        'API transport error with a response' => [$apiToken, [
            transportErrorWithResponse(500),
        ]],
        'API 2xx without the expected body' => [$clientCredentials, [
            token(ACCESS_TOKEN_1), json(201, ['unexpected' => true]),
        ]],
        'find() with an unmappable ticket',
        'find() with an unmappable ticket inside withTimeout()',
        'find() with an unmappable ticket inside withoutRetries()' => [$clientCredentials, [
            token(ACCESS_TOKEN_1), json(200, ['ticket' => $unmappable]),
        ]],
        'find() with an unmappable ticket and a fixed token' => [$fixedToken, [
            json(200, ['ticket' => $unmappable]),
        ]],
        'find() with an unmappable ticket and an API token' => [$apiToken, [
            json(200, ['ticket' => $unmappable]),
        ]],
        'find() with an unmappable requester' => [$clientCredentials, [
            token(ACCESS_TOKEN_1), json(200, ['ticket' => ['id' => 42, 'requester_id' => 7], 'users' => [['id' => 7, 'name' => ['not a string']]]]),
        ]],
        'list() with an unmappable ticket' => [$clientCredentials, [
            token(ACCESS_TOKEN_1), json(200, ['tickets' => [$unmappable]]),
        ]],
        'search() with an unmappable ticket' => [$clientCredentials, [
            token(ACCESS_TOKEN_1), json(200, ['results' => [['result_type' => 'ticket'] + $unmappable]]),
        ]],
        // Nothing may be sent: every queued response must be left over.
        'create() with invalid UTF-8 and an access token' => [$clientCredentials, [token(ACCESS_TOKEN_1), $created]],
        'create() with invalid UTF-8 and an API token' => [$apiToken, [$created]],
        'anonymous request with invalid UTF-8' => [$clientCredentials, [json(201, ['request' => ['id' => 42]])]],
        'invalid UTF-8 in the client secret' => [['client_secret' => CLIENT_SECRET.INVALID_UTF8] + $clientCredentials, [
            token(ACCESS_TOKEN_1), $created,
        ]],
        'exception during the wait before a retry' => [$clientCredentials, [
            token(ACCESS_TOKEN_1), json(503, ['error' => 'Unavailable']),
        ]],
        'custom token provider inside withTimeout()' => [['auth' => 'token', 'token_provider' => AppTokenProvider::class], [
            json(404, ['error' => 'RecordNotFound']),
        ]],
    };
}

/** Run the callback while every wait before a retry throws, as a signal handler might. */
function withInterruptedWait(Closure $callback): mixed
{
    Sleep::whenFakingSleep(static fn () => throw new RuntimeException('Interrupted'));

    try {
        return $callback();
    } finally {
        Sleep::fake();
    }
}

/** The call a scenario makes: tickets()->create() unless its name says otherwise. */
function call(string $scenario): mixed
{
    return match ($scenario) {
        'find() with an unmappable ticket',
        'find() with an unmappable ticket and a fixed token',
        'find() with an unmappable ticket and an API token' => zendesk()->tickets()->find(42),
        'find() with an unmappable requester' => zendesk()->tickets()->find(42, ['include' => ['users']]),
        'find() with an unmappable ticket inside withTimeout()' => zendesk()->withTimeout(5, static fn (Zendesk $zendesk) => $zendesk->tickets()->find(42)),
        'find() with an unmappable ticket inside withoutRetries()' => zendesk()->withoutRetries(static fn (Zendesk $zendesk) => $zendesk->tickets()->find(42)),
        'list() with an unmappable ticket' => zendesk()->tickets()->list(),
        'search() with an unmappable ticket' => zendesk()->tickets()->search('damaged parcel'),
        'create() with invalid UTF-8 and an access token',
        'create() with invalid UTF-8 and an API token' => zendesk()->tickets()->create(new TicketData('Printer on fire', INVALID_UTF8)),
        'anonymous request with invalid UTF-8' => zendesk()->requests()->createAnonymous(
            new AnonymousRequestData(new AnonymousRequesterData('Jane', 'Doe', 'jane@example.com'), null, 'Printer on fire', INVALID_UTF8),
        ),
        'exception during the wait before a retry' => withInterruptedWait(static fn () => zendesk()->tickets()->find(42)),
        'custom token provider inside withTimeout()' => zendesk()->withTimeout(5, static fn (Zendesk $zendesk) => $zendesk->tickets()->find(42)),
        default => zendesk()->tickets()->create(new TicketData('Printer on fire', 'Help')),
    };
}

/**
 * @return array{class: string, message: string, args_recorded: bool, leaks: list<string>, unused_responses: int}
 */
function scenario(string $scenario): array
{
    [$config, $queue] = setup($scenario);
    $handler = new MockHandler($queue);
    unset($queue);

    $app = Application::create(options: [
        'extra' => ['providers' => [LaravelDataServiceProvider::class, ZendeskServiceProvider::class], 'dont-discover' => ['*']],
    ]);
    $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    $app['config']->set('cache.default', 'array');
    $app['config']->set('laravel-zendesk', ['subdomain' => 'example'] + $config);
    $app->instance(Factory::class, new MockedFactory($handler));
    unset($config);

    $exception = null;
    set_error_handler(static fn (): bool => true, E_USER_DEPRECATED);

    try {
        call($scenario);
    } catch (Throwable $caught) {
        $exception = $caught;
    } finally {
        restore_error_handler();
        $app->flush();
    }

    if ($exception === null) {
        return ['class' => 'none', 'message' => '', 'args_recorded' => false, 'leaks' => [], 'unused_responses' => $handler->count()];
    }

    $printed = '';
    $argsRecorded = false;

    for ($current = $exception; $current !== null; $current = $current->getPrevious()) {
        $printed .= print_r($current, true)
            .print_r($current->getTrace(), true)
            .$current->getTraceAsString()
            .$current;

        foreach ($current->getTrace() as $frame) {
            $argsRecorded = $argsRecorded || ($frame['args'] ?? []) !== [];
        }
    }

    $secrets = [
        'client secret' => CLIENT_SECRET,
        'access token 1' => ACCESS_TOKEN_1,
        'access token 2' => ACCESS_TOKEN_2,
        'fixed token' => FIXED_TOKEN,
        'API token' => API_TOKEN,
        'provider token' => PROVIDER_TOKEN,
        'Basic credentials' => base64_encode(USERNAME.'/token:'.API_TOKEN),
    ];

    $leaks = [];

    foreach ($secrets as $name => $secret) {
        // getTraceAsString() cuts string arguments to 15 characters, so look for a prefix as well.
        if (str_contains($printed, $secret) || str_contains($printed, substr($secret, 0, 12))) {
            $leaks[] = $name;
        }
    }

    return [
        'class' => $exception::class,
        'message' => $exception->getMessage(),
        'args_recorded' => $argsRecorded,
        'leaks' => $leaks,
        'unused_responses' => $handler->count(),
    ];
}

Sleep::fake();

$results = [];

foreach ([
    'token endpoint 401',
    'token endpoint connection failure',
    'API 401 with refresh',
    'failing token refresh',
    'API 403 with an access token',
    'API 403 with an API token',
    'API connection failure with an access token',
    'API connection failure with an API token',
    'API transport error with a response',
    'API 2xx without the expected body',
    'find() with an unmappable ticket',
    'find() with an unmappable ticket and a fixed token',
    'find() with an unmappable ticket and an API token',
    'find() with an unmappable requester',
    'list() with an unmappable ticket',
    'search() with an unmappable ticket',
    'find() with an unmappable ticket inside withTimeout()',
    'find() with an unmappable ticket inside withoutRetries()',
    'create() with invalid UTF-8 and an access token',
    'create() with invalid UTF-8 and an API token',
    'anonymous request with invalid UTF-8',
    'invalid UTF-8 in the client secret',
    'exception during the wait before a retry',
    'custom token provider inside withTimeout()',
] as $name) {
    $results[$name] = scenario($name);
}

echo json_encode(['ignore_args' => ini_get('zend.exception_ignore_args'), 'results' => $results], JSON_THROW_ON_ERROR);
