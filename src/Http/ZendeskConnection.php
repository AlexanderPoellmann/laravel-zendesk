<?php

namespace AlexanderPoellmann\LaravelZendesk\Http;

use AlexanderPoellmann\LaravelZendesk\Auth\AuthMethod;
use AlexanderPoellmann\LaravelZendesk\Auth\ClientCredentialsTokenProvider;
use AlexanderPoellmann\LaravelZendesk\Auth\StaticTokenProvider;
use AlexanderPoellmann\LaravelZendesk\Contracts\TokenProvider;
use AlexanderPoellmann\LaravelZendesk\Exceptions\ConfigurationException;
use AlexanderPoellmann\LaravelZendesk\Support\Deprecations;
use Closure;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Container\BindingResolutionException;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Encryption\StringEncrypter;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\PendingRequest;
use InvalidArgumentException;
use LogicException;

/**
 * Builds Zendesk API requests on Laravel's HTTP client.
 *
 * Config is read and validated on first use: anonymous requests need only the subdomain.
 * The HTTP client factory is resolved for every request, so Http::fake() applies even
 * when it is called after this connection was resolved. No request follows redirects.
 *
 * To customise requests, such as adding a header, a proxy or middleware, extend this class
 * and bind the subclass as scoped in a service provider's register() method:
 *
 *     $this->app->scoped(ZendeskConnection::class, MyConnection::class);
 *
 * Override anonymous() for every API request: authenticated() builds on it. Call the parent
 * method and change the PendingRequest it returns. The client_credentials token request does
 * not use these methods.
 */
class ZendeskConnection
{
    private const string CONFIG = 'laravel-zendesk';

    private const int DEFAULT_TOKEN_LIFETIME = 1800;

    private const string DEFAULT_SCOPE = 'read write';

    private const int DEFAULT_MAX_RETRY_WAIT = 10;

    private const int DEFAULT_MAX_RETRY_DURATION = 20;

    private const float DEFAULT_TIMEOUT = 30.0;

    private const float DEFAULT_CONNECT_TIMEOUT = 5.0;

    /** One DNS label: letters, digits and inner hyphens, at most 63 characters. */
    private const string LABEL = '[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?';

    /** scheme://subdomain.hostname[:port], without a trailing slash. */
    private ?string $origin = null;

    private ?string $subdomain = null;

    private float $timeout = 30.0;

    private float $connectTimeout = 5.0;

    private ?AuthMethod $authMethod = null;

    private ?TokenProvider $tokenProvider = null;

    private ?int $maxRetryWait = null;

    private ?int $maxRetryDuration = null;

    /** Set while a withTimeout() callback runs. */
    private ?Deadline $deadline = null;

    /** @var array{username: string, token: string}|null */
    private ?array $basicCredentials = null;

    public function __construct(
        private readonly Container $container,
        private readonly Config $config,
    ) {}

    /**
     * A JSON request to {origin}/api/v2/ without credentials that does not follow redirects.
     */
    public function anonymous(): PendingRequest
    {
        return $this->newRequest()->baseUrl($this->origin().'/api/v2/');
    }

    /**
     * A JSON request to {origin}/api/v2/ with the configured credentials that does not follow redirects.
     *
     * Built on anonymous(). With client_credentials this fetches an access token unless one is cached.
     */
    public function authenticated(): PendingRequest
    {
        $method = $this->authMethod();

        if ($method === AuthMethod::ApiToken) {
            $credentials = $this->basicCredentials();

            return $this->anonymous()->withBasicAuth($credentials['username'].'/token', $credentials['token']);
        }

        $request = $this->anonymous()->withToken($this->bearerTokenProvider()->token());

        // Getting the token may have taken time since anonymous() set the timeouts.
        return $this->deadline?->limit($request) ?? $request;
    }

    /**
     * Run the callback with a deadline $seconds from now for every request this connection
     * builds, the token request included; the previous deadline returns when it ends or throws.
     * In nested calls the earlier deadline counts.
     *
     * @internal Use `zendesk()->withTimeout()`.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $callback
     * @return TResult
     *
     * @throws InvalidArgumentException for $seconds below 0.1, INF or NAN.
     */
    public function withTimeout(float $seconds, Closure $callback): mixed
    {
        $previous = $this->deadline;
        $this->deadline = Deadline::after($seconds)->earliest($previous);

        try {
            return $callback();
        } finally {
            $this->deadline = $previous;
        }
    }

    /**
     * The deadline of the running withTimeout() callback, or null outside of one.
     *
     * @internal
     */
    public function deadline(): ?Deadline
    {
        return $this->deadline;
    }

    /**
     * The full URL of an API path relative to {origin}/api/v2/, such as "tickets/42.json".
     */
    public function apiUrl(string $path): string
    {
        return $this->origin().'/api/v2/'.ltrim($path, '/');
    }

    /**
     * The longest Retry-After, in seconds, that a retry waits for (laravel-zendesk.max_retry_wait).
     */
    public function maxRetryWait(): int
    {
        if ($this->maxRetryWait !== null) {
            return $this->maxRetryWait;
        }

        $value = $this->config->get(self::CONFIG.'.max_retry_wait');

        if ($value === null || $value === '') {
            return $this->maxRetryWait = self::DEFAULT_MAX_RETRY_WAIT;
        }

        $wait = filter_var($value, FILTER_VALIDATE_INT);

        if (! is_int($wait) || $wait < 0) {
            throw ConfigurationException::invalidMaxRetryWait(is_scalar($value) ? (string) $value : get_debug_type($value));
        }

        return $this->maxRetryWait = $wait;
    }

    /**
     * Seconds after the start of the first attempt after which no retry starts
     * (laravel-zendesk.max_retry_duration); 0 turns retries off.
     */
    public function maxRetryDuration(): int
    {
        if ($this->maxRetryDuration !== null) {
            return $this->maxRetryDuration;
        }

        $value = $this->config->get(self::CONFIG.'.max_retry_duration');

        if ($value === null || $value === '') {
            return $this->maxRetryDuration = self::DEFAULT_MAX_RETRY_DURATION;
        }

        $duration = is_int($value) || is_string($value) ? filter_var($value, FILTER_VALIDATE_INT) : false;

        if (! is_int($duration) || $duration < 0) {
            throw ConfigurationException::invalidMaxRetryDuration(is_scalar($value) ? (string) $value : get_debug_type($value));
        }

        return $this->maxRetryDuration = $duration;
    }

    /**
     * Read and validate every setting the configured auth method uses, without sending a request:
     * subdomain, scheme, hostname, port, timeouts, retry limits and the credentials. With
     * client_credentials this builds the token provider (token lifetime, cache store, encrypter);
     * with token it resolves the token provider.
     *
     * @internal For zendesk:check.
     *
     * @throws ConfigurationException
     */
    public function validate(): void
    {
        $this->origin();
        $this->maxRetryWait();
        $this->maxRetryDuration();

        if ($this->authMethod() === AuthMethod::ApiToken) {
            $this->basicCredentials();
        } else {
            $this->bearerTokenProvider();
        }
    }

    /**
     * The validated configuration without any credential: never a secret, token, API token,
     * client ID or username.
     *
     * @internal For zendesk:check.
     *
     * @return array<string, string|int|float>
     *
     * @throws ConfigurationException
     */
    public function summary(): array
    {
        $this->validate();
        $method = $this->authMethod();

        $summary = [
            'subdomain' => (string) $this->subdomain,
            'origin' => $this->origin(),
            'auth' => $method->value,
        ];

        if ($method === AuthMethod::ClientCredentials) {
            $summary['scope'] = $this->string('scope') ?? self::DEFAULT_SCOPE;
            $summary['token_lifetime'] = $this->tokenLifetime();
            $summary['token_cache_store'] = $this->string('token_cache_store') ?? '(default store)';
        }

        if ($method === AuthMethod::Token) {
            $summary['token_provider'] = $this->string('token_provider') ?? '(fixed token)';
        }

        return $summary + [
            'connect_timeout' => $this->connectTimeout,
            'timeout' => $this->timeout,
            'max_retry_wait' => $this->maxRetryWait(),
            'max_retry_duration' => $this->maxRetryDuration(),
        ];
    }

    public function authMethod(): AuthMethod
    {
        if ($this->authMethod === null) {
            $this->authMethod = AuthMethod::fromConfig($this->config->get(self::CONFIG.'.auth'));

            if ($this->authMethod === AuthMethod::ApiToken) {
                self::triggerApiTokenDeprecation();
            }
        }

        return $this->authMethod;
    }

    /**
     * The token provider for client_credentials and token; null for api_token.
     */
    public function tokenProvider(): ?TokenProvider
    {
        return $this->authMethod() === AuthMethod::ApiToken ? null : $this->bearerTokenProvider();
    }

    /**
     * A copy of this connection, of the same class and with the same settings, whose
     * authenticated requests get their Bearer token from $provider. This connection is unchanged.
     * Only for client_credentials and token: api_token sends no Bearer token.
     *
     * @internal For zendesk:check, to send users/me with a freshly fetched token.
     */
    public function withTokenProvider(TokenProvider $provider): static
    {
        if ($this->authMethod() === AuthMethod::ApiToken) {
            throw new LogicException('A token provider is not used with the api_token auth method.');
        }

        $connection = clone $this;
        $connection->tokenProvider = $provider;

        return $connection;
    }

    /**
     * What print_r() and var_dump() show: the API token redacted, the container and the config
     * repository left out. The token provider shows its own redacted __debugInfo(); one of the
     * app without that method shows only its class name, because its properties may hold a token.
     * Not covered: Symfony's dump(), which also lists the real properties.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'origin' => $this->origin,
            'subdomain' => $this->subdomain,
            'timeout' => $this->timeout,
            'connectTimeout' => $this->connectTimeout,
            'authMethod' => $this->authMethod,
            'tokenProvider' => $this->tokenProvider === null || method_exists($this->tokenProvider, '__debugInfo')
                ? $this->tokenProvider
                : get_debug_type($this->tokenProvider).' [properties left out: no __debugInfo()]',
            'maxRetryWait' => $this->maxRetryWait,
            'maxRetryDuration' => $this->maxRetryDuration,
            'basicCredentials' => $this->basicCredentials === null ? null : [
                'username' => $this->basicCredentials['username'],
                'token' => '[redacted]',
            ],
        ];
    }

    /**
     * Let every deprecation of the package trigger again, the api_token one included
     * (Deprecations::flushState()).
     *
     * @internal For tests.
     */
    public static function flushState(): void
    {
        Deprecations::flushState();
    }

    private function bearerTokenProvider(): TokenProvider
    {
        return $this->tokenProvider ??= $this->authMethod() === AuthMethod::ClientCredentials
            ? $this->makeClientCredentialsProvider()
            : $this->makeTokenProvider();
    }

    private function newRequest(): PendingRequest
    {
        $this->origin();
        $left = $this->deadline?->requestTimeout();

        return $this->container->make(HttpFactory::class)
            ->createPendingRequest()
            ->acceptJson()
            ->asJson()
            ->withoutRedirecting()
            ->timeout($left ?? $this->timeout)
            ->connectTimeout($left === null ? $this->connectTimeout : min($this->connectTimeout, $left));
    }

    private function origin(): string
    {
        if ($this->origin !== null) {
            return $this->origin;
        }

        $subdomain = $this->subdomain();
        $scheme = strtolower($this->string('scheme') ?? 'https');
        $hostname = $this->hostname();

        $defaultPort = match ($scheme) {
            'https' => 443,
            'http' => 80,
            default => throw ConfigurationException::invalidScheme($scheme),
        };

        $port = $this->port();
        $port = $port !== null && $port !== $defaultPort ? ":{$port}" : '';

        $this->timeout = $this->seconds('timeout', 'ZENDESK_TIMEOUT', self::DEFAULT_TIMEOUT);
        $this->connectTimeout = $this->seconds('connect_timeout', 'ZENDESK_CONNECT_TIMEOUT', self::DEFAULT_CONNECT_TIMEOUT);
        $this->subdomain = $subdomain;

        return $this->origin = "{$scheme}://{$subdomain}.{$hostname}{$port}";
    }

    /** Trimmed and lowercased; one DNS label. */
    private function subdomain(): string
    {
        $value = $this->string('subdomain') ?? throw ConfigurationException::missingSetting('subdomain', 'ZENDESK_SUBDOMAIN');
        $subdomain = strtolower($value);

        if (preg_match('/^'.self::LABEL.'$/D', $subdomain) === 1) {
            return $subdomain;
        }

        // "https://acme.zendesk.com/" or "acme.zendesk.com": suggest the part before the first dot.
        $candidate = explode('.', (string) preg_replace('#^[a-z][a-z0-9+.-]*://#', '', $subdomain), 2)[0];
        $suggestion = $candidate !== $subdomain && preg_match('/^'.self::LABEL.'$/D', $candidate) === 1 ? $candidate : null;

        throw ConfigurationException::invalidSubdomain($value, $suggestion);
    }

    /** A plain DNS hostname: labels separated by dots, no scheme, port, path or whitespace. */
    private function hostname(): string
    {
        $hostname = $this->string('hostname') ?? 'zendesk.com';

        if (strlen($hostname) > 253 || preg_match('/^'.self::LABEL.'(?:\.'.self::LABEL.')*$/Di', $hostname) !== 1) {
            throw ConfigurationException::invalidHostname($hostname);
        }

        return $hostname;
    }

    /** Null, or a whole number from 1 to 65535. */
    private function port(): ?int
    {
        $value = $this->config->get(self::CONFIG.'.port');

        if (is_string($value)) {
            $value = trim($value);
        }

        if ($value === null || $value === '') {
            return null;
        }

        $port = is_int($value) || is_string($value)
            ? filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]])
            : false;

        if (! is_int($port)) {
            throw ConfigurationException::invalidPort(is_scalar($value) ? (string) $value : get_debug_type($value));
        }

        return $port;
    }

    /**
     * A timeout in seconds, greater than 0. Never cast silently: Guzzle reads 0 as "no timeout".
     */
    private function seconds(string $key, string $env, float $default): float
    {
        $value = $this->config->get(self::CONFIG.'.'.$key);

        if (is_string($value)) {
            $value = trim($value);
        }

        if ($value === null || $value === '') {
            return $default;
        }

        $seconds = is_int($value) || is_float($value) || (is_string($value) && is_numeric($value)) ? (float) $value : null;

        if ($seconds === null || ! is_finite($seconds) || $seconds <= 0) {
            throw ConfigurationException::invalidTimeout($key, $env, is_string($value) || is_int($value) || is_float($value) ? (string) $value : get_debug_type($value));
        }

        return $seconds;
    }

    /** @return array{username: string, token: string} */
    private function basicCredentials(): array
    {
        return $this->basicCredentials ??= [
            'username' => $this->string('username') ?? throw ConfigurationException::missingSetting('username', 'ZENDESK_USERNAME'),
            'token' => $this->string('token') ?? throw ConfigurationException::missingSetting('token', 'ZENDESK_TOKEN'),
        ];
    }

    private function makeClientCredentialsProvider(): ClientCredentialsTokenProvider
    {
        $origin = $this->origin();
        $clientId = $this->string('client_id') ?? throw ConfigurationException::missingSetting('client_id', 'ZENDESK_CLIENT_ID');
        $clientSecret = $this->string('client_secret') ?? throw ConfigurationException::missingSetting('client_secret', 'ZENDESK_CLIENT_SECRET');
        $scope = $this->string('scope') ?? self::DEFAULT_SCOPE;
        self::assertUtf8('client_id', 'ZENDESK_CLIENT_ID', $clientId);
        self::assertUtf8('client_secret', 'ZENDESK_CLIENT_SECRET', $clientSecret);
        self::assertUtf8('scope', 'ZENDESK_SCOPE', $scope);
        $lifetime = $this->tokenLifetime();

        return new ClientCredentialsTokenProvider(
            request: fn (): PendingRequest => $this->newRequest(),
            cache: $this->tokenCache(),
            encrypter: $this->container->make(StringEncrypter::class),
            tokenUrl: $origin.'/oauth/tokens',
            subdomain: (string) $this->subdomain,
            clientId: $clientId,
            clientSecret: $clientSecret,
            scope: $scope,
            lifetime: $lifetime,
            maxRetryWait: $this->maxRetryWait(),
            maxRetryDuration: $this->maxRetryDuration(),
            deadline: fn (): ?Deadline => $this->deadline,
        );
    }

    private function makeTokenProvider(): TokenProvider
    {
        $class = $this->string('token_provider');

        if ($class === null) {
            return new StaticTokenProvider(
                $this->string('token') ?? throw ConfigurationException::missingSetting('token', 'ZENDESK_TOKEN', 'laravel-zendesk.token_provider'),
            );
        }

        try {
            $provider = $this->container->make($class);
        } catch (BindingResolutionException $exception) {
            throw ConfigurationException::invalidTokenProvider($class, $exception);
        }

        if (! $provider instanceof TokenProvider) {
            throw ConfigurationException::invalidTokenProvider($class);
        }

        return $provider;
    }

    private function tokenCache(): CacheRepository
    {
        $store = $this->string('token_cache_store');

        try {
            return $this->container->make(CacheFactory::class)->store($store);
        } catch (InvalidArgumentException $exception) {
            throw ConfigurationException::invalidTokenCacheStore((string) $store, $exception);
        }
    }

    private function tokenLifetime(): int
    {
        $value = $this->config->get(self::CONFIG.'.token_lifetime');

        if ($value === null || $value === '') {
            return self::DEFAULT_TOKEN_LIFETIME;
        }

        $lifetime = filter_var($value, FILTER_VALIDATE_INT);

        if (! is_int($lifetime)
            || $lifetime < ClientCredentialsTokenProvider::MIN_LIFETIME
            || $lifetime > ClientCredentialsTokenProvider::MAX_LIFETIME) {
            throw ConfigurationException::invalidTokenLifetime(
                is_scalar($value) ? (string) $value : get_debug_type($value),
                ClientCredentialsTokenProvider::MIN_LIFETIME,
                ClientCredentialsTokenProvider::MAX_LIFETIME,
            );
        }

        return $lifetime;
    }

    /**
     * For the values in the JSON body of the token request, which could not be encoded otherwise.
     * The exception names the setting, never its value.
     */
    private static function assertUtf8(string $key, string $env, #[\SensitiveParameter] string $value): void
    {
        if (preg_match('//u', $value) !== 1) {
            throw ConfigurationException::invalidEncoding($key, $env);
        }
    }

    private function string(string $key): ?string
    {
        $value = $this->config->get(self::CONFIG.'.'.$key);

        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }

    /** One E_USER_DEPRECATED per process, however many connections use api_token. */
    private static function triggerApiTokenDeprecation(): void
    {
        Deprecations::triggerOnce(
            self::class.'::api_token',
            'Zendesk API token authentication (ZENDESK_AUTH_METHOD=api_token) is deprecated: Zendesk deactivates all API tokens on 2027-04-30. '
            .'Switch to [client_credentials] with an OAuth confidential client (ZENDESK_CLIENT_ID, ZENDESK_CLIENT_SECRET).',
        );
    }
}
