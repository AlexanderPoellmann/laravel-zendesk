# Contributing

Contributions are welcome. Please open an issue first for larger changes, so we can agree on the approach before you write the code.

## Setup

You need PHP 8.4 or later and Composer.

```bash
git clone https://github.com/AlexanderPoellmann/laravel-zendesk.git
cd laravel-zendesk
composer install
```

The tests run against [Orchestra Testbench](https://packages.tools/testbench) and fake every request to Zendesk, so you need neither a Laravel app nor a Zendesk account. One test connects to a closed port on `127.0.0.1` to check a real cURL error; it needs no network access.

## Checks

Run these before you open a pull request; CI runs the same:

| Command | What it does |
|---|---|
| `composer test` | Runs the Pest test suite. |
| `composer analyse` | Runs PHPStan (level 8) with Larastan. |
| `composer format` | Fixes the code style with Laravel Pint. `composer format:test` only reports. |

Add or update tests for every change in behaviour. Do not add entries to the PHPStan baseline; fix the error instead.

## Commits

Use [Conventional Commits](https://www.conventionalcommits.org/en/v1.0.0/), for example:

```
feat(tickets): add a brand to ticket data
fix(uploads): reject a missing file before sending it
docs: explain anonymous request verification
```

Mark breaking changes with `!` after the type or scope (`feat(api)!: …`) and explain them in the commit body.

## Pull requests

- Open pull requests against `main`.
- Keep one topic per pull request.
- Update `README.md`, and `UPGRADING.md` for breaking changes. `CHANGELOG.md` is written when a release is published; do not edit it in your pull request.
- Report security problems privately as described in [SECURITY.md](SECURITY.md), not in a pull request.
