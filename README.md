# Laravel Zendesk

[![Latest Version on Packagist](https://img.shields.io/packagist/v/alexanderpoellmann/laravel-zendesk.svg?style=flat-square)](https://packagist.org/packages/alexanderpoellmann/laravel-zendesk)
[![GitHub Tests Action Status](https://img.shields.io/github/actions/workflow/status/alexanderpoellmann/laravel-zendesk/run-tests.yml?branch=main&label=tests&style=flat-square)](https://github.com/alexanderpoellmann/laravel-zendesk/actions/workflows/run-tests.yml)
[![GitHub Code Quality Action Status](https://img.shields.io/github/actions/workflow/status/alexanderpoellmann/laravel-zendesk/code-quality.yml?branch=main&label=code%20quality&style=flat-square)](https://github.com/alexanderpoellmann/laravel-zendesk/actions/workflows/code-quality.yml)
[![Total Downloads](https://img.shields.io/packagist/dt/alexanderpoellmann/laravel-zendesk.svg?style=flat-square)](https://packagist.org/packages/alexanderpoellmann/laravel-zendesk)

A Laravel 12/13 wrapper around the Zendesk Support API client, with first-class helpers for anonymous contact-form requests and authenticated ticket management.

The package deliberately keeps **anonymous and authenticated Zendesk clients separate** so an authenticated backend call cannot leak an `Authorization` header into a later anonymous request.

## Installation

```bash
composer require alexanderpoellmann/laravel-zendesk
```

Publish the configuration when you want to customise it:

```bash
php artisan vendor:publish --tag="laravel-zendesk-config"
```

Or alternatively, add the following entry to your `config/services.php` file:

```php
return [
    'zendesk' => [
        'subdomain' => env('ZENDESK_SUBDOMAIN'),
        'username' => env('ZENDESK_USERNAME'),
        'token' => env('ZENDESK_TOKEN'),
        'auth' => env('ZENDESK_AUTH_METHOD', 'auto'),
    ],
];
```

## Configuration

For anonymous requests, only `ZENDESK_SUBDOMAIN` is required. Authenticated operations additionally need either API-token or OAuth credentials.

```dotenv
ZENDESK_SUBDOMAIN=your-subdomain

# API-token authentication
ZENDESK_AUTH_METHOD=basic
ZENDESK_USERNAME=agent@example.com
ZENDESK_TOKEN=your-api-token

# Optional HTTP settings
ZENDESK_CONNECT_TIMEOUT=5
ZENDESK_TIMEOUT=30
```

For OAuth, omit the username and set:

```dotenv
ZENDESK_AUTH_METHOD=oauth
ZENDESK_TOKEN=your-oauth-access-token
```

`ZENDESK_AUTH_METHOD=auto` is the default. It selects API-token authentication when a username is configured and OAuth otherwise.

Existing installations using `services.zendesk.subdomain`, `services.zendesk.username`, and `services.zendesk.token` continue to work as a backwards-compatible fallback. When `laravel-zendesk.auth` is unset, `services.zendesk.auth` is used, falling back to `auto`. An explicit package authentication setting takes precedence, including `auto`.

The published config is:

```php
return [
    'subdomain' => env('ZENDESK_SUBDOMAIN'),
    'username' => env('ZENDESK_USERNAME'),
    'token' => env('ZENDESK_TOKEN'),
    // Null defers to services.zendesk.auth, then automatic authentication.
    'auth' => env('ZENDESK_AUTH_METHOD'),

    'scheme' => env('ZENDESK_SCHEME', 'https'),
    'hostname' => env('ZENDESK_HOSTNAME', 'zendesk.com'),
    'port' => (int) env('ZENDESK_PORT', 443),
    'connect_timeout' => (float) env('ZENDESK_CONNECT_TIMEOUT', 5),
    'timeout' => (float) env('ZENDESK_TIMEOUT', 30),
];
```

## Anonymous contact forms

Zendesk's Requests API supports anonymous ticket creation when your Zendesk account allows it. Anonymous API requests must not send an `Authorization` header. If you also accept anonymous attachments, the Zendesk setting that requires authentication for the request/uploads APIs must be disabled.

See the Zendesk documentation for the current account settings and email-verification behaviour:

- https://developer.zendesk.com/documentation/ticketing/managing-tickets/creating-and-managing-requests/#creating-anonymous-requests
- https://developer.zendesk.com/api-reference/ticketing/tickets/ticket-requests/#create-request

A typical Livewire/Vue contact-form flow is:

```php
use AlexanderPoellmann\LaravelZendesk\Facades\Zendesk;

$uploadTokens = [];

if ($uploadedFile !== null) {
    $upload = Zendesk::uploadAnonymousAttachment(
        filePath: $uploadedFile->getRealPath(),
        mimeType: $uploadedFile->getMimeType(),
        fileName: $uploadedFile->getClientOriginalName(),
    );

    $uploadTokens[] = $upload->token;
}

$request = Zendesk::createAnonymousRequest(
    firstName: 'John',
    lastName: 'Doe',
    email: 'john@example.com',
    recipientEmailAddress: 'support@example.com',
    subject: 'Help!',
    body: 'My printer is on fire!',
    uploads: $uploadTokens,
    locale: 'de-AT',
);
```

Upload tokens are sent under `comment.uploads`, as required by Zendesk.

For advanced request fields, use the data object directly:

```php
use AlexanderPoellmann\LaravelZendesk\Data\AnonymousRequestData;
use AlexanderPoellmann\LaravelZendesk\Data\AnonymousRequesterData;

$request = Zendesk::createAnonymousRequestFromData(new AnonymousRequestData(
    requester: new AnonymousRequesterData(
        firstName: 'John',
        lastName: 'Doe',
        email: 'john@example.com',
        locale: 'de-AT',
    ),
    recipientEmailAddress: null,
    subject: 'Help!',
    body: 'Please contact me.',
    customFields: [
        ['id' => 123456789, 'value' => 'website'],
    ],
    ticketFormId: 987654321,
));
```

## Authenticated ticket management

The Tickets API is intended for agent/admin workflows.

```php
use AlexanderPoellmann\LaravelZendesk\Facades\Zendesk;
use AlexanderPoellmann\LaravelZendesk\Enums\Priorities;

$ticket = Zendesk::createTicket(
    subject: 'Customer reported an issue',
    body: 'Initial agent comment.',
    priority: Priorities::High,
    additionalAttributes: [
        'tags' => ['website', 'priority-customer'],
    ],
);

$ticket = Zendesk::findTicket($ticket->id);

$page = Zendesk::listTickets([
    'page[size]' => 25,
]);

$ticket = Zendesk::updateTicket($ticket->id, [
    'status' => 'pending',
    'comment' => [
        'body' => 'Waiting for more information.',
        'public' => false,
    ],
]);

Zendesk::deleteTicket($ticket->id);
```

Creation helpers preserve nested `additionalAttributes['comment']` options, including `public: false` for private ticket comments and `author_id`. The explicit body and any nonempty upload-token list take precedence over the corresponding additional comment fields. Other explicit payload fields, such as subject and priority, also take precedence.

The convenience helpers intentionally accept an array for ticket updates because Zendesk exposes a large and evolving ticket schema, including custom statuses and custom fields. Validate/authorise those attributes in your Filament action or application layer before passing them to the package.

For large ticket collections, use the upstream iterator instead of loading all pages yourself:

```php
foreach (Zendesk::authenticatedClient()->tickets()->iterator(['page[size]' => 100]) as $ticket) {
    // ...
}
```

### Working with one ticket

`ticket()` returns a `ZendeskTicket` for one ticket ID. Creating it sends no request.

```php
$ticket = Zendesk::ticket(123);

$loaded = $ticket->find();
$ticket->update(['status' => 'pending']);
$ticket->delete();

// Email addresses of the requester, CCs and followers.
$recipients = $ticket->recipients();
$recipients->requester_id;    // 10
$recipients->requester_email; // 'customer@example.com'
$recipients->cc_emails;       // [11 => 'colleague@example.com'], keyed by user ID
$recipients->follower_emails; // [20 => 'agent@example.com'], keyed by user ID

// Read the recipients of a ticket you already loaded, for example before
// a safe update based on its updated_at.
$recipients = $ticket->recipients($loaded);

// The newest comment with exactly this body (and, optionally, this ID).
$comment = $ticket->findComment('Here is the report.', commentId: 501);
```

`recipients()` loads the users in one request per 100 users. Each address is trimmed, validated, then lowercased. It throws a `ZendeskException` when the ticket has no requester or a recipient has no valid email address. CCs come from the ticket's `email_cc_ids` and followers from its `follower_ids`.

`findComment()` compares the plain `body` exactly, so a comment sent as `html_body` or reformatted by Zendesk may not match. It searches at most 5 pages of 100 comments, newest first, and returns `null` when none matches. Pass `maxPages` to search further. `null` only means no match was found in the searched pages.

## Users and attachments

```php
$user = Zendesk::createOrUpdateUser(
    firstName: 'John',
    lastName: 'Doe',
    email: 'john@example.com',
);

$upload = Zendesk::uploadAuthenticatedAttachment(
    filePath: storage_path('app/report.pdf'),
    mimeType: 'application/pdf',
    fileName: 'report.pdf',
);
```

`uploadAttachment()` remains an alias for an **anonymous** upload for backwards compatibility. Prefer the explicit `uploadAnonymousAttachment()` or `uploadAuthenticatedAttachment()` methods in new code.

Look up a user, or the user your credentials belong to:

```php
$agent = Zendesk::findUser(55);
$agent->isActiveAgent(); // an active, unsuspended agent or admin

$integration = Zendesk::currentUser();
```

## Dependency injection, helper, and facade

All three styles are supported:

```php
use AlexanderPoellmann\LaravelZendesk\Facades\Zendesk as ZendeskFacade;
use AlexanderPoellmann\LaravelZendesk\Zendesk;

// Dependency injection (preferred in application services)
final class SyncTicket
{
    public function __construct(private Zendesk $zendesk) {}

    public function __invoke(int $id): void
    {
        $ticket = $this->zendesk->findTicket($id);
    }
}

// Helper
$zendesk = zendesk();

// Facade
$ticket = ZendeskFacade::findTicket(123);
```

For raw upstream-client access:

```php
// Explicit clients are preferred.
$anonymousClient = zendesk()->anonymousClient();
$authenticatedClient = zendesk()->authenticatedClient();

// Backwards-compatible fluent syntax. Authentication applies to the next
// proxied client call only, preventing state from leaking into later calls.
$tickets = zendesk()->authenticate()->tickets();
```

## Errors

API/client failures are not silently converted to `null`. Package operations throw `ZendeskException` and retain the original exception as `getPrevious()`.

Malformed entries in a ticket list also raise `ZendeskException`; the package does not silently return a partial page.

```php
use AlexanderPoellmann\LaravelZendesk\Exceptions\ZendeskException;

try {
    $ticket = Zendesk::findTicket(123);
} catch (ZendeskException $exception) {
    report($exception);

    // Render an application-appropriate message or retry policy.
}
```

This is especially important for ticket creation: blindly retrying state-changing requests can create duplicate tickets. The package keeps the upstream client's conservative retry middleware and adds explicit connection/response timeouts; application-level retries should be intentional.

That retry middleware also resends a request after a connection error, which includes a response timeout. Zendesk may already have processed the first attempt, so a create or update can happen twice. Wrap such calls in `withoutRetries()` and handle an uncertain outcome in your application:

```php
use AlexanderPoellmann\LaravelZendesk\Zendesk as ZendeskClient;

try {
    $ticket = Zendesk::withoutRetries(fn (ZendeskClient $zendesk) => $zendesk->createTicket(
        subject: 'Customer reported an issue',
        body: 'Initial agent comment.',
    ));
} catch (ZendeskException $exception) {
    // The ticket may or may not exist now: check before trying again.
}
```

Make the calls through the instance the callback receives: retries are switched off only for its clients. They stay off for both clients until the callback returns or throws, so wait for any asynchronous request inside the callback.

## Replacing the client factory

Actions depend on the `ZendeskClientFactory` contract. You may replace the implementation in your own service provider, which is useful for custom transport requirements or a future upstream-client migration:

```php
use AlexanderPoellmann\LaravelZendesk\Contracts\ZendeskClientFactory;

$this->app->scoped(ZendeskClientFactory::class, CustomZendeskClientFactory::class);
```

To support `withoutRetries()`, the replacement factory must also implement `AlexanderPoellmann\LaravelZendesk\Contracts\ControlsRetries`. Otherwise `withoutRetries()` throws a `ZendeskException` before it runs the callback.

## Upstream client status

This package currently wraps `zendesk/zendesk_api_client_php` 4.x. Zendesk's PHP API-client documentation currently marks the official PHP client as unsupported/unmaintained. The wrapper isolates client construction behind a contract to reduce coupling, but consumers should still account for that upstream maintenance risk.

Upstream references:

- https://developer.zendesk.com/documentation/ticketing/api-clients/php/
- https://github.com/zendesk/zendesk_api_client_php

## Testing and quality checks

```bash
composer test
composer analyse
composer format:test
```

## Changelog

Please see [CHANGELOG](CHANGELOG.md) for recent changes.

## License

The MIT License (MIT). See [LICENSE.md](LICENSE.md).
