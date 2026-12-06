# Changelog

All notable changes to `laravel-zendesk` will be documented in this file.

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
