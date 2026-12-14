# Contributing to API Endpoints Plugin

## Development Setup

```bash
git clone https://github.com/markus-michalski/osticket-api-endpoints.git
cd osticket-api-endpoints
composer install
```

## Requirements

- PHP 8.3, 8.4 or 8.5
- osTicket 1.18.x (for integration testing)
- Composer

## Code Style

- **Language:** PHP 8.3+
- **Standard:** PSR-12, checked by PHPCS (`phpcs.xml.dist`)
- **Comments:** English
- **Testing:** PHPUnit 11 with PHP 8 attributes (`#[Test]`, `#[CoversClass]`, `#[DataProvider]`); doc-comment annotations are not used. The suite fails on deprecations and skipped tests and must pass in any order (`vendor/bin/phpunit --order-by=random`)

## Architecture

Signal-based plugin architecture — no core modifications required:

```
plugin.php                    # Plugin metadata
class.ApiEndpointsPlugin.php  # Plugin class: signal, routes, create handler, upgrade
config.php                    # Settings and the API key permission table
lib/                          # Routes, handlers, controllers, services, enums
controllers/                  # Entry points for leftover scripts of old versions (answer 404)
openapi.yaml, docs/           # API reference
tests/                        # Unit, Integration, Smoke, Release and PHPStan helpers
```

The plugin is installed and released from the `osticket-plugins` monorepo
(`/include/plugins/api-endpoints`); `plugin.php` and the README link there. This
repository is where it is developed and tested.

### Adding a New API Endpoint

1. Add the route in `lib/ApiEndpointRoutes.php` and its handler in `lib/ApiEndpointHandlers.php`
2. Put the logic in a controller or service under `lib/`
3. Add a permission column to `lib/Enums/Permission.php` if the endpoint needs its own
4. Write the tests first (unit or integration), then a smoke test for the real route
5. Document the endpoint in `openapi.yaml` and `CHANGELOG.md` (under `[Unreleased]`)

## Testing

There is no PHP on the host: run the commands below in a container, for example
`docker run --rm -u "$(id -u):$(id -g)" -v "$PWD":/app -w /app php:8.3-cli vendor/bin/phpunit`.

```bash
# Run all tests
./vendor/bin/phpunit

# Run specific test file
./vendor/bin/phpunit tests/Unit/SomeTest.php

# With coverage
./vendor/bin/phpunit --coverage-text
```

### Smoke test against a real osTicket

`tests/Smoke` installs osTicket 1.18.5 and this working tree as plugin in Docker
and calls the ticket endpoints over HTTP. It needs Docker with Compose v2 and
`composer install`.

```bash
# PHP 8.3 (default); 8.4 and 8.5 work the same
tests/Smoke/run.sh
tests/Smoke/run.sh 8.4

# Through Composer
composer test:smoke -- 8.4
```

The stack has no fixed names and no published ports, and it is removed after the
run. `SMOKE_KEEP=1` keeps it (for looking around; remove it with
`docker compose -p <project> down -v`), `SMOKE_PROJECT=<name>` sets the compose
project name.

### Static analysis and code style

```bash
# PHPStan (level 6, phpstan.neon.dist); downloads osTicket 1.18.5 to .osticket/
# first, because PHPStan reads osTicket's classes from it
composer analyse

# PSR-12 (phpcs.xml.dist); cs:fix corrects what can be corrected automatically
composer cs
composer cs:fix
```

Existing PHPStan findings are listed in `phpstan-baseline.neon`; new code must not
add to it. After fixing a listed finding, regenerate the baseline with
`vendor/bin/phpstan analyse --generate-baseline phpstan-baseline.neon`.

### Release ZIP

`composer check:release` builds the release ZIP from `.releaseinclude` and
compares it with the files under version control, without the development files
listed in `tests/Release/check-zip.sh`. A new runtime file must be added to
`.releaseinclude` (a directory entry ships everything in it).

## CI

GitHub Actions on push/PR to main: `composer audit`, PHP syntax check and PHPUnit
on PHP 8.3, 8.4 and 8.5, PHPStan and PHPCS, the smoke test against osTicket
1.18.5 on the same PHP versions, and package validation with the release ZIP
check. Actions are pinned to commit SHAs; Dependabot updates them and the
Composer development dependencies weekly.

## Commits

Use [Conventional Commits](https://www.conventionalcommits.org/):

```
feat: add new API endpoint
fix: correct a bug
docs: update documentation
refactor: restructure code
test: add or modify tests
```

## Pull Requests

1. Create a feature branch from `main`
2. Make your changes
3. Ensure all tests pass
4. Open a PR with a clear description

## License

GPL-2.0, compatible with osTicket core.
