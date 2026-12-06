<?php

namespace AlexanderPoellmann\LaravelZendesk\Commands;

use AlexanderPoellmann\LaravelZendesk\Actions\FindCurrentUser;
use AlexanderPoellmann\LaravelZendesk\Auth\ClientCredentialsTokenProvider;
use AlexanderPoellmann\LaravelZendesk\Auth\StaticTokenProvider;
use AlexanderPoellmann\LaravelZendesk\Data\UserResponse;
use AlexanderPoellmann\LaravelZendesk\Http\RequestRunner;
use AlexanderPoellmann\LaravelZendesk\Http\ZendeskConnection;
use AlexanderPoellmann\LaravelZendesk\Zendesk;
use Illuminate\Console\Command;
use Throwable;

/**
 * php artisan zendesk:check: validates the configuration, logs in and loads the authenticated
 * user, so a missing or wrong setting shows up right after a deploy.
 *
 * With client_credentials it fetches a new token, never the cached one, and loads the user with
 * that token: the cache key leaves out the client secret, so a cached token proves nothing about
 * a secret changed since. The new token is neither cached nor used for anything else.
 *
 * Prints no secret, access token, API token, client ID or username. A failure prints the
 * exception class and its message, which the package keeps free of credentials.
 */
class CheckCommand extends Command
{
    protected $signature = 'zendesk:check';

    protected $description = 'Check the Zendesk configuration and credentials: validate the settings, get a token and load the authenticated user';

    private const array LABELS = [
        'subdomain' => 'Subdomain',
        'origin' => 'Origin',
        'auth' => 'Auth method',
        'scope' => 'Scope',
        'token_lifetime' => 'Token lifetime',
        'token_cache_store' => 'Token cache store',
        'token_provider' => 'Token provider',
        'connect_timeout' => 'Connect timeout',
        'timeout' => 'Timeout',
        'max_retry_wait' => 'Max retry wait',
        'max_retry_duration' => 'Max retry duration',
    ];

    private const array SECONDS = ['token_lifetime', 'connect_timeout', 'timeout', 'max_retry_wait', 'max_retry_duration'];

    public function handle(ZendeskConnection $connection, Zendesk $zendesk): int
    {
        try {
            $summary = $connection->summary();

            $this->components->info('Zendesk configuration');

            foreach ($summary as $key => $value) {
                $this->components->twoColumnDetail(self::LABELS[$key] ?? $key, in_array($key, self::SECONDS, true) ? "{$value} s" : (string) $value);
            }

            $provider = $connection->tokenProvider();

            if ($provider instanceof ClientCredentialsTokenProvider) {
                $user = $this->meWithFreshToken($connection, $provider);
            } else {
                if ($provider === null) {
                    $this->components->warn('ZENDESK_AUTH_METHOD=api_token is deprecated: Zendesk deactivates all API tokens on 2027-04-30. Switch to client_credentials with an OAuth confidential client.');
                } else {
                    $provider->token();
                    $this->components->twoColumnDetail('Access token', ($summary['token_provider'] ?? null) === '(fixed token)'
                        ? '<fg=green>obtained</> (fixed token)'
                        : '<fg=green>obtained</> from '.$provider::class.' (may be cached)');
                }

                $user = $zendesk->users()->me();
            }
        } catch (Throwable $exception) {
            $this->components->error($exception::class.': '.$exception->getMessage());

            return self::FAILURE;
        }

        $this->components->info('Authenticated user');
        $this->components->twoColumnDetail('ID', (string) $user->id);
        $this->components->twoColumnDetail('Name', (string) $user->name);
        $this->components->twoColumnDetail('Email', (string) $user->email);
        $this->components->twoColumnDetail('Role', (string) $user->role);
        $this->newLine();
        $this->components->info('Zendesk is reachable and the credentials work.');

        return self::SUCCESS;
    }

    /**
     * Fetch a new token and load the user with it, on a copy of the connection: the cached
     * token, the provider's memory and the scoped connection stay as they are. A 401 is not
     * followed by a refresh: the fixed provider has no other token to offer.
     */
    private function meWithFreshToken(ZendeskConnection $connection, ClientCredentialsTokenProvider $provider): UserResponse
    {
        $token = $provider->fetchFresh();
        $this->components->twoColumnDetail('Access token', '<fg=green>obtained</>, fetched now (not from cache)');

        $runner = new RequestRunner($connection->withTokenProvider(new StaticTokenProvider($token)));

        return (new FindCurrentUser($runner))->execute();
    }
}
