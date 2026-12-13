# XboardPlus — development build

New editable panel UI with clean installation and audited backend fixes. This is an in-progress distribution; full product workflows and deployment verification remain required.

## Local setup
PHP 8.2+, Composer and SQLite/MySQL are required. Redis and queue workers are required for production node synchronization, Horizon and traffic jobs.

1. `composer install`
2. Copy `.env.example` to `.env`; configure database/cache/Redis/mail.
3. Create `database/database.sqlite` if using SQLite.
4. `php artisan key:generate`
5. `php artisan plus:install your-email@example.com` (prompts for a new password)
6. `php artisan serve` — user portal `/`, administrator `/admin`.

No historical database dump, users, orders, nodes, payment accounts or credentials are imported. The local SQLite database contains only migrations and system templates until installation creates your administrator.

## Validation
Run `php vendor/phpunit/phpunit/phpunit` for application tests (isolated in-memory SQLite), and `php tests/security-regressions.php` for the standalone security regressions. Run `composer validate` and `composer audit --locked` for dependency checks.

The dependency lock targets PHP 8.2 compatibility. Windows dependency installation requires `--ignore-platform-req=ext-pcntl --ignore-platform-req=ext-posix` because Horizon uses Linux process extensions. This does not make Horizon or the production WebSocket workers supported on Windows. Install normally on the target Linux host with the required extensions, Redis, and queue workers.

Backend checks do not replace live payment, Redis/WebSocket, Linux runtime, and MySQL concurrency acceptance tests. No UI changes were made during the final code verification pass.

## Current limitations
The new interface implements login, overview, resource listings, search, account password change and a JSON resource editor. Guided forms, subscription purchase/checkout, ticket conversations, settings screens and all protocol flows need further implementation and end-to-end QA. It must not yet be deployed as a finished replacement.

Original MIT license retained in LICENSE. See NOTICE.md.

## Optional Linux integration tests

`php vendor/phpunit/phpunit/phpunit -c phpunit.integration.xml` runs against real MySQL/MariaDB, Redis and database queues without the ordinary suite's global job mock. Configure database credentials through a private `.env`; the database must be named `xboardplus_integration` and must be disposable. This suite runs `migrate:fresh` on that database; an application guard rejects other database names. It verifies actual traffic jobs, Redis operations and simultaneous cancellations in separate PHP processes. It is excluded from the default SQLite suite.

## Checkout and payment compatibility

Apply the new checkout-attempt and installation-lock migrations before starting workers. Checkout reserves the first payment method per order. Repeated successful requests return the encrypted cached result; concurrent in-progress requests receive a conflict. A timed-out/crashed gateway attempt is not retried automatically because the provider may already have created a session. Reconcile with the provider and process its verified callback, or cancel an unpaid order and create a new one only after confirming its payment state. Do not manually clear reservations to retry an uncertain charge.

All fulfillment callback results must include an integer `total_amount` in panel minor units. CoinPayments uses the signed raw POST body and configured original currency. MGate requires a provider-confirmed status field, success value, currency, and minor-unit `total_amount` contract; it refuses checkout until these settings are configured. No MGate status code is assumed. Its TLS peer/host verification remains enabled.

Releases use explicit `XBOARDPLUS_VERSION` metadata and manual reviewed installation. No official XboardPlus release feed is configured; checks do not query upstream Xboard commits or execute update shell commands. Live payment sandboxes and production TLS transports remain separate acceptance work.
