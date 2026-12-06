<?php

namespace AlexanderPoellmann\LaravelZendesk\Commands;

use AlexanderPoellmann\LaravelZendesk\Auth\AuthMethod;
use AlexanderPoellmann\LaravelZendesk\Http\ZendeskConnection;
use AlexanderPoellmann\LaravelZendesk\Zendesk;
use Illuminate\Console\Command;
use Throwable;

/**
 * php artisan zendesk:check: validates the configuration, logs in and loads the authenticated
 * user, so a missing or wrong setting shows up right after a deploy.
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

            if ($connection->authMethod() === AuthMethod::ApiToken) {
                $this->components->warn('ZENDESK_AUTH_METHOD=api_token is deprecated: Zendesk deactivates all API tokens on 2027-04-30. Switch to client_credentials with an OAuth confidential client.');
            } else {
                $connection->tokenProvider()?->token();
                $this->components->twoColumnDetail('Access token', '<fg=green>obtained</>');
            }

            $user = $zendesk->users()->me();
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
}
