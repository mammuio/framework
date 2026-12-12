# Changelog

All notable changes to Mammu will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [0.1.5] - 2026-12-12

### Fixed
- The scheduler and queue observability panel read the whole history on every call (in production, ~10 million rows examined per `Scheduler\Observer::occurrences()` call over a 44 thousand row table). `tasks()` now aggregates the 24-hour window with one row per occurrence (attempts summarised by a `LATERAL` lookup instead of a join that multiplied rows) and resolves "last occurrence" and "last finished attempt" per task from that window, falling back to an indexed per-task lookup only for tasks that did not run in it (daily, weekly). `occurrences()` pages first and fetches the latest attempt of only the returned rows. `Queue\Observer::queues()` limits `lastSuccessAt` to the last 24 hours. Regression test `tests/Integration/SchedulerObserverWindowTest.php`.
- Import order in `Database/ConnectionManager.php` (lint).

### Changed
- `Queue\Observer::queues()` reports `lastSuccessAt = null` for a queue with no successful attempt in the last 24 hours (it used to scan every attempt ever recorded).

### Upgrade notes
- Run the scheduler and queue installers (or your deployment's equivalent) once: new migrations add `idx_scheduler_window (scope, scheduled_at, id)` on `mammu_scheduler_occurrences` and `idx_queue_attempt_started (started_at)` on `mammu_queue_attempts`. Without them the panel still works, only slower.
- Retention of scheduler/queue tables is not part of this release.

## [0.1.4] - 2026-12-10

### Fixed
- `ModelQuery::paginator()` threw a `TypeError` under `strict_types` when `page` or `limit` came straight from the query string (always a string), breaking every paginated endpoint that did not cast them first (for example `GET /v1/chat`). It now accepts `int|string`, casts to integer. Regression test in `tests/Unit/Model/ModelQueryTest.php`.

### Upgrade notes
- No schema or API change; existing integer calls behave exactly as before.

## [0.1.3] - 2026-12-10

### Fixed
- The Monitor never recorded queries: `Read`, `Create` (`insert` and `batch`), `Update` (`update` and `atomicUpdate`) and `Delete` did not call `Monitor::queryStart()` / `queryEnd()`, so every request reported `0` queries. They now run through `ConnectionManager::executeTimed()`, which records the SQL and duration (also when the statement fails). Attach the Monitor with `ConnectionManager::setMonitor($application->monitor())`; without one nothing is measured and there is no overhead. Regression test `tests/Unit/Database/QueryTelemetryTest.php`.

### Upgrade notes
- No schema change. Call `$context->connections->setMonitor($application->monitor())` once when building the application (the consumer owns the `ConnectionManager`), otherwise queries stay unrecorded.
- `Monitor::user()` only receives what the `verifyAuth` callable returns (`true` or an object). A verifier that returns `true` must call `$monitor->user($user)` itself, or requests are stored without a user.

## [0.1.2] - 2026-12-10

### Upgrade notes
- Run `bin/framework monitor:install` (or your deployment's equivalent) once: migration `20261211000001` adds `client_errors` to `mammu_monitor_rollups`. Until it runs, rollups and reads keep working and report `clientErrors` as `0`.
- Operational reads need no new schema: they use the existing Queue, Scheduler and Outbox tables.

### Added
- Monitor rollups count weighted 4xx responses (`client_errors`); `Reader::routes()` and the other rankings return `clientErrors` and `clientErrorRate`, and `throughput()` returns `clientErrors`, so 401/403/404/422 stop being invisible next to 5xx.
- `Mammu\Operations\ObservabilityApi` (see `docs/OBSERVABILITY.md`): one read-only, route-free API for queue, scheduler and event state with prioritized health alerts, extensible with `addSection()` / `addCheck()`. `Mammu\Events\Observer` (catalog, async listener delivery, correlation trace, outbox backlog) and `Events\Registry::describe()`.
- `Mammu\Queue\Observer` and `Mammu\Scheduler\Observer`: read-only operational views (queue backlog, worker liveness, per-job outcomes with exact p50/p95, stuck jobs, scheduler liveness, per-task next/last run, duration and lateness). No payloads are ever returned.
- `settings.monitor.ignoreRoutes`: glob patterns of matched route patterns the Monitor never records (e.g. `system/monitor/*`), so dashboard polling stops inflating request aggregates.

### Fixed
- Queue job subprocesses created the Monitor without the database connections, so no job execution was ever recorded (`Database 'monitor' not found`, swallowed as best effort). `job-process.php` now passes `db` and the environment.

## [0.1.1] - 2026-12-09

### Fixed
- Mercure Realtime transport now includes `channel` and `topics` in the published JSON payload so SSE clients can route messages to the originating topic.

## [0.1.0] - 2026-12-09

### Fixed
- Scheduler publication always failed with `Job name/version not registered`: `History` built its transactional `Outbox` on an empty queue `Registry`. `History::open()` now receives the consumer's job registry from `Scheduler` and passes it to the `Outbox`. Regression test `tests/Integration/SchedulerPublicationTest.php` (needs a disposable MySQL: `MAMMU_TEST_MYSQL_PORT`, `MAMMU_TEST_MYSQL_PASSWORD`; skipped otherwise).
- `make:migration-from-model` no longer relies on a Phinx utility that is unavailable across all `0.16` releases.
- `bin/framework` and `bin/phinx` derived the consumer project root from the Composer proxy's un-normalized `vendor/bin/../autoload.php`, so `dirname($autoload, 2)` resolved to `vendor/bin` and the project's `config.php` was never found (empty configuration, modules reported as disabled). The path is now resolved with `realpath()`.

### Changed
- **Breaking (pre-release):** config keys read by the framework are camelCase, as the coding standard says: `settings.verifyauth` → `settings.verifyAuth` (Router) and the `aws` storage keys `account_id`/`access_key_id`/`access_key_secret` → `accountId`/`accessKeyId`/`accessKeySecret` (`CloudStorage`). Consumers rename the keys in their `config.php`.
- **Breaking (pre-release):** every framework table, index and migration is now prefixed `mammu_` instead of `psf_` (`mammu_queue_*`, `mammu_scheduler_*`, `mammu_monitor_*`, `mammu_exec_*`, `mammu_cache`, `mammu_events`), and the migration classes/files moved from `Psf*` to `Mammu*`. Phinx tracks migrations by version, so an existing install only needs its tables and indexes renamed (`RENAME TABLE psf_x TO mammu_x`, `ALTER TABLE ... RENAME INDEX`); no data changes. Regression test: `tests/Unit/TablePrefixTest.php`.
- `queue:work` and its job subprocess accept a ZTS PHP CLI (FrankenPHP images ship only ZTS). The worker is a single-threaded CLI supervisor with one subprocess per job, so the thread-safe build changes nothing; `pcntl` stays optional. Verified inside a FrankenPHP 8.5 ZTS container without `pcntl`.

### Added
- `Cache::add()` (set if absent), `Cache::pull()` (atomic read-and-delete for one-time codes) and `Cache::increment()` (fixed-window counter), all atomic across processes through the lock store; `Cache::version()`, `bump()` and `versioned()` for group invalidation without tags; `Cache::remember()` takes `$staleSeconds` to serve the last good copy when the producer fails. Tests in `tests/Unit/Cache/CacheTest.php`.
- Realtime for browser/Expo clients over Mercure (SSE): `SubscriberTokenIssuer` + `ChannelPolicyInterface` issue a short-lived subscriber JWT limited to the channels the application's policy allows (denied channels are reported); `RealtimeJwtService` takes an optional `issuer` (`iss`) and `audience`; with an audience it issues the RFC 9068 access token (`typ: at+jwt`, `aud`, `sub`, `client_id`, `jti`, `authorization_details`) that the current Mercure hub (FrankenPHP 1.14+ with an `issuer` block) requires, otherwise the legacy `mercure` claim as before; `BroadcastRealtimeTransport` publishes to several transports at once (e.g. Pusher + Mercure while migrating), tolerating a failing leg and failing only when all fail. Tests in `tests/Unit/Realtime/RealtimeTest.php`.
- `Support\CloudStorage` accepts an optional `endpoint` (with path-style addressing) to talk to another S3-compatible server, such as a local MinIO used to exercise uploads and workers for real; R2 stays the default.
- `Mammu\Ai` (provider-neutral building blocks for AI workloads): `ModelStore` (manifest of pinned HTTPS model files with SHA-256, atomic download via temporary file, `status()`/`verify()`; a file that fails the checksum is never left in place), `HttpClient` (single outbound client for external AI providers: timeout, bounded response size, retry with exponential backoff on transport errors/429/5xx, HTTPS only, `offline` switch for tests) and the `ai:models status|fetch` command (`Mammu\Ai\Console\ModelsCommand`, registered by consumers through `settings.console.commands`). Tests: `tests/Unit/Ai`.
- Module dependency preflight: `Module` declares the Composer packages it needs (package => class it provides), `Module::missingPackages()` reports what is absent, `module:list` shows the exact `composer require` command in the diagnostic, and `module:install` refuses to start and prints that command instead of failing with a generic exception. Declared for `monitor`, `queue`, `scheduler` and `cache`.
- Model atomic increment/decrement (`CP-08-T06`): `ModelQuery::increment()` and `decrement()` using single-statement `col = col + :amount` (no preliminary read), returning affected row count. Validates numeric amounts, maps property names to columns, preserves soft-delete filter, rejects unsafe query states (JOIN, LIMIT, OFFSET, no predicates), and supports conditional updates. 19 tests covering basic operations, validation, soft-delete, float amounts, multi-row updates, concurrent increments, column mapping, and orWhere predicates.
- Transactional Outbox application example with an idempotent consumer, repeatable cache invalidation and four local integration tests. Includes an isolated MySQL Compose profile and executable producer/relay/subprocess/retry/concurrent-worker proof with shared filesystem cache (CP-04-T06).
- Local Composer path/symlink installation guide for the 0.1.0 candidate, consumer dependency matrix and PortalPass rollback procedure; explicit distribution archive exclusions and isolated consumer smoke validation (CP-07-T01).
- Queue CLI (`CP-05-T01`, partial): status, isolated worker, outbox install/relay/manifest/control commands registered with injected configuration, early option/evidence validation and per-execution worker cleanup. MySQL/Redis stores now carry authority configuration through controlled publication, binding and receipt deletion. Real-backend validation remains pending.
- Scheduler CLI (`CP-05-T01`, partial): `scheduler:list`, `scheduler:run --dry-run`, durable publication and cooperative `scheduler:work`, with injected configuration, per-execution reset and option validation. Scheduler now validates the injected Queue configuration and forwards database settings to History. Real-backend publication validation remains pending.
- Initial repository structure, Git configuration, and Composer tooling (`CP-00`).
- Continuity and task-tracking system under `.project/` and `AGENTS.md` / `CLAUDE.md`.
- Coding standards, vision, security baseline, legacy audit (`docs/AUDIT.md`), and target architecture (`docs/ARCHITECTURE.md`) (`CP-00`, `CP-01`).
- Foundation layer (`CP-02`): `ConfigRepository`, `LegacyPsfBridge`, `Container` (transient/singleton/scoped), `ErrorHandler`, `Enum\*`, `Support\ConfigKeys`, and `Runtime\*` (`Execution`, `RequestScope`, `ResettableInterface`, `Application`, `FrankenPhpRuntime`) with Pest unit tests.
- Core HTTP, Database Dialects, and Support primitives (`CP-03` Increment 1): `Response`, `HttpResponseException`, `RequestParser`, `Cors`, `Http`, `RouteCacheManager`, `Router`, `Database\Dialect\*` (`MySqlDialect`, `PostgreSqlDialect`, `SqlServerDialect`, `SqliteDialect`, `DialectFactory`), `Support\Jwt`, and `Support\Uuid`.
- Enforced top-level `use` class imports via PHP-CS-Fixer (`global_namespace_import` / `fully_qualified_strict_types`), upgraded `Support\Uuid` to RFC 9562 UUID v7 by default, and ported Database `ConnectionManager`, `Create`, `Read`, `Update`, `Delete`, and `PhinxEnvironments` (`CP-03` Increment 2).
- Core Support helpers (`CP-03` Increment 3, `CP-03-T04`): `Valid`, `Text`, `Format`, `TimeZone`, `CheckFields`, `Miscellaneous`, and `Apcu`, with English validation messages, typed APIs, and Pest coverage (49 tests, 226 assertions). External-service utilities (`Email`, `CloudStorage`, `Ip`, `Apis`, `Device`, `Webview`) remain tracked against their infrastructure dependencies.
- Model layer (`CP-03-T03`): Attributes, `MetadataCache` (in-process + optional APCu with `clearCache()` compatibility), explicit `ModelContext`, `ReferenceResolver`, `QueryBuilder`, `ModelQuery`, `QueryHydrator`, `ModelHydrator`, `ModelSerializer`, `Model`, `ModelTrait`, `EnumTrait`, and `Http\ControllerBase` with injected `ConnectionManager`; `ModelQuery::dump()` no longer terminates the process. Fixtures and Pest suites cover metadata, serialization, query building, soft deletes, hydration, joins, and transactions (suite total: 109 tests, 514 assertions).
- Outbound HTTP and API docs (`CP-03-T01`): `Request` builder with injectable `HttpTransportInterface`/`CurlTransport`, JSON/URL-encoded/multipart bodies, timeouts, `rawBody()`, optional `track()` hook, and `RequestResult`; deprecated `Http::request()` compatibility shim. `ApiDocsGenerator` builds JSON and a self-contained English HTML playground, and `Router` serves `settings.docsapi` routes (optional Basic Auth) through `Http::send()` without `echo`/`die`. Coverage in `RequestTest` and `ApiDocsGeneratorTest` (109 tests, 514 assertions).
- Database core closure (`CP-03-T02`): `PhinxEnvironments` covered for SQLite/MySQL/PostgreSQL/SQL Server, legacy numeric drivers, aliases, defaults and invalid configs. `PhinxCli`, Phinx commands, `bin/phinx` and `phinx.php` moved to `CP-05-T01` (`DEC-009`). Suite now at 116 tests, 534 assertions.
- External utility clients (`CP-03-T05`, partial): `Support\Ip` (client IP detection + optional ipwho.is geolocation with documented fallback) and `Support\Apis` (BrasilAPI holidays, CNPJ, CEP, banks and taxes), both using injectable `HttpTransportInterface` and covered by `IpTest`/`ApisTest`. `Email`, `CloudStorage`, `Device` and `Webview` remain deferred by their infrastructure dependencies (`DEC-008`). Suite now at 126 tests, 569 assertions.
- Monitor core (`CP-04-T01`, partial): instance-scoped `Monitor` facade with HTTP and execution lifecycles, sampling, in-memory event buffer, APCu/file circuit breaker, SQL normalization, safe external targets, exception descriptions, `MissingTable` hints, dedicated PDO `Connection`, `psf_monitor_*` schema contract, and transactional `DatabaseSink`. `Runtime\Application` owns the monitor, boots/flushes it per run and records uncaught exceptions; `Http\Router` accepts an optional monitor for request id headers, route/user context and controller exceptions. No static `PSF`/`Connect` state, `die`/`exit` or shutdown functions (`DEC-011`). Monitor tests and `ApplicationMonitorTest` added; suite now at 372 tests, 1123 assertions.

- Monitor maintenance/read increment (`CP-04-T01`, partial): validated hourly rollups, watermark, batched retention, aggregate Reader, opt-in MonitorApi, and notification rules/channels. Stateful notifier instances are discarded between requests; command/job alerts retain explicit executionKinds opt-in. Added API validation and notifier isolation coverage. Full suite: 410 tests, 1251 assertions. Installer, migrations, maintenance report, email channel and CLI remain pending.
- Monitor schema installation (`CP-04-T01`, partial): injected Installer and ten Phinx migrations with separate `psf_monitor_migrations` history; optional AutoMigrator uses a nonblocking local lock and retries the telemetry batch once. Automatic DDL remains off by default and is refused in production or when the Monitor environment is unspecified. Phinx is a development dependency and optional consumer suggestion; all newly added dependencies are MIT. Real SQLite migration, idempotency, lock contention and retry tests pass. Full suite: 421 tests, 1293 assertions. See `docs/MONITOR.md` and DEC-012.

- Monitor Queue integration: `bootJob(JobContext)` preserves persisted attempt identity and correlation, records job outcomes independently of command monitoring, and resets state between attempts. Queue subprocesses now use this entry point instead of passing mismatched arguments to `bootExecution`.

- Optional CLI foundation (`CP-05-T01`, partial): instance-based Module registry, isolated Console Runner, explicit configuration bootstrap and Composer `bin/framework`; `doctor`, `module:list`, `module:install` and five Monitor commands with injected configuration. Application commands support optional Monitor telemetry after cleanup; tests cover SQLite installation/maintenance, persistent command isolation, cleanup retirement and local diagnostics. Queue/Scheduler/Phinx adapters and `start` remain pending. See `docs/CONSOLE.md`.

- Complete optional Support utilities: instance-based Device, R2 CloudStorage with injected operations, and repeatable Webview rendering with buffer cleanup.
