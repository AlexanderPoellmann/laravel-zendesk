# Changelog

All notable changes to `laravel-zendesk` will be documented in this file.

## 2026-09-25

### Added

- Separate anonymous and authenticated Zendesk clients behind an injectable client-factory contract.
- Explicit anonymous and authenticated attachment-upload helpers.
- Ticket list, find, update, and delete helpers for backend/Filament integrations.
- Richer ticket response data and cursor/offset pagination metadata for ticket lists.
- Support for request locale, custom fields, ticket forms, request type, extra attributes, and `urgent` priority.
- Real package configuration with HTTP connection/response timeouts and OAuth/basic/automatic authentication selection.
- A Pest test suite covering client isolation, payloads, error propagation, uploads, CRUD, config fallback, and package registration.
- GitHub Actions for the supported PHP/Laravel matrix and code-style checks.
- PHPStan/Larastan configuration, contributing guidelines, and a security policy.

### Changed

- Creation payloads preserve additional comment fields, including private-comment visibility, while keeping explicit body/upload values authoritative.
- Malformed ticket-list entries raise an exception instead of being silently discarded.
- Authentication selection honours `services.zendesk.auth` when the package authentication setting is unset.
- Scoped service registration uses Laravel's automatic constructor injection.
- **Breaking:** helper operations now throw `ZendeskException` on failure instead of returning `null`.
- **Breaking:** methods on `AlexanderPoellmann\LaravelZendesk\Zendesk` are instance methods; use `AlexanderPoellmann\LaravelZendesk\Facades\Zendesk` for static facade syntax.
- API failures now throw `ZendeskException` with the upstream exception retained instead of silently returning `null`.
- Ticket attachment tokens are correctly nested under `comment.uploads`.
- `organization_id` response fields are typed as integers where appropriate.
- The Composer `Zendesk` alias now points to a real Laravel facade.
- Existing `services.zendesk.*` configuration remains available as a backwards-compatible fallback.
- `uploadAttachment()` remains anonymous for backwards compatibility; new code should prefer the explicit upload methods.

### Removed

- The unused `ServiceMethods` enum.
