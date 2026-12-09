# PSF Legacy Codebase Audit (`CP-01`)

> Read-only audit of `.old/` (PSF — Porglin System Framework, tag reference `0.1.1`) conducted on `2026-12-07`.

## 1. Executive Summary

The legacy PSF repository in `.old/` contains a **working, tested PHP 8.1+ API framework** split across two architectural layers:

1. **Legacy Core Layer** (`settings.php`, `enum/`, `helpers/`, `utils/`, `database/`, `model/`, `http/`, `monitor/`): relies on static `\PSF::config()` / `\PSF::getConfig()` global state, constants (`DR`, `ROOT`, `PSF_PROJECT_ROOT`, `PSF_MANAGED_RUNTIME`), a global `explodeException()` function, and direct `new $class()` instantiation.
2. **Modern Runtime & Subsystem Layer** (`Runtime/`, `Module/`, `Console/`, `Queue/`, `Scheduler/`, `Events/`, `Cache/`): written with strict OOP, explicit `ResettableInterface` / `RequestScope` / `Execution` lifecycles, `ConfigKeys::camelize()` compatibility, and extensive Pest tests (`887+` passing tests documented in `.old/docs/evolucao/STATUS.md`).

### Key Findings & Corrections to Initial Assumptions

- **Realtime (Mercure / SSE / WebSockets)**: **Does NOT exist** in `.old/src/`. Confirmed in `.old/docs/evolucao/STATUS.md` (`Etapa 06` was never started). Must not be treated as an existing module to port; moved to future roadmap (`CP-08`).
- **DI Container**: **Does NOT exist** in `.old/src/`. `CP-02` will introduce a lightweight PSR-11-compatible (or minimal) container alongside `Config` while providing a compatibility shim for `\PSF::config()` if needed during PortalPass migration.
- **Skeleton**: **Does NOT exist** as a standalone `skeleton/` package in `.old/`; only `examples/runtime/` exists (`Caddyfile.classic`, `Caddyfile.worker`, `bootstrap.php`, `worker.php`, `index.php`, `config.php`).
- **Minimum PHP Version**: `.old/composer.json` requires `php >= 8.1` (uses enums, `readonly` properties, `match`, `WeakMap`). Mammu targets **`php >= 8.2`** (or `>= 8.1` if PortalPass runtime requires it — tracked in `DECISIONS.md`). Note that local dev tooling (`symfony/console v8.2`) resolved under PHP `8.4.23`.

---

## 2. Complete Component Inventory

| Directory / File | Namespace | Files | Quality / Era | Functional Status |
| :--- | :--- | :--- | :--- | :--- |
| `.old/settings.php` | Global (`PSF`, `Psf`, `explodeException`) | 1 | Legacy procedural/static | Functional, global state & `die` |
| `.old/bin/` (`bootstrap.php`, `psf`, `phinx`) | Global | 3 | Mixed (modern `psf` + legacy `phinx`) | Functional |
| `.old/phinx.php` | Global | 1 | Legacy adapter | Functional |
| `src/enum/` | `Psf\Enumerators` | 5 | Modern PHP 8.1 backed enums | Functional (`DBDriver`, `HTTPMethod`, `HttpStatusCode`, `HTTPBodyEncoded`, `Protocol`) |
| `src/helpers/` | `Psf\Helper` | 11 | Mostly legacy static + modern `ConfigKeys` | Functional (`Apis`, `CheckFields`, `ConfigKeys`, `Device`, `Format`, `IP`, `Miscellaneous`, `Text`, `TimeZone`, `UUID`, `Valid`) |
| `src/utils/` | `Psf\Utils` | 5 | Legacy static/OOP | Functional (`APCU`, `CloudStorage`, `Email`, `JWT`, `Webview`) |
| `src/database/` | `Psf\Database` | 16 | Legacy CRUD + Modern Dialects & Phinx CLI | Functional (MySQL, PostgreSQL, SQLite, SQL Server; cursors & lifecycle hardened) |
| `src/model/` | `Psf\Model` | 21 | Mixed (Legacy `Model`, `ModelQuery` + Modern `QueryBuilder`, `MetadataCache`, Attributes) | Functional (`ModelQuery::dump()` has `die;`) |
| `src/http/` | `Psf\Http` | 12 | Mixed (Legacy `Router`, `Http` + Modern `Response`, `RequestParser`, `Cors`) | Functional (`Router::handle()` has `die;` on docsapi fallback) |
| `src/monitor/` | `Psf\Monitor` | 35 | Modern, comprehensive | Functional (HTTP + execution telemetry, DatabaseSink, Rollup, Pruner, Watermark, Notifiers, API, 10 migrations) |
| `src/Runtime/` | `Psf\Runtime` | 5 | Modern, strict | Functional (`Execution`, `Application`, `FrankenPhpRuntime`, `RequestScope`, `ResettableInterface`) |
| `src/Module/` | `Psf\Module` | 2 | Modern, strict | Functional (`Module`, `Registry`) |
| `src/Console/` | `Psf\Console` | 4 | Modern, strict | Functional (`Runner`, `Doctor`, `ModuleList`, `ModuleInstall`) |
| `src/Queue/` | `Psf\Queue` | 36 | Modern, strict | Functional (Sync, MySQL, Redis, Outbox, Relay, Controls, Worker, 6 commands, 7 migrations) |
| `src/Scheduler/` | `Psf\Scheduler` | 10 | Modern, strict | Functional (Calendar, History, Override, Task, Scheduler, CLI, 1 migration) |
| `src/Events/` | `Psf\Events` | 6 | Modern, strict | Functional (Typed events, Dispatcher, Sync/Queue/Outbox fan-out) |
| `src/Cache/` | `Psf\Cache` | 6 | Modern, strict | Functional (PSR-16, Null/Array/APCu/Redis/MySQL, locks, 1 migration) |

---

## 3. Dependency Map

```text
Level 0 (Zero internal dependencies):
  ├── Enumerators (DBDriver, HTTPMethod, HttpStatusCode, HTTPBodyEncoded, Protocol)
  └── Runtime\ResettableInterface, Runtime\RequestScope

Level 1 (Config & Helpers):
  ├── Config / Bootstrap (replaces settings.php \PSF)
  ├── Helpers (ConfigKeys, CheckFields, Format, Text, UUID, Valid, TimeZone, Device, IP, Apis, Miscellaneous)
  └── Utils (JWT, APCU, Email, CloudStorage, Webview)

Level 2 (Database & Core HTTP Primitives):
  ├── Database\Dialect\*  ──> Enumerators\DBDriver
  ├── Database\PhinxEnvironments, PhinxCli ──> Enumerators\DBDriver, Config
  ├── Http\Response, RequestParser, Cors ──> ConfigKeys
  └── Http\Http, Request, RouteCacheManager ──> Enumerators, Monitor (optional hook), Config

Level 3 (Database CRUD, Models & Routing):
  ├── Database\Connect, Read, Create, Update, Delete ──> DialectFactory, Config, Monitor
  ├── Model\* ──> Database\Connect, DialectFactory, Helpers\UUID, Config
  ├── Http\Router, ApiDocsGenerator ──> CheckFields, Http, Response, Cors, RouteCacheManager, Monitor, RequestScope
  └── Model\ControllerBase ──> Connect, RequestParser, Utils\JWT

Level 4 (Observability & Runtime Execution):
  ├── Monitor\* ──> Database\Dialect\*, Enumerators\DBDriver, Helper\ConfigKeys, Utils\Email, Config
  └── Runtime\Execution, Application, FrankenPhpRuntime ──> Connect, Http\*, Monitor

Level 5 (Platform Subsystems):
  ├── Cache\* ──> DialectFactory, Monitor, Runtime\ResettableInterface, PhinxEnvironments
  ├── Queue\* ──> Connect, DialectFactory, Runtime\*, PhinxEnvironments
  ├── Scheduler\* ──> Queue\*, PhinxEnvironments, Config
  ├── Events\* ──> Queue\*, Config
  ├── Module\Registry ──> Monitor, Queue, Scheduler, Events, Cache
  └── Console\Runner, Doctor, Module* ──> PhinxCli, Runtime\*, Monitor, Module\Registry, Queue\Command, Scheduler\Command
```

### Key Coupling Observations
- `Database` CRUD and `Http` call `Monitor` directly via static methods (`Monitor::query(...)`, `Monitor::exception(...)`, `Monitor::external(...)`). Breaking hard coupling via an optional telemetry/event hook or keeping `Monitor` in the core package avoids circular package splits.
- Almost every module reads `\PSF::config(...)` or `\PSF::getConfig()`. Replacing direct `\PSF` calls with an injected `ConfigRepository` (plus a thin static facade/shim for legacy compatibility) decouples configuration from global state.

---

## 4. Third-Party Dependencies & Licenses

From `.old/composer.json`:

| Package | Version | License | Usage | Status for Mammu |
| :--- | :--- | :--- | :--- | :--- |
| `symfony/console` | `^6.4 \|\| ^7.4 \|\| ^8.0` | MIT | CLI Runner & commands | Keep (`require`) |
| `symfony/event-dispatcher` | `^6.4 \|\| ^7.4 \|\| ^8.0` | MIT | Console events | Keep (`require`) |
| `spatie/ignition` | `^1.11` | MIT | Dev error page (`settings.php`) | Optional / dev or suggest |
| `jenssegers/agent` | `^2.6` | MIT | User-agent detection (`helpers/Device.php`) | Keep optional or require if PortalPass uses `Device` |
| `psr/simple-cache` | `^3.0` | MIT | `Cache` PSR-16 contract | Keep (`require` or `suggest`) |
| `robmorgan/phinx` | `^0.16` | MIT | Migrations & CLI | Keep (`suggest` or `require` for PortalPass) |
| `dragonmantank/cron-expression` | `3.5.0` | MIT | `Scheduler` cron parsing | Keep (`suggest`) |
| `symfony/cache` | `^6.4` (or `^6.4 \|\| ^7.4 \|\| ^8.0`) | MIT | `Cache` adapters | Keep (`suggest`) |
| `symfony/lock` | `^6.4` (or `^6.4 \|\| ^7.4 \|\| ^8.0`) | MIT | `Cache` locks | Keep (`suggest`) |
| `aws/aws-sdk-php` | optional | Apache-2.0 | `Utils\CloudStorage` (R2/S3) | Keep (`suggest`) |

All third-party dependencies use permissive licenses (MIT / Apache-2.0). Mammu is distributed under the MIT license following the owner's approval in `DEC-002`. The historical `.old/` checkout is not distributed, and its historical license notice is not Mammu's public distribution license.

---

## 5. Persistent Worker (FrankenPHP) Risks Identified

1. **Global `PSF` state & constants (`settings.php`)**: `PSF::$config` is a mutable static array; `ROOT`, `DR`, `Psf` are global constants; `Ignition::register()` must stay disabled in worker mode.
2. **Static `Router::$auth`**: Shared static property reset manually in `Application::run()`. Must move to request-scoped context while preserving compatibility if PortalPass reads `Router::$auth`.
3. **Hard terminations (`die` / `exit`)**:
   - `settings.php` (`PSF::init` when `!PSF_MANAGED_RUNTIME`)
   - `Router::handle()` (`docsapi` endpoint calls `die;` when `!RequestScope::active()`)
   - `ModelQuery::dump()` (calls `die;`)
   - `Http` helper methods (verify and route through `HttpResponseException` in managed mode)
4. **Superglobal coupling**: `ControllerBase`, `Router`, `RequestParser`, `Response::emit()` read `$_SERVER`, `$_GET`, `$_POST`, `php://input` directly. Needs a `Request` abstraction or clear boundary reset.
5. **Static PDO / table / column caches (`Connect`)**: `Connect::$connect`, `$tables`, `$columnsCache`, `$validatedAt` already have `validateConnections()` and `cleanupConnections()`, which must be preserved and covered by isolation tests.
6. **APCu on local Herd PHP 8.4.23**: `.old/docs/evolucao/STATUS.md` notes a local segfault in `apcu_clear_cache()` under Herd PHP 8.4.23; `phpunit.xml` sets `apc.enable_cli=0` during default test runs.
7. **Non-standard naming in legacy modules**: Legacy classes use `snake_case` or mixed abbreviations (`loggin`, `getColunsForTable`, `base64urlDescode`, `docFieldTemplate.phtml`) and next-line or mixed brace styles. These are standardized to `camelCase` + English + same-line braces during porting, with public adaptation guidance in [MIGRATION.md](MIGRATION.md).

---

## 6. Recommended Porting Sequence

Derived strictly from the Level 0 -> Level 5 dependency graph:

1. **CP-02 (Foundation)**: Config repository + legacy `PSF` shim, Lightweight Container, Error/Exception handling, Runtime lifecycle (`Execution`, `RequestScope`, `ResettableInterface`, `Application`, `FrankenPhpRuntime`), Enumerators, Core Helpers (`ConfigKeys`, etc.).
2. **CP-03 (Core)**: HTTP (`Response`, `RequestParser`, `Cors`, `Http`, `HttpResponseException`, `Request`, `RouteCacheManager`, `Router`, `ApiDocsGenerator`), Database (`Dialect\*`, `Connect`, `Read`, `Create`, `Update`, `Delete`, `PhinxEnvironments`, `PhinxCli`), Model (`Attributes\*`, `MetadataCache`, `QueryBuilder`, `ModelHydrator`, `QueryHydrator`, `ModelSerializer`, `ReferenceResolver`, `ModelQuery`, `Model`, `ControllerBase`), Remaining Helpers & Utils (`JWT`, `Valid`, `CheckFields`, `UUID`, `Format`, `Text`, `Email`, `CloudStorage`, `APCU`, `Device`, `IP`, `TimeZone`, `Apis`, `Miscellaneous`, `Webview`).
3. **CP-04 (Subsystems)**: Monitor/Observability (`monitor/`), Cache (`Cache/`), Queue & Outbox (`Queue/`), Events (`Events/`), Scheduler (`Scheduler/`). *(Realtime deferred to CP-08 as it does not exist in `.old/`)*.
4. **CP-05 (CLI & Skeleton)**: Module Registry (`Module/`), Console Runner & Commands (`Console/`, `bin/framework`, `bin/phinx`), Minimal App Skeleton (`skeletons/default/` derived from `examples/runtime/`).
5. **CP-06 (Validation)**: Full unit, integration, worker-isolation, static analysis (`phpstan`), and formatting (`php-cs-fixer`) validation.
6. **CP-07 (PortalPass Ready)**: Path-repository packaging, migration guide, compatibility shims, rollback guide, `0.1.0` candidate.

## Monitor installer dependency validation (2026-12-07)

Phinx 0.16.12 was added as a development dependency for real migration tests;
consumer installation remains optional (`composer suggest`). `composer licenses`
and installed manifests confirm MIT licensing for Phinx and the ten newly resolved
transitive packages: CakePHP chronos/collection/core/database/datasource/event/utility,
league/container, psr/clock and symfony/config. Package reference:
[robmorgan/phinx](https://packagist.org/packages/robmorgan/phinx).
The development lock currently targets the host PHP 8.4 environment; this does not
establish PHP 8.2 compatibility for the development toolchain. Runtime minimum-version
validation remains part of CP-06.
