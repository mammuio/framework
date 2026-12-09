# Mammu Architecture (`CP-01`)

This document defines the initial target architecture derived from the audit of `.old/` ([docs/AUDIT.md](AUDIT.md)).

## 1. Repository & Package Structure

Because the legacy PSF modules are tightly interconnected around database, runtime, and observability hooks, `v0.1.0` uses a **single Composer package rooted at the repository**, with source under `packages/framework/src/`:

```text
mammu/
├── packages/framework/src/
│   ├── Foundation/        # Config, Container, Application bootstrap, ErrorHandler
│   ├── Runtime/           # Execution, RequestScope, ResettableInterface, FrankenPhpRuntime
│   ├── Enum/              # Backed enums (DBDriver, HttpMethod, HttpStatusCode, etc.)
│   ├── Support/           # Standardized helpers and optional integrations
│   ├── Http/              # Request, Response, Router, Cors, RouteCache, ApiDocs
│   ├── Database/          # ConnectionManager, dialects, CRUD, Phinx integration & commands
│   ├── Model/             # Model, QueryBuilder, Hydrator, Serializer, Attributes, ControllerBase
│   ├── Monitor/           # Observability, sinks, rollups, retention, notifiers, MonitorApi
│   ├── Cache/             # PSR-16 cache, adapters and locks
│   ├── Queue/             # Stores, Outbox, worker and commands
│   ├── Events/            # Typed Dispatcher, Registry, Outbox fan-out
│   ├── Scheduler/         # Schedule, Calendar, History, Task, Commands
│   ├── Realtime/          # Transports, authorization, JWT and presence
│   ├── Operations/        # Opt-in operations, audit and alert primitives
│   ├── Ai/                # Provider-neutral HTTP and model-storage primitives
│   ├── Module/            # Module metadata & Registry
│   └── Console/           # Runner, Doctor and module commands
├── bin/                   # Composer executable proxies
├── skeletons/
├── tests/
│   ├── Unit/
│   └── Integration/
└── docs/
```

> Directories are created **only** as modules are ported (no empty placeholders).

## 2. Namespaces & Identity Centralization

- Root Composer package: `mammu/framework`
- Root PHP namespace: `Mammu\` (mapping to `packages/framework/src/` in root `composer.json`)
- All internal framework classes use `PascalCase` filenames and `Mammu\<Module>\<Class>` namespaces.
- Legacy compatibility aliases/shims (e.g., `PSF::config()` bridge or optional class aliases if needed for PortalPass) are isolated in a dedicated compatibility layer. Public adaptation and compatibility guidance lives in [MIGRATION.md](MIGRATION.md) and [COMPATIBILITY.md](COMPATIBILITY.md).

## 3. Service Scopes (Traditional PHP & FrankenPHP)

Every service in Mammu belongs to an explicit lifecycle scope:

| Scope | Lifetime | Examples | Rules |
| :--- | :--- | :--- | :--- |
| **Application** | Process / Worker boot | `ConfigRepository`, `Container` definitions, compiled route table, `Module\Registry` | Immutable after `boot()` / `warmup()`. Never holds user/request state. |
| **Worker** | Worker process lifetime | Persistent PDO connections (`Connect`), Redis connections, `Monitor` sink connection | Validated/reconnected via `Execution` lifecycle; transactions always rolled back on cleanup. |
| **Request / Execution** | Single HTTP request or CLI/Job execution | `Request`, `Response`, `AuthContext`, `RequestScope`, `Monitor` per-request buffer, `Router` instance | Created per request/execution and explicitly reset in `finally` via `ResettableInterface`. |
| **Job** | Single Queue job execution | `JobContext`, `Payload`, scoped resettables | Isolated inside `Execution::run()` or isolated child process (`job-process.php`). |

## 4. Configuration & Container Design (`CP-02`)

- `ConfigRepository` replaces mutable global `PSF::$config` with dot-path / nested key access (`get('settings.cache.enabled')`) and `ConfigKeys::camelize()` normalization.
- `Container` provides lightweight PSR-11-style service registration (`bind`, `singleton`, `scoped`, `instance`, `make`), supporting `ResettableInterface` cleanup for `scoped` services at the end of every `Execution`.
- `LegacyConfigBridge` (optional during PortalPass migration) delegates `PSF::config()` / `PSF::getConfig()` to the active `ConfigRepository` without maintaining divergent state.

## 5. Error Handling & Security Boundaries

- No `die` or `exit` inside library code; HTTP early exits use `HttpResponseException`, and fatal worker cleanup failures propagate to `FrankenPhpRuntime` to retire the worker safely.
- Debug details are suppressed unless `settings.debug === true`.
- `MonitorApi` and administrative endpoints remain opt-in and protected by explicit authentication/scope boundaries.
