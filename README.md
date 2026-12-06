# Laravel Zendesk

[![Latest Version on Packagist](https://img.shields.io/packagist/v/alexanderpoellmann/laravel-zendesk.svg?style=flat-square)](https://packagist.org/packages/alexanderpoellmann/laravel-zendesk)
[![GitHub Tests Action Status](https://img.shields.io/github/actions/workflow/status/alexanderpoellmann/laravel-zendesk/run-tests.yml?branch=main&label=tests&style=flat-square)](https://github.com/alexanderpoellmann/laravel-zendesk/actions/workflows/run-tests.yml)
[![GitHub Code Quality Action Status](https://img.shields.io/github/actions/workflow/status/alexanderpoellmann/laravel-zendesk/code-quality.yml?branch=main&label=code%20quality&style=flat-square)](https://github.com/alexanderpoellmann/laravel-zendesk/actions/workflows/code-quality.yml)
[![Total Downloads](https://img.shields.io/packagist/dt/alexanderpoellmann/laravel-zendesk.svg?style=flat-square)](https://packagist.org/packages/alexanderpoellmann/laravel-zendesk)

A Laravel package for the [Zendesk Support API][zd-tickets], built on Laravel's own HTTP client.

- [Introduction and requirements](#introduction-and-requirements)
- [Installation and configuration](#installation-and-configuration)
- [Authentication](#authentication)
- [Usage](#usage)
- [Errors](#errors)
- [Retries](#retries)
- [Testing your app](#testing-your-app)
- [Customising](#customising)
- [Deprecations](#deprecations)

Upgrading from 0.2? Read [UPGRADING.md](https://github.com/AlexanderPoellmann/laravel-zendesk/blob/main/UPGRADING.md) first.

## Introduction and requirements

- PHP 8.4 or later
- Laravel 12.28 or later, or Laravel 13

The package covers the parts of the Zendesk Support API that a typical Laravel application needs:

- tickets: create, find, list, update, delete, add comments, and safe updates that fail instead of overwriting someone else's change;
- users: create or update, find, and the user the credentials belong to;
- anonymous requests, as a public contact form sends them;
- attachment uploads, with or without credentials;
- a raw, preconfigured HTTP request for every endpoint the package does not cover.

It logs in with an OAuth confidential client (the `client_credentials` grant) by default, caches the access token encrypted, retries reads but never writes, and turns every failure into a typed exception.

Since 0.3 the package no longer depends on Zendesk's unmaintained PHP client (`zendesk/zendesk_api_client_php`). Every request goes through Laravel's `Http` client, so `Http::fake()`, `Http::preventStrayRequests()` and `Http::globalOptions()` work as they do for the rest of your app.

## Installation and configuration

```bash
composer require alexanderpoellmann/laravel-zendesk
```

Laravel discovers the service provider and the `Zendesk` facade. Configure the package in `.env`; publish the config file only if you want to change more than the environment variables allow:

```bash
php artisan vendor:publish --tag="zendesk-config"
```

| Config key | Environment variable | Default | Meaning |
|---|---|---|---|
| `subdomain` | `ZENDESK_SUBDOMAIN` | none (required) | Your Zendesk subdomain: `acme` for `acme.zendesk.com`. Anonymous requests and uploads need nothing else. |
| `auth` | `ZENDESK_AUTH_METHOD` | `client_credentials` | How authenticated requests log in: `client_credentials`, `token` or `api_token` (deprecated). See [Authentication](#authentication). |
| `username` | `ZENDESK_USERNAME` | `null` | `api_token` only: the agent's email address. |
| `token` | `ZENDESK_TOKEN` | `null` | `token`: a fixed OAuth access token. `api_token`: the API token. |
| `client_id` | `ZENDESK_CLIENT_ID` | `null` | `client_credentials`: the OAuth client's identifier. |
| `client_secret` | `ZENDESK_CLIENT_SECRET` | `null` | `client_credentials`: the OAuth client's secret. |
| `scope` | `ZENDESK_SCOPE` | `read write` | `client_credentials`: the space-separated scopes requested for each token. |
| `token_lifetime` | `ZENDESK_TOKEN_LIFETIME` | `1800` | `client_credentials`: the requested token lifetime in seconds, 300 to 172800. |
| `token_cache_store` | `ZENDESK_TOKEN_CACHE_STORE` | `null` | `client_credentials`: the cache store for access tokens; `null` uses the default store. |
| `token_provider` | none (config file only) | `null` | `token`: a container-resolvable class implementing `TokenProvider`, used instead of the fixed token. |
| `scheme` | `ZENDESK_SCHEME` | `https` | `https` or `http`. |
| `hostname` | `ZENDESK_HOSTNAME` | `zendesk.com` | The host after the subdomain. |
| `port` | `ZENDESK_PORT` | `null` | `null` uses the scheme's port: 443 for `https`, 80 for `http`. |
| `connect_timeout` | `ZENDESK_CONNECT_TIMEOUT` | `5` | Seconds to wait for a connection. |
| `timeout` | `ZENDESK_TIMEOUT` | `30` | Seconds to wait for a whole response. |
| `max_retry_wait` | `ZENDESK_MAX_RETRY_WAIT` | `10` | The longest `Retry-After`, in seconds, that a retried read or token request waits for. A longer one ends the retries at once. |

The configuration is read and validated on first use, so a missing or invalid value throws a `ConfigurationException` from the first Zendesk call, not when the app boots.

## Authentication

Anonymous operations (`requests()->createAnonymous()`, `uploads()->createAnonymous()` and `anonymousHttp()`) never send credentials. Everything else logs in with the method in `ZENDESK_AUTH_METHOD`.

### `client_credentials` (default)

The package fetches OAuth access tokens itself with the [`client_credentials` grant][zd-grant], which Zendesk allows only for confidential clients.

1. **Use a dedicated admin account.** Client-credentials tokens [act on behalf of the admin who created the OAuth client][zd-oauth-client], and API requests made with them fail once that admin loses the required access, for example when the account is downgraded or deleted. Create the client while signed in as an admin account that exists only for this integration, not as a person who may leave.
2. In Admin Center, go to **Apps and integrations > APIs > OAuth clients**, click **Add OAuth client**, and set **Client kind** to **Confidential** ([Zendesk guide][zd-oauth-client]). Copy the **Identifier** and the **Secret**; Zendesk shows the secret in full only once.
3. Choose the scopes. [Zendesk scopes][zd-scope] are `read`, `write` or resource scopes such as `tickets:read`, separated by spaces. The package requests `read write` unless you set `ZENDESK_SCOPE`; grant no more than your app uses, for example:

```dotenv
ZENDESK_SUBDOMAIN=acme
ZENDESK_CLIENT_ID=my-laravel-app
ZENDESK_CLIENT_SECRET=...
ZENDESK_SCOPE="tickets:read tickets:write users:read"
```

**Token caching.** A token is fetched on the first authenticated request and cached, encrypted with your app's encrypter (so with `APP_KEY`), until 60 seconds before it expires. Zendesk accepts a requested lifetime of [300 to 172,800 seconds][zd-token-request]; the package asks for `ZENDESK_TOKEN_LIFETIME` (1800 by default) and uses the `expires_in` Zendesk returns. The token is stored in `ZENDESK_TOKEN_CACHE_STORE`, or the default cache store, under `laravel-zendesk:access-token:` followed by a SHA-256 hash of subdomain, client ID and scope, so changing any of them never reuses an old token. A cached token that cannot be decrypted, for example after rotating `APP_KEY`, is dropped and replaced. There is no lock: workers that find no token at the same time each fetch one, which Zendesk allows.

This grant [returns no refresh token][zd-grant]: an expired token is simply replaced by a new one.

**After a 401.** When Zendesk rejects a token with 401, the package drops the cached token, fetches a new one and, if it differs from the rejected one, sends the request once more. This happens once per call, for reads and writes alike, because Zendesk processed nothing. A second 401 throws an `AuthenticationException`.

### `token`: a fixed token or your own provider

```dotenv
ZENDESK_AUTH_METHOD=token
ZENDESK_TOKEN=your-oauth-access-token
```

To supply tokens some other way, for example from your own OAuth flow, publish the config file and set `token_provider` to a class implementing `AlexanderPoellmann\LaravelZendesk\Contracts\TokenProvider`. The container resolves it, so it can take constructor dependencies:

```php
use AlexanderPoellmann\LaravelZendesk\Contracts\TokenProvider;

class VaultTokenProvider implements TokenProvider
{
    public function __construct(private Vault $vault) {}

    /** A usable access token, fetching a new one if needed. */
    public function token(): string
    {
        return $this->vault->get('zendesk-token');
    }

    /** Called after a 401: drop the stored token, so token() fetches a new one. */
    public function forget(): void
    {
        $this->vault->refresh('zendesk-token');
    }
}
```

After a 401 the request is sent once more only if `token()` then returns a different token. A fixed `ZENDESK_TOKEN` never changes, so a 401 throws at once.

### `api_token` (deprecated)

```dotenv
ZENDESK_AUTH_METHOD=api_token
ZENDESK_USERNAME=agent@example.com
ZENDESK_TOKEN=your-api-token
```

Sends the agent's email address and an API token as Basic auth, and triggers one `E_USER_DEPRECATED` per process. Zendesk [stopped issuing new API tokens on 2026-10-27 and deactivates all of them on 2027-04-30][zd-api-token-removal] (see also Zendesk's [migration guide][zd-migration]). Switch to `client_credentials` before then.

## Usage

Resolve the package with the `zendesk()` helper, the `Zendesk` facade or by injecting `AlexanderPoellmann\LaravelZendesk\Zendesk`; never construct it yourself. The container binds it as scoped, so Octane and queue workers get a fresh instance per request or job.

```php
use AlexanderPoellmann\LaravelZendesk\Facades\Zendesk;

zendesk()->tickets()->find(42);
Zendesk::tickets()->find(42);
```

| Resource | Methods |
|---|---|
| `tickets()` | `create(TicketData)`, `find(id, query)`, `list(query)`, `update(id, attributes, ifUnmodifiedSince:)`, `addComment(id, CommentData, ifUnmodifiedSince:)`, `delete(id)` |
| `ticket($id)` | `find(query)`, `update(attributes, ifUnmodifiedSince:)`, `addComment(CommentData, ifUnmodifiedSince:)`, `delete()`, `recipients()`, `findComment(body)` |
| `users()` | `createOrUpdate(UserData)`, `find(id)`, `me()` |
| `requests()` | `createAnonymous(AnonymousRequestData)` |
| `uploads()` | `create(AttachmentData)`, `createAnonymous(AttachmentData)` |
| `http()`, `anonymousHttp()` | a raw `PendingRequest` for any other endpoint |

IDs below 1 and other invalid input throw an `InvalidArgumentException` before anything is sent. Response objects (`TicketResponse`, `UserResponse`, …) are [spatie/laravel-data](https://github.com/spatie/laravel-data) objects; a field Zendesk did not send is `null`, or `[]` for array fields such as `tags`, and `raw()` returns the whole payload, including fields the class has no property for.

### Tickets

```php
use AlexanderPoellmann\LaravelZendesk\Data\TicketData;
use AlexanderPoellmann\LaravelZendesk\Data\TicketRequesterData;
use AlexanderPoellmann\LaravelZendesk\Enums\Priority;

$ticket = zendesk()->tickets()->create(new TicketData(
    subject: 'Order 1001 arrived damaged',
    body: 'The box was crushed.',
    priority: Priority::High,
    requester: new TicketRequesterData(email: 'jane@example.com', firstName: 'Jane', lastName: 'Doe'),
    tags: ['webshop', 'damaged'],
    customFields: [['id' => 360000000001, 'value' => '1001']],
    externalId: 'order-1001',
    ticketFormId: 360000000002,
    brandId: 360000000003,
    groupId: 360000000004,
    assigneeId: 360000000005,
    type: 'incident',
    uploads: [$uploadToken],
    additionalAttributes: ['due_at' => '2026-12-24T12:00:00Z'],
));

$ticket->id;     // 42
$ticket->status; // "new"
```

`TicketData` builds the [ticket object][zd-ticket-json]. The named fields are `requester` or `requesterId` (not both), `tags` (replaces the tags Zendesk would set), `customFields`, `externalId`, `ticketFormId`, `brandId`, `groupId`, `assigneeId` and `type` (`problem`, `incident`, `question` or `task`). Use `additionalAttributes` for any other ticket attribute. A named field that is set wins over the same key in `additionalAttributes`; a named field that is `null` or empty is left out, so the key from `additionalAttributes` is sent as given. The same holds for `priority`, which is left out unless given, so Zendesk's default applies. `body` and `uploads` always win over a `comment` in `additionalAttributes`, whose other keys (such as `public`) are kept. Without `requester` or `requesterId`, Zendesk makes the authenticated user the requester.

`find()` and `list()` take query parameters; `include` and `sideload` take lists of names:

```php
zendesk()->tickets()->find(42, ['include' => ['users', 'groups']]);
$page = zendesk()->tickets()->list(['page[size]' => 100, 'sort' => '-updated_at']);
$page->tickets; // list<TicketResponse>
$page->meta;    // ['has_more' => true, 'after_cursor' => '…', …]
```

### One ticket: `ticket($id)`

`ticket($id)` returns a `ZendeskTicket`; creating it sends no request.

```php
$ticket = zendesk()->ticket(42);

$ticket->find();
$ticket->update(['status' => 'pending', 'tags' => ['waiting']]);
$ticket->delete();

// The email addresses of the requester, CCs and followers: trimmed, validated, lowercased.
$recipients = $ticket->recipients();
$recipients->requester_email; // "jane@example.com"
$recipients->cc_emails;       // [7 => "cc@example.com"], keyed by user ID

// The newest comment with exactly this plain body, optionally also with this ID.
$comment = $ticket->findComment('Thanks, the replacement is on its way.', commentId: 99, maxPages: 5);

$ticket->addComment(new CommentData(body: 'We have sent a replacement.'));
```

`recipients()` loads the ticket first; pass a `TicketResponse` you already have to read the recipients of exactly that version: `$ticket->recipients($loaded)`. `findComment()` reads up to `maxPages` pages of 100 comments, newest first, with [cursor pagination][zd-pagination]; `null` means no match in those pages. A comment sent as `html_body` or reformatted by Zendesk may not match the plain `body`.

### Comments and safe updates

`CommentData` is the comment Zendesk adds to the ticket ([comment format][zd-comments]):

```php
use AlexanderPoellmann\LaravelZendesk\Data\CommentData;

new CommentData(body: 'Visible to the requester.');                    // public comment, Markdown allowed
new CommentData(htmlBody: '<p>Formatted <strong>reply</strong></p>');  // html_body
new CommentData(body: 'Checked with the warehouse.', public: false);   // internal note
new CommentData(body: 'Photos attached.', uploads: [$uploadToken], authorId: 7);
```

Give exactly one of `body` and `htmlBody`. `public` is always sent: Zendesk otherwise [keeps the visibility of the ticket's first comment][zd-comments], so a ticket created with an internal note would get another internal note. Upload tokens come from `uploads()->create()` or `uploads()->createAnonymous()`. Without `authorId`, Zendesk uses the authenticated user.

**Safe updates.** Pass the `updated_at` of the ticket as you loaded it as `ifUnmodifiedSince:` to `update()` or `addComment()`. The package then sends [`safe_update` and `updated_stamp`][zd-safe-update], and Zendesk refuses the change with a 409 `UpdateConflict` if the ticket changed since. A string is sent as given; a `DateTimeInterface` is converted to UTC and formatted like `updated_at`.

```php
use AlexanderPoellmann\LaravelZendesk\Exceptions\ConflictException;

$ticket = zendesk()->ticket(42);
$loaded = $ticket->find();

try {
    $ticket->update(['status' => 'solved'], ifUnmodifiedSince: $loaded->updated_at);
} catch (ConflictException $e) {
    if ($e->errorCode() !== 'UpdateConflict') {
        throw $e;
    }

    // Someone else changed the ticket: reload it, check your change still applies, and retry once.
    $loaded = $ticket->find();

    if ($loaded->status !== 'closed') {
        $ticket->update(['status' => 'solved'], ifUnmodifiedSince: $loaded->updated_at);
    }
}
```

A 409 can also happen without `ifUnmodifiedSince:`: Zendesk [locks tickets optimistically on every endpoint that saves them][zd-safe-update], so two updates of the same ticket at the same moment can conflict. Treat any `ConflictException` on a ticket as "reload and try again".

### Users

```php
use AlexanderPoellmann\LaravelZendesk\Data\UserData;
use AlexanderPoellmann\LaravelZendesk\Enums\UserRole;

$user = zendesk()->users()->createOrUpdate(new UserData(
    firstName: 'Jane',
    lastName: 'Doe',
    email: 'jane@example.com',
    phone: '+43 1 234567',
    role: UserRole::EndUser,
));

zendesk()->users()->find(7);
zendesk()->users()->me()->isActiveAgent(); // the user the credentials act as
```

`createOrUpdate()` uses Zendesk's [create or update endpoint][zd-users-cou]: when a user with this email address exists, it **overwrites that user's name** and, if you pass one, the role. The role is sent only when given; a new user without one becomes an end user.

### Contact forms: requester on an authenticated ticket

For a contact form, prefer a `TicketRequesterData` on an authenticated ticket over `users()->createOrUpdate()`. Zendesk [uses the user with that email address and makes no updates to existing users][zd-new-requester]; only when no such user exists does it create one, and that is the only case that needs a name. So a visitor cannot rename an existing customer, or an agent, by typing their email address into your form.

```php
zendesk()->tickets()->create(new TicketData(
    subject: $request->string('subject')->toString(),
    body: $request->string('message')->toString(),
    requester: new TicketRequesterData(
        email: $request->string('email')->toString(),
        firstName: $request->string('first_name')->toString(),
        lastName: $request->string('last_name')->toString(),
    ),
));
```

`$request->string()` turns a missing field into an empty string instead of `null`, which the `string` parameters would reject with a `TypeError`; validate the input first in a real form. `TicketRequesterData` takes `email` (required), `firstName`, `lastName` or `name`, and `localeId`. Without any name, the `name` key is left out and Zendesk cannot create a new user.

### Anonymous requests

An anonymous request creates a ticket without credentials, as the end user, through the [Requests API][zd-create-request]:

```php
use AlexanderPoellmann\LaravelZendesk\Data\AnonymousRequestData;
use AlexanderPoellmann\LaravelZendesk\Data\AnonymousRequesterData;

$request = zendesk()->requests()->createAnonymous(new AnonymousRequestData(
    requester: new AnonymousRequesterData(firstName: 'Jane', lastName: 'Doe', email: 'jane@example.com', locale: 'de'),
    recipientEmailAddress: 'support@acme.com', // null leaves it out
    subject: 'Question about my order',
    body: 'When will order 1001 ship?',
    customFields: [['id' => 360000000001, 'value' => '1001']],
    ticketFormId: 360000000002,
    type: 'question',
));
```

- Zendesk accepts them only when the account allows it: in Admin Center the option **Require authentication for request and uploads APIs** must [not be selected][zd-anon].
- Since March 2026 Zendesk [creates a suspended ticket for every anonymous request and emails the requester a verification link][zd-anon-verify]; the ticket appears only after the requester verifies the address (or an agent recovers it). Admins can opt out with the **Verify anonymous requests** setting. Always send an email address.
- If Zendesk answers with 2xx but without a `request` object, as it can for a suspended request, the package throws an `UnexpectedResponseException` with the response body. The request was most likely created: **do not send it again**.

For a contact form, an [authenticated ticket with a requester](#contact-forms-requester-on-an-authenticated-ticket) avoids both the account setting and the suspension.

### Name format

`UserData`, `AnonymousRequesterData` and `TicketRequesterData` build the name Zendesk stores from `firstName` and `lastName` as **"Last, First"**: Zendesk's first-name and last-name placeholders [split a name by its format][zd-placeholders], and with the comma, "van der Linde, Dutch" gives the last name "van der Linde" instead of "Linde". When one part is empty, the other is sent alone, without a comma. To send a name as it is, pass `name:`; it wins over `firstName` and `lastName`:

```php
new UserData(name: 'Jane Doe', email: 'jane@example.com');
new AnonymousRequesterData(name: '山田 太郎', email: 'taro@example.jp');
```

### Uploads

```php
use AlexanderPoellmann\LaravelZendesk\Data\AttachmentData;

$upload = zendesk()->uploads()->createAnonymous(new AttachmentData(
    filePath: $file->getRealPath(),
    mimeType: 'image/jpeg',
    fileName: 'damage.jpg',
));

$upload->token; // pass it in TicketData::$uploads, AnonymousRequestData::$uploads or CommentData::$uploads
```

[Uploads][zd-uploads] go to `POST /api/v2/uploads.json`. `createAnonymous()` sends no credentials (subject to the same account setting as anonymous requests); `create()` uses the configured ones. The whole file is read into memory first.

### Other endpoints: `http()` and `anonymousHttp()`

```php
$response = zendesk()->http()->get('tickets/42/tags.json')->throw();
$tags = $response->json('tags');

zendesk()->anonymousHttp()->get('help_center/articles.json');
```

Both return a Laravel `PendingRequest` with the base URL `{scheme}://{subdomain}.{hostname}[:{port}]/api/v2/`, JSON headers, the configured timeouts and no redirects. `http()` adds the credentials (with `client_credentials` this may fetch a token). The package adds nothing else here: no retries, no token refresh after a 401 and no exception mapping, so check the response yourself.

## Errors

Every failure of a Zendesk call is a `ZendeskException` (a `RuntimeException`); invalid arguments throw `InvalidArgumentException` before anything is sent.

```
ZendeskException
├── ConfigurationException         missing or invalid configuration
├── ConnectionException            no response: DNS, connect, TLS, timeout; see outcomeUnknown()
├── UnexpectedResponseException    2xx, but not the body the operation needs
└── ApiException                   any other non-2xx status
    ├── AuthenticationException    401, 403; any rejection of the OAuth client by the token endpoint
    ├── NotFoundException          404
    ├── ConflictException          409
    ├── UnprocessableException     400, 422 (such as RecordInvalid; see details())
    ├── RateLimitedException       429
    └── ServerException            5xx
```

`ApiException` has `status()`, `errorCode()` (such as `RecordInvalid` or `UpdateConflict`), `details()`, `requestId()` (the `X-Zendesk-Request-Id` for Zendesk support), `retryAfter()` and `responseBody()`.

**`outcomeUnknown()`.** A `ConnectionException` says whether Zendesk may have received the request. It is `false` only when the request certainly was not sent: the host could not be resolved, or no connection could be made. After a timeout it is `true`: a create may have happened, so check before you send a write again.

**`retryAfter()`.** The seconds from Zendesk's [`Retry-After` header][zd-rate-limits], if any. In a queued job, release the job instead of retrying at once:

```php
use AlexanderPoellmann\LaravelZendesk\Exceptions\ConnectionException;
use AlexanderPoellmann\LaravelZendesk\Exceptions\RateLimitedException;
use AlexanderPoellmann\LaravelZendesk\Exceptions\ServerException;

public function handle(): void
{
    try {
        zendesk()->ticket($this->ticketId)->update(['status' => 'solved']);
    } catch (RateLimitedException|ServerException $e) {
        $this->release($e->retryAfter() ?? 30);
    } catch (ConnectionException $e) {
        $this->release(30);
    }
}
```

**`context()`.** Every package exception has `context()`, which Laravel adds to the log entry when the exception is reported: operation, method, URL and, where known, status, error code, request ID and `Retry-After`. Use it in your own log calls as well: `Log::warning('Zendesk update failed', $e->context())`.

**Messages.** A message names the operation, the HTTP method and the full URL, and for API errors the response body, cut to 2 KB (`responseBody()` keeps it whole). Credentials (tokens, the client secret, Basic auth) are never part of a message or of `context()`, and token endpoint errors never include a body. The body Zendesk returns can, however, contain personal data such as names and email addresses, so treat messages and logs accordingly. The `client_credentials` token request (the client secret in its body, the access token in its response) goes through Laravel's HTTP client and its events like any other request, so request watchers such as Telescope record it unless you filter it.

## Retries

- **Reads** (`GET` and `HEAD`) are retried after a connection failure or a 408, 429 or 5xx response, with at most 3 attempts in all. A `Retry-After` up to `max_retry_wait` seconds (10 by default) is honoured; a longer one ends the retries at once. Without it, the waits are about 0.2 and 0.6 seconds. The `client_credentials` token request is retried the same way.
- **Writes** (create, update, comment, delete, upload, anonymous request) are sent once. After a lost response Zendesk may already have processed them.
- **After a 401**, the token is replaced and the request is sent once more if the token changed (see [After a 401](#client_credentials-default)). This is not a retry: it also happens for writes and inside `withoutRetries()`.

`withoutRetries()` switches read retries off for everything inside the callback, for example when a read must fail fast:

```php
use AlexanderPoellmann\LaravelZendesk\Zendesk;

$ticket = zendesk()->withoutRetries(fn (Zendesk $zendesk) => $zendesk->tickets()->find(42));
```

Because writes are never resent automatically, a queued job that creates tickets can still create a duplicate: when the response is lost (`ConnectionException` with `outcomeUnknown()` true) and the job is retried, Zendesk may already have created the first ticket. Zendesk does not reject a second ticket with the same external ID ([external IDs don't have to be unique][zd-list-tickets]), so an `externalId` alone does not prevent the duplicate. After such a failure, look the ticket up before you create it again, or do not retry after an unknown outcome:

```php
use AlexanderPoellmann\LaravelZendesk\Data\TicketData;
use AlexanderPoellmann\LaravelZendesk\Exceptions\ConnectionException;

$ticket = new TicketData(subject: 'Order 1001', body: '...', externalId: 'order-1001');

try {
    zendesk()->tickets()->create($ticket);
} catch (ConnectionException $e) {
    if (! $e->outcomeUnknown()) {
        throw $e; // certainly not sent: safe to retry
    }

    if (zendesk()->tickets()->list(['external_id' => 'order-1001'])->tickets === []) {
        zendesk()->tickets()->create($ticket);
    }
}
```

## Testing your app

Fake both the API and, with `client_credentials`, the token endpoint, and block every request you did not fake:

```php
use AlexanderPoellmann\LaravelZendesk\Data\TicketData;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

beforeEach(function () {
    config([
        'laravel-zendesk.subdomain' => 'acme',
        'laravel-zendesk.client_id' => 'test-client',
        'laravel-zendesk.client_secret' => 'test-secret',
    ]);

    Http::preventStrayRequests();
    Sleep::fake(); // a failed read is retried after a short wait
});

it('creates a Zendesk ticket', function () {
    Http::fake([
        '*/oauth/tokens' => Http::response(['access_token' => 'test-token', 'token_type' => 'bearer', 'expires_in' => 1800]),
        '*/api/v2/*' => Http::response(['ticket' => ['id' => 42, 'status' => 'new']], 201),
    ]);

    $ticket = zendesk()->tickets()->create(new TicketData(subject: 'Help', body: 'Please call me back.'));

    expect($ticket->id)->toBe(42);
    Http::assertSent(fn (Request $request) => $request->url() === 'https://acme.zendesk.com/api/v2/tickets.json'
        && $request['ticket']['subject'] === 'Help');
});
```

With `client_credentials` the faked token is cached in your cache store, so tests need a store that works without setup: Laravel's default `phpunit.xml` sets `CACHE_STORE=array`. To skip the token request entirely, run your tests with a fixed token instead: set `ZENDESK_AUTH_METHOD=token` and `ZENDESK_TOKEN=test-token` in `phpunit.xml`, and fake only `*/api/v2/*`.

`Sleep::fake()` matters only where a read may be retried: a faked 429, 5xx or connection failure would otherwise wait for real.

## Customising

To change every API request, for example to add a header or middleware, extend `ZendeskConnection` and bind your class as scoped in a service provider's `register()` method:

```php
use AlexanderPoellmann\LaravelZendesk\Http\ZendeskConnection;
use Illuminate\Http\Client\PendingRequest;

class AcmeZendeskConnection extends ZendeskConnection
{
    public function anonymous(): PendingRequest
    {
        return parent::anonymous()->withHeaders(['X-Acme-Source' => 'webshop']);
    }
}

// AppServiceProvider::register()
$this->app->scoped(ZendeskConnection::class, AcmeZendeskConnection::class);
```

Override `anonymous()`: `authenticated()` builds on it. The `client_credentials` token request does not use these methods, so it cannot be customised this way. For settings that must apply to every request, the token request included, such as a proxy or custom CA certificates, use Laravel's `Http::globalOptions()` in a service provider's `boot()` method:

```php
Http::globalOptions(['proxy' => 'http://proxy.internal:3128']);
```

## Deprecations

The deprecated API keeps working until 1.0 and triggers at most one `E_USER_DEPRECATED` per process for each name. The enum aliases trigger theirs only when the old name is loaded first, before the new one.

| Deprecated | Replacement | Removed |
|---|---|---|
| `createTicket(...)`, `createTicketFromData($data)` | `tickets()->create(new TicketData(...))` | 1.0 |
| `findTicket($id, $query)` | `tickets()->find($id, $query)` | 1.0 |
| `listTickets($query)` | `tickets()->list($query)` | 1.0 |
| `updateTicket($id, $attributes)` | `tickets()->update($id, $attributes)` | 1.0 |
| `deleteTicket($id)` | `tickets()->delete($id)` | 1.0 |
| `createAnonymousRequest(...)`, `createAnonymousRequestFromData($data)` | `requests()->createAnonymous(new AnonymousRequestData(...))` | 1.0 |
| `createOrUpdateUser(...)` | `users()->createOrUpdate(new UserData(...))` | 1.0 |
| `findUser($id)` | `users()->find($id)` | 1.0 |
| `currentUser()` | `users()->me()` | 1.0 |
| `uploadAttachment(...)`, `uploadAnonymousAttachment(...)` | `uploads()->createAnonymous(new AttachmentData(...))` | 1.0 |
| `uploadAuthenticatedAttachment(...)` | `uploads()->create(new AttachmentData(...))` | 1.0 |
| `Enums\Priorities` | `Enums\Priority` | 1.0 |
| `Enums\UserRoles` | `Enums\UserRole` | 1.0 |
| `ZENDESK_AUTH_METHOD=api_token` | `client_credentials` | after 2027-04-30, when Zendesk deactivates API tokens |

See [UPGRADING.md](https://github.com/AlexanderPoellmann/laravel-zendesk/blob/main/UPGRADING.md) for the details.

## Contributing, security and license

- [CONTRIBUTING.md](CONTRIBUTING.md) explains the setup and checks.
- Please report vulnerabilities privately, as described in [SECURITY.md](SECURITY.md).
- [CHANGELOG.md](CHANGELOG.md) lists the changes of every release.
- The package is open-source software under the [MIT license](LICENSE.md).

[zd-anon]: https://developer.zendesk.com/documentation/ticketing/managing-tickets/creating-and-managing-requests/#creating-anonymous-requests
[zd-anon-verify]: https://support.zendesk.com/hc/en-us/articles/10360295453082-Announcing-verification-for-anonymous-help-center-requests
[zd-api-token-removal]: https://support.zendesk.com/hc/en-us/articles/10851263566234-Announcing-the-removal-of-API-tokens-as-an-authentication-method-for-API-requests
[zd-comments]: https://developer.zendesk.com/api-reference/ticketing/tickets/ticket_comments/#json-format
[zd-create-request]: https://developer.zendesk.com/api-reference/ticketing/tickets/ticket-requests/#create-request
[zd-grant]: https://developer.zendesk.com/api-reference/ticketing/oauth/grant_type_tokens/#client-credentials-grant-type
[zd-list-tickets]: https://developer.zendesk.com/api-reference/ticketing/tickets/tickets/#list-tickets
[zd-migration]: https://developer.zendesk.com/documentation/authentication/oauth-migration/
[zd-new-requester]: https://developer.zendesk.com/documentation/ticketing/managing-tickets/creating-and-updating-tickets/#creating-a-ticket-with-a-new-requester
[zd-oauth-client]: https://support.zendesk.com/hc/en-us/articles/4408845965210-Using-OAuth-authentication-with-your-application
[zd-pagination]: https://developer.zendesk.com/api-reference/introduction/pagination/#using-cursor-pagination
[zd-placeholders]: https://support.zendesk.com/hc/en-us/articles/4408886858138
[zd-rate-limits]: https://developer.zendesk.com/api-reference/introduction/rate-limits/#monitoring-your-request-activity
[zd-safe-update]: https://developer.zendesk.com/documentation/ticketing/managing-tickets/creating-and-updating-tickets/#protecting-against-ticket-update-collisions
[zd-scope]: https://developer.zendesk.com/api-reference/ticketing/oauth/grant_type_tokens/#scope
[zd-ticket-json]: https://developer.zendesk.com/api-reference/ticketing/tickets/tickets/#json-format
[zd-tickets]: https://developer.zendesk.com/api-reference/ticketing/tickets/tickets/
[zd-token-request]: https://developer.zendesk.com/api-reference/ticketing/oauth/grant_type_tokens/#create-token-for-grant-type
[zd-uploads]: https://developer.zendesk.com/api-reference/ticketing/tickets/ticket-attachments/#upload-files
[zd-users-cou]: https://developer.zendesk.com/api-reference/ticketing/users/users/#create-or-update-user
