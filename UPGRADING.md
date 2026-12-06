# Upgrading

## From 0.2 to 0.3

0.3 replaces Zendesk's unmaintained PHP client (`zendesk/zendesk_api_client_php`) with Laravel's HTTP client, logs in with OAuth `client_credentials` by default, and adds a resource API (`tickets()`, `users()`, `requests()`, `uploads()`). The sections below are ordered by what breaks first: configuration fails on the first Zendesk call, removed methods fail where they are called, deprecated methods keep working until 1.0.

0.3 requires PHP 8.4 or later and Laravel 12.28 or later, or Laravel 13. 0.2 accepted any Laravel 12 version.

See the [README](README.md) for the full documentation.

### 1. Configuration and login

**Set the new environment variables in every environment, production included, before you deploy 0.3.** Without them the first authenticated Zendesk call throws a `ConfigurationException`.

The default login method is now `client_credentials`: an OAuth confidential client from which the package fetches access tokens itself. Create one as described in the README under [Authentication](README.md#client_credentials-default), from a dedicated admin account, and set:

```dotenv
ZENDESK_SUBDOMAIN=acme
ZENDESK_CLIENT_ID=my-laravel-app
ZENDESK_CLIENT_SECRET=...
# Optional:
ZENDESK_SCOPE="tickets:read tickets:write users:read"   # default: "read write"
ZENDESK_TOKEN_LIFETIME=1800                              # seconds, 300 to 172800
ZENDESK_TOKEN_CACHE_STORE=redis                          # default: the default cache store
ZENDESK_MAX_RETRY_WAIT=10                                # seconds
ZENDESK_MAX_RETRY_DURATION=20                            # seconds; 0 turns retries off
```

**After deploying, run `php artisan zendesk:check`.** It validates the configuration, logs in (with `client_credentials` with a newly fetched token, never a cached one) and loads the authenticated user, and exits with 1 and the reason if anything is wrong, so a missing or wrong setting shows up at once and not on the first contact form. It prints no secret or token (README: [Checking the configuration](README.md#checking-the-configuration-zendeskcheck)).

**Values are validated.** These used to be accepted and failed later, or silently did something else; now they throw a `ConfigurationException` that names the variable:

| Variable | Now required |
|---|---|
| `ZENDESK_SUBDOMAIN` | Only the subdomain, such as `acme`: letters, digits and hyphens. `acme.zendesk.com` or a URL is rejected with a hint to set `ZENDESK_SUBDOMAIN=acme`. Upper case is lowercased. |
| `ZENDESK_HOSTNAME` | A plain hostname such as `zendesk.com`: no scheme, port, path, `@`, `#`, `?` or whitespace. |
| `ZENDESK_TIMEOUT`, `ZENDESK_CONNECT_TIMEOUT` | A number greater than 0. 0.2 cast a non-numeric value to `0`, which Guzzle reads as no timeout at all. |
| `ZENDESK_PORT` | Empty, or a whole number from 1 to 65535. |

`ZENDESK_AUTH_METHOD` takes new values. The 0.2 values now throw a `ConfigurationException` whose message names the replacement:

| 0.2 value | 0.3 value |
|---|---|
| unset (meant `auto`) | unset means `client_credentials` |
| `auto` | set `client_credentials`, `token` or `api_token` explicitly |
| `oauth` | `token` (a fixed OAuth access token in `ZENDESK_TOKEN`, or a `token_provider` class) |
| `basic` | `api_token` (deprecated, see below), better `client_credentials` |

`api_token` keeps working but is deprecated: Zendesk [stopped issuing new API tokens on 2026-10-27 and deactivates all of them on 2027-04-30](https://support.zendesk.com/hc/en-us/articles/10851263566234-Announcing-the-removal-of-API-tokens-as-an-authentication-method-for-API-requests).

**The `services.zendesk` fallback is gone.** 0.2 read `config('services.zendesk.*')` when a `laravel-zendesk` value was empty; 0.3 reads only `config/laravel-zendesk.php`. If you configured the package in `config/services.php`, move the values to the environment:

| 0.2 `services.zendesk` key | 0.3 environment variable |
|---|---|
| `subdomain` | `ZENDESK_SUBDOMAIN` |
| `auth` | `ZENDESK_AUTH_METHOD` (with the new values above) |
| `username` | `ZENDESK_USERNAME` (`api_token` only) |
| `token` | `ZENDESK_TOKEN` (`token` or `api_token`); with `client_credentials`, `ZENDESK_CLIENT_ID` and `ZENDESK_CLIENT_SECRET` instead |

If you published `config/laravel-zendesk.php` in 0.2, publish it again (`php artisan vendor:publish --tag="zendesk-config" --force`) or add the new keys by hand: `client_id`, `client_secret`, `scope`, `token_lifetime`, `token_cache_store`, `token_provider`, `max_retry_wait` and `max_retry_duration`. Also remove the `(int)` and `(float)` casts from `port`, `connect_timeout` and `timeout`: the package validates the raw values and names an invalid one, which a cast would hide (a non-numeric timeout cast to `0` is rejected as `[0]`).

**`port` defaults to the scheme's port.** `ZENDESK_PORT` used to default to 443, also for `http`. It now defaults to `null`: 443 for `https`, 80 for `http`. Set it only for a non-standard port.

### 2. Removed API

These were removed without a deprecation period, because they exposed the upstream client:

| Removed | Replacement |
|---|---|
| The `__call()` proxy to the upstream client, such as `zendesk()->tickets()->create([...])` or `zendesk()->requests()->create([...])` with upstream arrays | The resource API (`tickets()`, `users()`, `requests()`, `uploads()`) takes the package's data objects; for anything else use `http()` or `anonymousHttp()`. Note that `tickets()`, `users()` and `requests()` now return the package's resources, so old upstream calls with these names fail with a `TypeError` or an undefined method. |
| `authenticate()` | `http()` for authenticated raw requests |
| `anonymousClient()` | `anonymousHttp()` |
| `authenticatedClient()` | `http()` |
| `Contracts\ZendeskClientFactory`, `Contracts\ControlsRetries`, `Support\ZendeskClientFactory` | Extend `Http\ZendeskConnection` (see the README under [Customising](README.md#customising)) |
| `ZendeskException::authenticationFailed()`, `badMethod()`, `invalidAuthenticationMethod()`, `missingConfiguration()`, `requestFailed()`, `unexpectedResponse()`, `retriesCannotBeDisabled()` | The typed exceptions under `Exceptions\` (see [Behaviour changes](#4-behaviour-changes)) |
| `TicketListResponse::fromApi(object $response)` | `TicketListResponse::fromApi(array $payload)` |

`http()` and `anonymousHttp()` return a Laravel `PendingRequest` with the base URL `https://{subdomain}.zendesk.com/api/v2/`, so paths are relative: `zendesk()->http()->get('tickets/42/tags.json')`. They add no retries and no exception mapping; call `->throw()` or check the response yourself.

### 3. Deprecated API

The flat methods on `Zendesk` and the facade still work and trigger one `E_USER_DEPRECATED` per process each. They will be removed in 1.0.

| 0.2 | 0.3 |
|---|---|
| `createTicket($subject, $body, $priority, $uploads, $additionalAttributes)` | `tickets()->create(new TicketData(...))` |
| `createTicketFromData($data)` | `tickets()->create($data)` |
| `findTicket($id, $query)` | `tickets()->find($id, $query)` or `ticket($id)->find($query)` |
| `listTickets($query)` | `tickets()->list($query)` |
| `updateTicket($id, $attributes)` | `tickets()->update($id, $attributes)` or `ticket($id)->update($attributes)` |
| `deleteTicket($id)` | `tickets()->delete($id)` or `ticket($id)->delete()` |
| `createAnonymousRequest(...)` | `requests()->createAnonymous(new AnonymousRequestData(...))` |
| `createAnonymousRequestFromData($data)` | `requests()->createAnonymous($data)` |
| `createOrUpdateUser($firstName, $lastName, $email, $role, $phone)` | `users()->createOrUpdate(new UserData(...))` |
| `findUser($id)` | `users()->find($id)` |
| `currentUser()` | `users()->me()` |
| `uploadAttachment($path, $mime, $name)`, `uploadAnonymousAttachment(...)` | `uploads()->createAnonymous(new AttachmentData($path, $mime, $name))` |
| `uploadAuthenticatedAttachment(...)` | `uploads()->create(new AttachmentData(...))` |

The enums were renamed to singular names. The old names are aliases of the new ones (`Priorities::High === Priority::High`) and trigger a deprecation when first loaded:

| 0.2 | 0.3 |
|---|---|
| `Enums\Priorities` | `Enums\Priority` |
| `Enums\UserRoles` | `Enums\UserRole` |

`UserData` takes `phone` **before** `role`, unlike `createOrUpdateUser()`, which takes `role` before `phone`. Use named arguments when you move a call over:

```php
// 0.2
zendesk()->createOrUpdateUser('Jane', 'Doe', 'jane@example.com', UserRoles::EndUser, '+43 1 234567');

// 0.3
zendesk()->users()->createOrUpdate(new UserData(
    firstName: 'Jane',
    lastName: 'Doe',
    email: 'jane@example.com',
    role: UserRole::EndUser,
    phone: '+43 1 234567',
));
```

At runtime the old and new enum names are the same class, but PHPStan sees two types: passing `Priority::High` where code is typed `Priorities`, or the other way round, reports `argument.type`. Rename all uses in one step.

### 4. Behaviour changes

- **Input objects are immutable.** Every property of `TicketData`, `TicketRequesterData`, `CommentData`, `AnonymousRequestData`, `AnonymousRequesterData`, `UserData` and `AttachmentData` is `public readonly`: assigning one after construction, such as `$data->subject = '...'`, throws an `Error`. Build a new object instead. The response objects (`TicketResponse` and the others) are unchanged.
- **`additionalAttributes['comment']`.** On `TicketData` and `AnonymousRequestData` a `comment` in `additionalAttributes` must be an array of comment fields, such as `['public' => false]`; anything else throws an `InvalidArgumentException` naming the key. Pass the comment text as `body`.
- **Priority.** `TicketData` and `AnonymousRequestData` no longer send `priority: normal` by default. Without a priority, none is sent and Zendesk's default applies; a `priority` in `additionalAttributes` is then sent as given.
- **Names.** `firstName` and `lastName` are still sent as "Last, First". When one part is empty, only the other is sent, without a stray comma. Pass `name:` to send a name as it is (README: [Name format](README.md#name-format)).
- **Recipient and type.** A `null` or empty `recipientEmailAddress` and an empty `type` are left out of an anonymous request.
- **IDs.** Ticket and user IDs below 1 throw an `InvalidArgumentException` before anything is sent, and so does a `ticketFormId` below 1 on `TicketData` and `AnonymousRequestData`.
- **Requesters and users.** `UserData` and `AnonymousRequesterData` throw an `InvalidArgumentException` without a usable name or with an empty email address; 0.2 sent the name `", "`. This also applies to the deprecated `createOrUpdateUser()` and `createAnonymousRequest()`.
- **Upload MIME type.** Uploads send the given MIME type as `Content-Type` instead of `application/binary`. Only an empty MIME type still sends `application/binary`.
- **Base URL.** Requests go to `{scheme}://{subdomain}.{hostname}[:{port}]/api/v2/`, by default `https://{subdomain}.zendesk.com/api/v2/`. The port is part of the URL only when it differs from the scheme's (see `port` above).
- **Response objects.** A field Zendesk did not send is `null` instead of an invented default: `UserResponse::$role` is no longer `end-user`, `$verified`, `$active` and `$suspended` are no longer `false`, `$restricted_agent` is no longer `true`, and `RequestResponse::$is_public` is no longer `false`. `UserResponse::isActiveAgent()` treats a missing field as "no". Every response object has `raw()` with the whole payload, also when built with `from()`, `collect()` or `factory()->from()` and when nested in another data object.
- **Exceptions.** Failures throw typed subclasses of `ZendeskException` (`ApiException` and its subclasses, `ConnectionException`, `UnexpectedResponseException`, `ConfigurationException`) instead of a `ZendeskException` wrapping the upstream exception. `catch (ZendeskException $e)` still catches everything. Messages have a new format: `Zendesk operation [find ticket] failed: GET https://acme.zendesk.com/api/v2/tickets/42.json returned 404 Not Found (RecordNotFound) [request abc123]: {...}`. If you match on message text, match on the exception class, `status()` or `errorCode()` instead.
- **Retries.** Reads (`GET`, `HEAD`) are retried after a connection failure or a 408, 429 or 5xx response, with at most 3 attempts in all, honouring `Retry-After` up to `ZENDESK_MAX_RETRY_WAIT`, and every retry ends within `ZENDESK_MAX_RETRY_DURATION` seconds (20 by default) of the start of the first attempt: a retry starts only with at least 1 second left and gets only that time as its timeout. A read with the default 30-second timeout therefore takes at most about 30 seconds. They are no longer retried after a 419. Writes are never retried. A rejected `client_credentials` token is replaced once after a 401 and the request is sent again (README: [Retries](README.md#retries)).
- **Redirects.** No request follows redirects; a 3xx response throws an `ApiException`.
- **Uploads.** The whole file is read into memory before it is sent.
- **User-Agent.** Requests carry the User-Agent of Laravel's HTTP client (Guzzle's) instead of the upstream client's.
- **`findComment()`** reads the comments with cursor pagination (`page[size]`, `page[after]`) instead of `page` and `per_page`.

### 5. Tests

Fakes built on the upstream client, such as a Guzzle `MockHandler` handed to the client factory, no longer apply. Use `Http::fake()` for the API and, with `client_credentials`, for the token endpoint:

```php
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

Http::preventStrayRequests();
Sleep::fake(); // a failed read is retried after a short wait

Http::fake([
    '*/oauth/tokens' => Http::response(['access_token' => 'test-token', 'token_type' => 'bearer', 'expires_in' => 1800]),
    '*/api/v2/tickets/42.json' => Http::response(['ticket' => ['id' => 42, 'status' => 'open']]),
]);

expect(zendesk()->ticket(42)->find()->status)->toBe('open');
```

The token is cached in your cache store, so use one that needs no setup in tests, such as `CACHE_STORE=array`. To skip the token request, run your tests with `ZENDESK_AUTH_METHOD=token` and `ZENDESK_TOKEN=test-token`.

- **`findComment()` fakes** must use cursor pagination: a page with more comments after it needs `"meta": {"has_more": true, "after_cursor": "..."}`. A page without `meta.has_more: true` is the last one, and `meta.has_more` without `meta.after_cursor` throws an `UnexpectedResponseException`.
- **401 responses.** With `client_credentials` or a `token_provider`, a faked 401 makes the package forget the rejected token (`forget($rejected)`) and get a token again. If the new token differs from the rejected one, for example because the token fake returns a sequence, the request is sent once more, also inside `withoutRetries()`, so a test of that path needs a second API response. A token fake that always returns the same token gets no resend, and the 401 throws an `AuthenticationException` at once.
