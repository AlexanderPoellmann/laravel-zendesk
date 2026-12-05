# Changelog

All notable changes to `laravel-zendesk` will be documented in this file.

## v0.2.0 - 2026-12-05

### Added

- Separate anonymous and authenticated Zendesk clients behind an injectable client-factory contract.
- Explicit anonymous and authenticated attachment-upload helpers.
- Ticket list, find, update, and delete helpers for backend/Filament integrations.
- Richer ticket response data and cursor/offset pagination metadata for ticket lists.
- `ticket($id)` returns a `ZendeskTicket` with `find()`, `update()`, `delete()`, `recipients()` and `findComment()` for one ticket.
- `recipients()` returns the email addresses of a ticket's requester, CCs and followers as `TicketRecipients`, loading users in batches of 100.
- `findComment()` finds the newest comment with a given body, and optionally a given ID, as `CommentResponse`.
- `findUser()` and `currentUser()` look up a user and the user the credentials belong to.
- `UserResponse::isActiveAgent()` tells whether a user is an active, unsuspended agent or admin.
- `withoutRetries()` runs a callback with the clients' automatic retries switched off, so a state-changing request is not resent after a lost response. The callback receives the `Zendesk` instance to make its calls through.
- `Contracts\ControlsRetries`, which a replacement client factory implements to support `withoutRetries()`.
- Support for request locale, custom fields, ticket forms, request type, extra attributes, and `urgent` priority.
- Real package configuration with HTTP connection/response timeouts and OAuth/basic/automatic authentication selection.
- A Pest test suite covering client isolation, payloads, error propagation, uploads, CRUD, config fallback, and package registration.
- GitHub Actions for the supported PHP/Laravel matrix and code-style checks.
- PHPStan/Larastan configuration, contributing guidelines, and a security policy.

### Changed

- **Breaking:** helper operations now throw `ZendeskException` on failure instead of returning `null`.
- **Breaking:** methods on `AlexanderPoellmann\LaravelZendesk\Zendesk` are instance methods; use `AlexanderPoellmann\LaravelZendesk\Facades\Zendesk` for static facade syntax.
- `Zendesk` takes more constructor dependencies. This matters only if you construct it yourself instead of resolving it from the container.
- API failures now throw `ZendeskException` with the upstream exception retained instead of silently returning `null`.
- The default client factory installs the upstream retry decision behind a switch that `withoutRetries()` controls. The retry rules themselves are unchanged.
- Creation payloads preserve additional comment fields, including private-comment visibility, while keeping explicit body/upload values authoritative.
- Malformed ticket-list entries raise an exception instead of being silently discarded.
- Authentication selection honours `services.zendesk.auth` when the package authentication setting is unset.
- Scoped service registration uses Laravel's automatic constructor injection.
- `organization_id` response fields are typed as integers where appropriate.
- The Composer `Zendesk` alias now points to a real Laravel facade.
- Existing `services.zendesk.*` configuration remains available as a backwards-compatible fallback.
- `uploadAttachment()` remains anonymous for backwards compatibility; new code should prefer the explicit upload methods.

### Fixed

- The package configuration file is loaded and can be published with the `laravel-zendesk-config` tag.
- Ticket attachment tokens are correctly nested under `comment.uploads`.
- `authenticate()` no longer stays in effect after a call to one of the package's own methods. Before, `authenticate()->createTicket(…)` left the mark set, so the next raw-client call, such as `requests()->create(…)`, was sent with the agent's credentials instead of anonymously. The next call on the instance now always uses up the mark.

### Removed

- The unused `ServiceMethods` enum.
