# Changelog

All notable changes to `laravel-zendesk` will be documented in this file.

## v0.3.2: Guzzle 8 support - 2026-12-13

The package now works with Guzzle 8 as well as Guzzle 7. No changes are needed when upgrading from 0.3.1.

### Added

- **Guzzle 8:** `guzzlehttp/guzzle` `^8.7` is allowed next to `^7.9`. Laravel 13 can use either version; Laravel 12 stays on Guzzle 7.

### Good to know

- **Only in tests:** `Http::failedConnection()` without a message simulates "could not resolve host". The `ConnectionException` now reports `outcomeUnknown() === false` for it, as it does for the real error. Before, it was `true`. If your tests use it to simulate an unknown outcome, pass a timeout message instead: `Http::failedConnection('cURL error 28: Operation timed out')`.

## v0.3.1: ticket search, withTimeout() and idempotency keys - 2026-12-13

Everything in this release is additive; no changes are needed when upgrading from 0.3.0.

### Added

- **Ticket search:** `tickets()->search('damaged parcel', perPage: 20, sortBy: TicketSort::UpdatedAt, sortOrder: SortOrder::Descending)` searches tickets with Zendesk's search syntax. With OAuth it needs the `read` scope.
- **Requester of a ticket:** `requester()` returns the sideloaded requester, for search results and for `find()` and `list()` with `['include' => ['users']]`.
- **One time limit for several calls:** `withTimeout(5, fn (Zendesk $zendesk) => …)` ends every request in the callback within 5 seconds in total, including the OAuth token request, retries and the resend after a 401. A request that can no longer start is not sent and throws a `ConnectionException` with `outcomeUnknown() === false`.
- **Idempotency keys:** `tickets()->create($data, idempotencyKey: $order->uuid)` lets you retry a create within two hours without a duplicate ticket.

### Fixed

- **Data that cannot be sent as JSON:** text that is not valid UTF-8 (for example from an email) or `NAN` in a ticket, comment, user or anonymous request now throws an `InvalidArgumentException` that names the operation, before anything is sent. Before, Guzzle's own exception came through. `ZENDESK_CLIENT_ID`, `ZENDESK_CLIENT_SECRET` and `ZENDESK_SCOPE` that are not valid UTF-8 throw a `ConfigurationException`.
  
- **Credentials in exception traces:** the trace of an exception could contain the access token, API token or client secret
  
  - when Zendesk answered with 2xx but the response could not be mapped,
  - when the request data or the OAuth settings were not valid UTF-8,
  - when something threw during the wait before a retry,
  - when a call inside `withTimeout()` or `withoutRetries()` failed and your own `TokenProvider` keeps its token in a property. Such a provider now appears only by its class name unless it has a `__debugInfo()` method.
  
  This affected only PHP setups that record frame arguments (`zend.exception_ignore_args=0`); PHP's production `php.ini` turns that off. The exception messages and `context()` never contained them.
  

### Good to know

- Zendesk returns only the first 1,000 results of a search, and new tickets take up to a few minutes to appear.
- The search text is part of the URL, so it appears in exception messages and `context()`. It can contain personal data such as an email address.

## v0.3.0: OAuth login, resource API and Laravel's HTTP client - 2026-12-06

0.3 rebuilds the package on Laravel's own HTTP client and makes OAuth the default login. Zendesk stopped issuing API tokens on 2026-10-27 and deactivates all of them on 2027-04-30, and Zendesk's PHP client that 0.2 wrapped is no longer maintained. 0.3 drops that client, logs in with an OAuth confidential client (`client_credentials`), and adds a resource API with typed exceptions. `Http::fake()` now works for every Zendesk call.

**Read [UPGRADING.md](https://github.com/AlexanderPoellmann/laravel-zendesk/blob/main/UPGRADING.md) before you deploy:** set the new environment variables in every environment first, or the first authenticated call throws a `ConfigurationException`. Right after deploying, run `php artisan zendesk:check`.

### Requirements

- PHP 8.4 or later
- Laravel 12.28 or later, or Laravel 13

### Breaking changes

- `client_credentials` is the default login: set `ZENDESK_CLIENT_ID`, `ZENDESK_CLIENT_SECRET` and `ZENDESK_SCOPE`. `ZENDESK_AUTH_METHOD=auto`, `basic` and `oauth` now throw a `ConfigurationException` naming the replacement.
- The `services.zendesk` config fallback is gone.
- The upstream client is gone, along with the `__call()` proxy, `authenticate()`, `anonymousClient()`, `authenticatedClient()` and the client-factory contracts. Use the resource API, or `http()` / `anonymousHttp()` for other endpoints.
- Failures throw typed exceptions with a new message format; `catch (ZendeskException $e)` still catches all of them.
- Validation before anything is sent: IDs and `ticketFormId` below 1, requesters or users without a usable name or with an empty email, and a non-array `additionalAttributes['comment']` throw an `InvalidArgumentException`.
- The configuration is validated: `ZENDESK_SUBDOMAIN` must be only the subdomain (e.g. `acme`, not `acme.zendesk.com`), `ZENDESK_HOSTNAME` a plain hostname, the timeouts numbers greater than 0, and `ZENDESK_PORT` 1–65535. Errors name the variable. If you published the config file, remove the `(float)` / `(int)` casts.
- Input objects (`TicketData`, `UserData`, `CommentData`, …) are immutable (`public readonly`).
- `priority` is no longer sent as `normal` by default; Zendesk's own default and triggers apply.
- Response objects return `null` for fields Zendesk didn't send, instead of invented defaults.

### New

- OAuth `client_credentials` login with an encrypted token cache, the token kept in memory per request or job, and one automatic resend after a 401 (only a token that was actually rejected is dropped, so a fresh token from another worker is kept)
- Resource API: `tickets()`, `users()`, `requests()`, `uploads()`, plus `ticket($id)`
- `TicketRequesterData` for contact forms: Zendesk creates the user if needed and never overwrites existing users
- Named ticket fields: `tags`, `customFields`, `externalId`, `ticketFormId`, `brandId`, `groupId`, `assigneeId`, `type`
- Comments and internal notes with `addComment()` and `CommentData`
- Safe updates with `ifUnmodifiedSince:` (a `ConflictException` instead of overwriting someone else's change)
- Typed exceptions with `status()`, `errorCode()`, `requestId()`, `retryAfter()`, `context()` and `ConnectionException::outcomeUnknown()`
- `raw()` on every response object, also through `collect()` and nested data objects
- `http()` and `anonymousHttp()` for endpoints the package doesn't cover
- `php artisan zendesk:check`: validates the configuration, fetches a new access token with `client_credentials` (never a cached one, so a mistyped `ZENDESK_CLIENT_SECRET` fails the check) and loads the authenticated user with that token; exits 1 with the reason on failure. The output includes the integration user's name and email address.

### Deprecated (removed in 1.0)

- The flat methods on `Zendesk` (`createTicket()`, `findTicket()`, `createOrUpdateUser()`, …) in favour of the resource API
- `Enums\Priorities` and `Enums\UserRoles` in favour of `Priority` and `UserRole`
- `ZENDESK_AUTH_METHOD=api_token`: works until Zendesk deactivates API tokens on 2027-04-30

### Changed behaviour

- **Retries:** only reads (GET, HEAD) are retried, after a connection failure, 408, 429 or 5xx, at most 3 attempts in all, honouring `Retry-After` up to `ZENDESK_MAX_RETRY_WAIT`. Every retry ends within `ZENDESK_MAX_RETRY_DURATION` (default 20 s) of the first attempt. With the defaults and a cached token, a read takes at most about 30 s; see the README for the full table. The token request is retried the same way. Writes are always sent once.
- **Redirects** are no longer followed; a 3xx throws an `ApiException`.
- **Names:** "Last, First" without a stray comma when one part is empty; pass `name:` to send a name as given.
- **Anonymous requests:** an empty recipient or `type` is left out.
- **Uploads** send the file's MIME type instead of `application/binary` and read the file into memory.
- **Comments:** `findComment()` uses cursor pagination.

### Security

- Credentials never appear in exception messages, `context()`, `responseBody()` or stack-trace arguments (also with `zend.exception_ignore_args=0`).
- `ConnectionException` messages contain the JSON request body (up to 2048 bytes), which can include personal data such as a requester's name and email; filter it if your error tracker must not receive that.
- `print_r()` and `var_dump()` of the connection and the token providers redact credentials.

## v0.2.1: safety fixes - 2026-12-06

This release fixes two ways the package could quietly change data in your Zendesk account.

### Writes are no longer retried automatically.

Before, a response timeout or certain SSL errors could make the package send createTicket(), createAnonymousRequest(), updates, deletes and uploads up to three times, which could create duplicate tickets. Now only reads (GET/HEAD) are retried, after a connection error or a 408, 419 or 504 response, at most twice. Every write is sent once.

Who is affected: applications that counted on the package to resend failed writes.

What to do: catch ZendeskException on writes. After a timeout the write may or may not have happened, so check before you send it again. withoutRetries() keeps working but now only affects reads.

### createOrUpdateUser() no longer sends role unless you pass one.

It used to always send role: end-user. Zendesk matches users by email, so calling it with an agent's email address demoted that agent to end user. New users still become end users by Zendesk's default.

Who is affected: code that relied on this call to set an existing user back to end-user.

What to do: pass role: UserRoles::EndUser explicitly where you want that.

## v0.2.0: ticket management, ticket-scoped operations and safe retries - 2026-12-05

This release adds authenticated ticket management, operations on a single ticket, user lookups and a way to send state-changing requests without automatic retries. It also contains breaking changes; read "Upgrading" before you update.

### Added

- Separate anonymous and authenticated clients behind an injectable `ZendeskClientFactory` contract, so authentication never leaks into an anonymous request.
- Ticket management: `createTicket()`, `findTicket()`, `listTickets()` (cursor and offset pagination), `updateTicket()` and `deleteTicket()`.
- `ticket($id)`, which returns a `ZendeskTicket` with `find()`, `update()`, `delete()`, `recipients()` and `findComment()`.
- `recipients()`: the email addresses of the requester, CCs and followers. Users are loaded in batches of 100, and each address is trimmed, validated and lowercased.
- `findComment()`: the newest comment with an exact body, optionally also with a given ID.
- `findUser()`, `currentUser()` and `UserResponse::isActiveAgent()`.
- `withoutRetries()`: runs a callback with automatic retries switched off, so a create or update is not resent after a lost response. Replacement factories support it by implementing `ControlsRetries`.
- Explicit anonymous and authenticated attachment uploads.
- Request locale, custom fields, ticket forms, request type, extra attributes and `urgent` priority.
- Package configuration with connection and response timeouts and OAuth, basic or automatic authentication.

### Fixed

- The config file is loaded and can be published.
- Ticket attachment tokens are sent under `comment.uploads`.

### Upgrading

- **Failures throw.** Helpers throw `ZendeskException`, with the original error as `getPrevious()`, instead of returning `null`.
- **Instance methods.** Methods on `AlexanderPoellmann\LaravelZendesk\Zendesk` are instance methods. Use `zendesk()`, dependency injection or the `AlexanderPoellmann\LaravelZendesk\Facades\Zendesk` facade.
- **Constructor.** If you construct `Zendesk` yourself instead of resolving it from the container, pass the new action dependencies.
- **Unchanged.** `services.zendesk.*` configuration still works as a fallback, and `uploadAttachment()` is still an anonymous upload.

See the [README](https://github.com/AlexanderPoellmann/laravel-zendesk#readme) for usage and [CHANGELOG.md](https://github.com/AlexanderPoellmann/laravel-zendesk/blob/main/CHANGELOG.md) for details.
