<?php

namespace AlexanderPoellmann\LaravelZendesk\Http;

use AlexanderPoellmann\LaravelZendesk\Auth\AuthMethod;
use AlexanderPoellmann\LaravelZendesk\Auth\ClientCredentialsTokenProvider;
use AlexanderPoellmann\LaravelZendesk\Auth\StaticTokenProvider;
use AlexanderPoellmann\LaravelZendesk\Contracts\TokenProvider;
use AlexanderPoellmann\LaravelZendesk\Exceptions\ConfigurationException;
use AlexanderPoellmann\LaravelZendesk\Support\Deprecations;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Container\BindingResolutionException;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Encryption\StringEncrypter;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\PendingRequest;
use InvalidArgumentException;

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

    /** scheme://subdomain.hostname[:port], without a trailing slash. */
    private ?string $origin = null;

    private ?string $subdomain = null;

    private float $timeout = 30.0;

    private float $connectTimeout = 5.0;

    private ?AuthMethod $authMethod = null;

    private ?TokenProvider $tokenProvider = null;

    private ?int $maxRetryWait = null;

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

        return $this->anonymous()->withToken($this->bearerTokenProvider()->token());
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
     * What print_r() and var_dump() show: the API token redacted, the container and the config
     * repository left out. The token provider shows its own redacted __debugInfo(). Symfony's
     * dump() lists the real properties as well, so it is not covered.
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
            'tokenProvider' => $this->tokenProvider,
            'maxRetryWait' => $this->maxRetryWait,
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

        return $this->container->make(HttpFactory::class)
            ->createPendingRequest()
            ->acceptJson()
            ->asJson()
            ->withoutRedirecting()
            ->timeout($this->timeout)
            ->connectTimeout($this->connectTimeout);
    }

    private function origin(): string
    {
        if ($this->origin !== null) {
            return $this->origin;
        }

        $subdomain = $this->string('subdomain') ?? throw ConfigurationException::missingSetting('subdomain', 'ZENDESK_SUBDOMAIN');
        $scheme = strtolower($this->string('scheme') ?? 'https');
        $hostname = $this->string('hostname') ?? 'zendesk.com';

        $defaultPort = match ($scheme) {
            'https' => 443,
            'http' => 80,
            default => throw ConfigurationException::invalidScheme($scheme),
        };

        $port = (int) $this->config->get(self::CONFIG.'.port');
        $port = $port > 0 && $port !== $defaultPort ? ":{$port}" : '';

        $this->subdomain = $subdomain;
        $this->timeout = (float) ($this->config->get(self::CONFIG.'.timeout') ?? 30);
        $this->connectTimeout = (float) ($this->config->get(self::CONFIG.'.connect_timeout') ?? 5);

        return $this->origin = "{$scheme}://{$subdomain}.{$hostname}{$port}";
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
