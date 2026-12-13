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
- Guzzle `^7.9` or `^8.7`

The package covers the parts of the Zendesk Support API that a typical Laravel application needs:

- tickets: create, find, list, search, update, delete, add comments, and safe updates that fail instead of overwriting someone else's change;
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
| `subdomain` | `ZENDESK_SUBDOMAIN` | none (required) | Only your Zendesk subdomain: `acme` for `acme.zendesk.com`. Letters, digits and hyphens; trimmed and lowercased. Anonymous requests and uploads need nothing else. |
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
| `hostname` | `ZENDESK_HOSTNAME` | `zendesk.com` | The host after the subdomain: a plain hostname, without scheme, port or path. |
| `port` | `ZENDESK_PORT` | `null` | `null` uses the scheme's port: 443 for `https`, 80 for `http`. Otherwise 1 to 65535. |
| `connect_timeout` | `ZENDESK_CONNECT_TIMEOUT` | `5` | Seconds to wait for a connection; a number greater than 0. |
| `timeout` | `ZENDESK_TIMEOUT` | `30` | Seconds to wait for a whole response, per attempt; a number greater than 0. |
| `max_retry_wait` | `ZENDESK_MAX_RETRY_WAIT` | `10` | The longest `Retry-After`, in seconds, that a retried read or token request waits for. A longer one ends the retries at once. |
| `max_retry_duration` | `ZENDESK_MAX_RETRY_DURATION` | `20` | Total time in seconds for retrying a read or the token request; `0` turns retries off. See [Retries](#retries). |

The configuration is read and validated on first use, so a missing or invalid value throws a `ConfigurationException` from the first Zendesk call, not when the app boots. The message names the environment variable to fix, for example `Invalid Zendesk subdomain [acme.zendesk.com] (laravel-zendesk.subdomain, ZENDESK_SUBDOMAIN). Set only the subdomain: ZENDESK_SUBDOMAIN=acme.` A timeout that is not a number greater than 0 is rejected rather than read as 0, which Guzzle takes as no timeout at all.

### Checking the configuration: `zendesk:check`

To find a missing or wrong setting right after a deploy instead of on the first contact form, run:

```bash
php artisan zendesk:check
```

It validates the configuration, gets an access token (with `client_credentials` and `token`) and loads the authenticated user with `users()->me()`. It prints the settings in use (subdomain, origin, auth method, scope, token lifetime and cache store or token provider, timeouts and retry limits), then the user's ID, name, email address and role; with `api_token` it also prints the deprecation hint. It never prints the client secret, a token, an API token, the client ID or the username. It exits with 0 when everything works and with 1 otherwise, printing the exception class and its message.

What a successful check proves depends on the auth method:

- **`client_credentials`:** the check always fetches a new token with the configured client ID, secret and scope, even when a token is cached, and loads the user with that new token (`Access token ... obtained, fetched now (not from cache)`). A cached token may still be one the previous release fetched with another secret (see [Token caching](#client_credentials-default)), so it would prove nothing about a mistyped `ZENDESK_CLIENT_SECRET`. The new token is not cached, and the cached one is left as it is.
- **`token`:** it uses the fixed token (`obtained (fixed token)`) or calls your token provider's `token()`, which may return a cached token (`obtained from App\Zendesk\MyTokenProvider (may be cached)`).
- **`api_token`:** it sends the username and API token with `users()->me()`.

The output contains the integration user's name and email address, so they end up in your deploy logs. A wrong secret with a valid token in the cache fails like this:

```
   INFO  Zendesk configuration.

  Subdomain ............................................. acme
  Origin ............................ https://acme.zendesk.com
  Auth method ............................. client_credentials
  ...

   ERROR  AlexanderPoellmann\LaravelZendesk\Exceptions\AuthenticationException: Zendesk operation [fetch access token] failed: POST https://acme.zendesk.com/oauth/tokens returned 401 Unauthorized (invalid_client): Client authentication failed.
```

The check sends real requests to Zendesk: with `client_credentials` the token request, and `GET /api/v2/users/me.json`.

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

[Searching tickets](#searching-tickets) needs the `read` scope; `tickets:read` is not enough.

**Token caching.** A token is fetched on the first authenticated request. It is cached together with its expiry until 60 seconds before it expires, encrypted with your app's encrypter (so with `APP_KEY`). Zendesk accepts a requested lifetime of [300 to 172,800 seconds][zd-token-request]. The package asks for `ZENDESK_TOKEN_LIFETIME` (1800 by default) and uses the `expires_in` Zendesk returns.

The token is stored in `ZENDESK_TOKEN_CACHE_STORE`, or the default cache store, under `laravel-zendesk:access-token:` followed by a SHA-256 hash of subdomain, client ID and scope. Changing any of them never reuses an old token. The client secret is not part of the key, so after a change of the secret a cached token keeps working until it expires; `zendesk:check` therefore fetches a new one. A cached token that cannot be decrypted, for example after rotating `APP_KEY`, is dropped and replaced. There is no lock: workers that find no token at the same time each fetch one, which Zendesk allows.

Within one request, Octane request or queue job, the package also keeps the token and its expiry in memory after the first use, so further calls neither read nor decrypt the cache until the token is 60 seconds from expiring or is rejected. Every new request or job starts with an empty memory.

This grant [returns no refresh token][zd-grant]: an expired token is simply replaced by a new one.

**After a 401.** When Zendesk rejects a token with 401, the package drops that token from memory and from the cache. It deletes the cache entry only if it still holds the rejected token. A fresh token that another worker has stored meanwhile is kept and used without a token request. The package then gets a token (that fresh one or a new one) and, if it differs from the rejected one, sends the request once more. Zendesk processed nothing after a 401, so this happens once per call, for reads and writes alike. A second 401 throws an `AuthenticationException`.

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

    /** Called after a 401 with the rejected token: drop it if it is still the stored one. */
    public function forget(#[\SensitiveParameter] string $rejected): void
    {
        if (hash_equals($this->vault->get('zendesk-token'), $rejected)) {
            $this->vault->refresh('zendesk-token');
        }
    }
}
```

`forget()` receives the token Zendesk rejected. If several workers share the stored token, compare before you drop it: another worker may already have replaced it with a fresh one, which must be kept.

After a 401 the request is sent once more only if `token()` then returns a different token. A fixed `ZENDESK_TOKEN` never changes, so a 401 throws at once.

When `print_r()` or `var_dump()` prints the package's objects, also as arguments in an exception trace, a provider without a `__debugInfo()` method appears only by its class name, because its properties may hold the token.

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
| `tickets()` | `create(TicketData, idempotencyKey:)`, `find(id, query)`, `list(query)`, `search(query, perPage:, sortBy:, sortOrder:, page:)`, `update(id, attributes, ifUnmodifiedSince:)`, `addComment(id, CommentData, ifUnmodifiedSince:)`, `delete(id)` |
| `ticket($id)` | `find(query)`, `update(attributes, ifUnmodifiedSince:)`, `addComment(CommentData, ifUnmodifiedSince:)`, `delete()`, `recipients()`, `findComment(body)` |
| `users()` | `createOrUpdate(UserData)`, `find(id)`, `me()` |
| `requests()` | `createAnonymous(AnonymousRequestData)` |
| `uploads()` | `create(AttachmentData)`, `createAnonymous(AttachmentData)` |
| `http()`, `anonymousHttp()` | a raw `PendingRequest` for any other endpoint |

IDs below 1 and other invalid input throw an `InvalidArgumentException` before anything is sent. Response objects (`TicketResponse`, `UserResponse`, …) are [spatie/laravel-data](https://github.com/spatie/laravel-data) objects. A field Zendesk did not send is `null`, or `[]` for array fields such as `tags`. `raw()` returns the whole payload, including fields the class has no property for, whenever the object was created from an array, also through `collect()` and as a nested data object.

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

With `'include' => ['users']`, Zendesk [sideloads the users][zd-sideload] of the tickets, and `requester()` returns the ticket's requester as a `UserResponse` without another request. It is `null` when the users were not sideloaded or the requester is not among them, and it is not part of `toArray()` or `toJson()`:

```php
zendesk()->tickets()->find(42, ['include' => ['users']])->requester()?->email; // "jane@example.com"
```

### Searching tickets

```php
use AlexanderPoellmann\LaravelZendesk\Enums\SortOrder;
use AlexanderPoellmann\LaravelZendesk\Enums\TicketSort;

$page = zendesk()->tickets()->search(
    'damaged parcel',
    perPage: 20,                    // 1 to 100, default 100
    sortBy: TicketSort::UpdatedAt,  // default: Zendesk's relevance
    sortOrder: SortOrder::Descending,
    page: 1,
);

$page->tickets[0]->subject;
$page->tickets[0]->requester()?->name; // search always asks for the users
$page->count;                          // all matches, not only this page
```

- **Query.** The text is [Zendesk search syntax][zd-search-syntax], sent as you give it after `type:ticket`, so operators work: `'requester:jane@example.com status<solved'`. The package does not remove operators. If the text comes from a user who should not use them, remove them yourself. A blank query throws an `InvalidArgumentException`.
- **Paging.** Zendesk returns [only the first 1,000 results of a search][zd-search]. A page that starts beyond them throws an `InvalidArgumentException` instead of being sent. `count` is the number of all matches and can be higher than 1,000.
- **Delay.** Zendesk needs [up to a few minutes][zd-search] to index a new ticket, so do not search for a ticket you have just created.
- **Rate limit.** Search has [its own limit][zd-search], 2,500 requests per minute by default, and its requests also count towards the account's global limit.
- **Scope.** With OAuth, search [needs the `read` scope][zd-search]; `tickets:read` is not enough. The package's default `read write` includes it.
- **Personal data.** The search text is part of the URL, so it appears in exception messages and in `context()`. When people search for an email address, it ends up in your logs and error tracker; see [Errors](#errors).

For a search box, combine it with a [time limit](#a-time-limit-for-several-calls-withtimeout).

### One ticket: `ticket($id)`

`ticket($id)` returns a `ZendeskTicket`; creating it sends no request.

```php
use AlexanderPoellmann\LaravelZendesk\Data\CommentData;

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

`UserData`, `AnonymousRequesterData` and `TicketRequesterData` build the name Zendesk stores from `firstName` and `lastName` as **"Last, First"**. This is for Zendesk's first-name and last-name placeholders, which [split a stored name by its format][zd-placeholders]: Zendesk reads "van der Berg, Anna" as the last name "van der Berg", but "Anna van der Berg" as the last name "Berg". When one part is empty, the other is sent alone, without a comma. To send a name as it is, pass `name:`; it wins over `firstName` and `lastName`:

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
├── ConnectionException            no response: DNS, connect, TLS, timeout, withTimeout() limit; see outcomeUnknown()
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

**`outcomeUnknown()`.** A `ConnectionException` says whether Zendesk may have received the request. It is `false` only when the request certainly was not sent: the host could not be resolved, no connection could be made, or the time limit of [`withTimeout()`](#a-time-limit-for-several-calls-withtimeout) was used up before. After a timeout it is `true`: a create may have happened, so check before you send a write again.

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

**Messages.** A message names the operation, the HTTP method and the full URL, which for a [ticket search](#searching-tickets) contains the search text. For an `ApiException` or `UnexpectedResponseException` it adds the response body, cut to 2048 bytes (`responseBody()` keeps the full response body). For a `ConnectionException`, where no response arrived, it adds the JSON **request** body instead, also cut to 2048 bytes; for a new ticket or anonymous request that is the ticket text and the requester's name and email address (a binary body, such as an upload, is left out). Credentials (tokens, the client secret, Basic auth) are never part of a message or of `context()`, and token endpoint errors never include a body.

Request and response bodies can therefore contain personal data, and so can the messages, your logs and anything your error tracker receives when the exception is reported. If your app must not send personal data to its error tracker, filter these messages before they leave the app, for example in the tracker's before-send hook. The `client_credentials` token request (the client secret in its body, the access token in its response) goes through Laravel's HTTP client and its events like any other request, so request watchers such as Telescope record it unless you filter it.

## Retries

- **Reads** (`GET` and `HEAD`) are retried after a connection failure or a 408, 429 or 5xx response, with at most 3 attempts in all, and only while at least 1 second of `max_retry_duration` (20 seconds by default) is left after the next wait. A `Retry-After` up to `max_retry_wait` seconds (10 by default) is honoured; a longer one ends the retries at once. Without it, the waits are about 0.2 and 0.6 seconds. The `client_credentials` token request is retried the same way, under its own limit.
- **Writes** (create, update, comment, delete, upload, anonymous request) are sent once. After a lost response Zendesk may already have processed them.
- **After a 401**, the token is replaced and the request is sent once more if the token changed (see [After a 401](#client_credentials-default)). This is not a retry: it also happens for writes and inside `withoutRetries()`.

**How long a read can take.** Three settings work together. `timeout` limits each attempt, `max_retry_wait` limits a single wait that `Retry-After` asks for, and `max_retry_duration` limits the whole retry phase. The first attempt gets the full `timeout`. Before each retry, the package subtracts the time since the first attempt started and the planned wait from `max_retry_duration`. If less than 1 second would be left, it throws the last error instead of waiting. Otherwise the retry gets the time that is left as its timeout, or `timeout` if that is shorter. With a cached token, a read therefore takes at most the longer of `timeout` and `max_retry_duration`, waits included. The table shows the worst cases, including a read that first fetches a token:

| | Without `max_retry_duration` | With the defaults (`timeout` 30 s, `max_retry_duration` 20 s) |
|---|---|---|
| A read, token cached | 3 × 30 s + 2 × 10 s = 110 s | 30 s: a 30-second first attempt is not retried, and the retries after a faster one end 20 s after the start |
| A read that first fetches a `client_credentials` token | 110 s + 110 s = 220 s | 30 s for the token request, which leaves the read no time to retry, + 30 s for the read's first attempt = 60 s |

Fast failures still get all 3 attempts, with waits of about 0.2 and 0.6 seconds. A slow failure, such as a 15-second 503, is retried once at most, with a timeout of the roughly 4.8 seconds that are left. `ZENDESK_MAX_RETRY_DURATION=0` turns retries off for reads and the token request. The time the token request takes inside a read counts towards that read's limit. The resend after a 401 is not a retry and is not limited, so a read that gets a 401 can take one more token request and attempt. To limit all of this together, use [`withTimeout()`](#a-time-limit-for-several-calls-withtimeout).

`withoutRetries()` switches read retries off for everything inside the callback, for example when a read must fail fast:

```php
use AlexanderPoellmann\LaravelZendesk\Zendesk;

$ticket = zendesk()->withoutRetries(fn (Zendesk $zendesk) => $zendesk->tickets()->find(42));
```

### A time limit for several calls: `withTimeout()`

`withTimeout()` sets one deadline for everything inside the callback, for example when a page must not wait longer than 5 seconds for Zendesk:

```php
use AlexanderPoellmann\LaravelZendesk\Exceptions\ZendeskException;
use AlexanderPoellmann\LaravelZendesk\Zendesk;

try {
    $page = zendesk()->withTimeout(5, fn (Zendesk $zendesk) => $zendesk->tickets()->search('damaged parcel'));
} catch (ZendeskException $e) {
    report($e);
    $page = null; // show "Zendesk is not available right now"
}
```

All requests together end within these 5 seconds: the API requests, the `client_credentials` token request, retries and their waits, the resend after a 401, and several calls in a row. It is not a limit per request.

- Each request gets the time left as its timeout. That can be longer than the configured `timeout`, so `withTimeout(120, …)` also gives a large upload more time. `connect_timeout` still applies, but never exceeds the time left.
- A retry starts only with at least 1 second left, of the deadline or of `max_retry_duration`, whichever ends first. Otherwise the last error is thrown.
- Any other request starts only with at least 0.1 seconds left. Otherwise it is not sent, and a `ConnectionException` with `outcomeUnknown() === false` is thrown. A write that was sent and then ran into the deadline has `outcomeUnknown() === true`, as after any timeout.
- In nested calls the earlier deadline counts. The previous state returns when the callback returns or throws.
- `$seconds` must be at least 0.1, otherwise an `InvalidArgumentException` is thrown.

**Not covered:** requests that your own [`TokenProvider`](#token-a-fixed-token-or-your-own-provider) sends, and a request from `http()` or `anonymousHttp()` that you send after the callback has ended. Such a request gets its timeout when it is built, so build it right before you send it.

Combine it with `withoutRetries()`, in either order, to give one attempt all the time:

```php
$ticket = zendesk()->withTimeout(5, fn (Zendesk $zendesk) => $zendesk->withoutRetries(
    fn (Zendesk $zendesk) => $zendesk->tickets()->find(42),
));
```

### Creating a ticket only once: `idempotencyKey`

Because writes are never resent automatically, a queued job that creates tickets can still create a duplicate: when the response is lost (`ConnectionException` with `outcomeUnknown()` true) and the job is retried, Zendesk may already have created the first ticket. Zendesk does not reject a second ticket with the same external ID ([external IDs don't have to be unique][zd-list-tickets]), so an `externalId` alone does not prevent the duplicate. An [idempotency key][zd-idempotency] does:

```php
zendesk()->tickets()->create($ticket, idempotencyKey: $order->uuid);
```

- Use one stable key per business object, such as the UUID of the order, not a new one per attempt. When the job runs again with the same key and the same ticket, Zendesk returns the original response instead of creating a second ticket.
- The package still sends every create once. Retrying is up to you, for example by releasing the queued job.
- The same key with a different body throws an `UnprocessableException` whose `errorCode()` is `IdempotentRequestError`, so build the same `TicketData` on every attempt, without values such as the current time.
- Zendesk forgets a key after two hours. A later retry creates a second ticket.
- Only `tickets()->create()` takes a key. A blank one throws an `InvalidArgumentException`.

For retries after more than two hours, or without a key, look the ticket up before you create it again, or do not retry after an unknown outcome:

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

`Sleep::fake()` matters only where a read may be retried: a faked 429, 5xx or connection failure would otherwise wait for real. The retry limit `max_retry_duration` is measured with Carbon's clock, so `$this->travel()` inside a fake, or `Sleep::fake(syncWithCarbon: true)`, lets a test simulate slow attempts.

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

- [CONTRIBUTING.md](https://github.com/AlexanderPoellmann/laravel-zendesk/blob/main/CONTRIBUTING.md) explains the setup and checks.
- Please report vulnerabilities privately, as described in [SECURITY.md](https://github.com/AlexanderPoellmann/laravel-zendesk/blob/main/SECURITY.md).
- [CHANGELOG.md](https://github.com/AlexanderPoellmann/laravel-zendesk/blob/main/CHANGELOG.md) lists the changes of every release.
- The package is open-source software under the [MIT license](https://github.com/AlexanderPoellmann/laravel-zendesk/blob/main/LICENSE.md).

[zd-anon]: https://developer.zendesk.com/documentation/ticketing/managing-tickets/creating-and-managing-requests/#creating-anonymous-requests
[zd-anon-verify]: https://support.zendesk.com/hc/en-us/articles/10360295453082-Announcing-verification-for-anonymous-help-center-requests
[zd-api-token-removal]: https://support.zendesk.com/hc/en-us/articles/10851263566234-Announcing-the-removal-of-API-tokens-as-an-authentication-method-for-API-requests
[zd-comments]: https://developer.zendesk.com/api-reference/ticketing/tickets/ticket_comments/#json-format
[zd-create-request]: https://developer.zendesk.com/api-reference/ticketing/tickets/ticket-requests/#create-request
[zd-grant]: https://developer.zendesk.com/api-reference/ticketing/oauth/grant_type_tokens/#client-credentials-grant-type
[zd-idempotency]: https://developer.zendesk.com/api-reference/ticketing/introduction/#idempotency
[zd-list-tickets]: https://developer.zendesk.com/api-reference/ticketing/tickets/tickets/#list-tickets
[zd-migration]: https://developer.zendesk.com/documentation/authentication/oauth-migration/
[zd-new-requester]: https://developer.zendesk.com/documentation/ticketing/managing-tickets/creating-and-updating-tickets/#creating-a-ticket-with-a-new-requester
[zd-oauth-client]: https://support.zendesk.com/hc/en-us/articles/4408845965210-Using-OAuth-authentication-with-your-application
[zd-pagination]: https://developer.zendesk.com/api-reference/introduction/pagination/#using-cursor-pagination
[zd-placeholders]: https://support.zendesk.com/hc/en-us/articles/4408886858138
[zd-rate-limits]: https://developer.zendesk.com/api-reference/introduction/rate-limits/#monitoring-your-request-activity
[zd-safe-update]: https://developer.zendesk.com/documentation/ticketing/managing-tickets/creating-and-updating-tickets/#protecting-against-ticket-update-collisions
[zd-scope]: https://developer.zendesk.com/api-reference/ticketing/oauth/grant_type_tokens/#scope
[zd-search]: https://developer.zendesk.com/api-reference/ticketing/ticket-management/search/
[zd-search-syntax]: https://support.zendesk.com/hc/en-us/articles/4408886879258
[zd-sideload]: https://developer.zendesk.com/documentation/api-basics/working-with-data/side_loading/
[zd-ticket-json]: https://developer.zendesk.com/api-reference/ticketing/tickets/tickets/#json-format
[zd-tickets]: https://developer.zendesk.com/api-reference/ticketing/tickets/tickets/
[zd-token-request]: https://developer.zendesk.com/api-reference/ticketing/oauth/grant_type_tokens/#create-token-for-grant-type
[zd-uploads]: https://developer.zendesk.com/api-reference/ticketing/tickets/ticket-attachments/#upload-files
[zd-users-cou]: https://developer.zendesk.com/api-reference/ticketing/users/users/#create-or-update-user
