# Compatibility & Worker Isolation

This document summarizes runtime compatibility, persistent-worker isolation guarantees, and known limitations for **Mammu** (`0.1.0` candidate).

## 1. PHP & Runtime Support

- **PHP**: `>= 8.2` (validated on PHP `8.4.23` with strict types `declare(strict_types=1)` and PHPStan level 6).
- **Classic Mode (FPM / CLI)**: Supported via `Mammu\Runtime\Application::run()` and `skeletons/default/index.php`.
- **Persistent Worker Mode (FrankenPHP)**: Supported via `Mammu\Runtime\FrankenPhpRuntime::run()` and `skeletons/default/worker.php`.
  - Executes bounded request loops (`maxRequests`, default `500`) with `gc_collect_cycles()` between iterations.
  - Retires the worker immediately if request cleanup throws a `Throwable`, preventing incomplete state from serving subsequent requests.

## 2. Persistent Worker Isolation Guarantees

The following isolation boundaries are enforced and covered by unit and integration tests (`tests/Unit/Runtime/` and `tests/Integration/WorkerIsolationTest.php`):

- **Execution & Superglobals**: `Execution::run()` restores `$_ENV` and clears `Execution::current()` and `RequestScope::active()` in `finally`.
- **Container Scopes**: `Container::scoped()` services and `ResettableInterface` instances registered on the active `Execution` are reset after each request.
- **Output Buffering & Exceptions**: `Application::run()` discards partial output buffers on unhandled exceptions, never calls `die` or `exit`, and returns a controlled `500` JSON response when `settings.debug` is `false`.
- **HTTP Auth State**: `Router::$auth` is reset to `[]` in `finally` at the end of every `Application::run()`.
- **Database Transactions**: `ConnectionManager::reset()` rolls back any uncommitted transactions left open by a request.
- **Cache**: Execution-scoped `Cache` instances clear their in-memory entries on `reset()`, while process-scoped stores persist across requests as configured.
- **Monitor**: `Monitor` operates per instance (`DEC-011`), flushes request telemetry at the end of each `Application::run()`, and resets its request ID and execution state between runs.

## 3. Known Limitations & Pending Homologation

- **Optional Support Utilities**: CloudStorage, Device and Webview are ported with injected boundaries and deterministic tests. Install the chosen optional SDK/parser explicitly. Actual AWS/R2, SMTP and user-agent SDK integrations still require consumer validation.
- **Real drivers**: MySQL 8.4.13 / PHP 8.4.23 CLI NTS passed the isolated Monitor proof (migrations, sink, Reader, rollup, retention, request identity/exception isolation) and the transactional Outbox proof (relay, worker subprocess, retries, idempotency and shared filesystem cache).
- **Pending extended homologation (`CP-08-T04`)**: Redis, PostgreSQL/SQL Server servers, PHP 8.2 execution, real FPM/FrankenPHP ZTS and load/soak remain unvalidated. Simulated worker isolation tests do not establish server-runtime certification.

Detailed runtime evidence and unexecuted acceptance cases are tracked in [HOMOLOGATION.md](HOMOLOGATION.md).
