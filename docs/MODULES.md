# Mammu Modules

This document classifies Mammu modules by their actual implementation status. Optional SDK integrations and production
runtime homologation are separate from the availability of framework primitives.

## Implemented (`packages/framework/src/`)

| Module | Namespace | Status | Notes |
| :--- | :--- | :--- | :--- |
| Foundation | `Mammu\Foundation` | Implemented | `ConfigRepository`, `Container`, `Application`, `ErrorHandler`, `LegacyPsfBridge` |
| Runtime | `Mammu\Runtime` | Implemented | `Execution`, `RequestScope`, `ResettableInterface`, `FrankenPhpRuntime` |
| Enum | `Mammu\Enum` | Implemented | Backed enums for database drivers, HTTP methods, status codes and related contracts |
| Support | `Mammu\Support` | Implemented | Validation, text/format/time helpers, JWT/UUID, HTTP utilities, Email, CloudStorage, Device and Webview; optional SDKs require consumer validation |
| Http | `Mammu\Http` | Implemented | `Router`, `Request`, `Response`, `Cors`, `RouteCacheManager`, `ControllerBase`, `ApiDocsGenerator` |
| Database | `Mammu\Database` | Implemented | `ConnectionManager`, CRUD, dialects, `PhinxEnvironments`, `PhinxCli` |
| Model | `Mammu\Model` | Implemented | `Model`, `ModelQuery`, `QueryBuilder`, hydrators, serializers and attributes |
| Monitor | `Mammu\Monitor` | Implemented | Telemetry, sinks, rollups, retention, notifications, `MonitorApi` and CLI; extended homologation remains separate |
| Operational observability | `Mammu\Operations\ObservabilityApi` | Implemented | Read-only Queue, Scheduler and Events state with health alerts; see [Observability](OBSERVABILITY.md) |
| Cache | `Mammu\Cache` | Implemented | PSR-16 cache, adapters, atomic helpers and locks |
| Queue | `Mammu\Queue` | Implemented | Queue stores, Outbox, isolated worker and CLI; backend validation is documented in homologation evidence |
| Events | `Mammu\Events` | Implemented | Typed dispatcher, registry and Outbox fan-out |
| Scheduler | `Mammu\Scheduler` | Implemented | Schedule, calendar, history, tasks and CLI |
| Realtime | `Mammu\Realtime` | Implemented | Transports, channel authorization, JWT, presence and lightweight client examples; integrated production validation remains separate |
| Operations | `Mammu\Operations` | Implemented | Opt-in operations service, authorization, audit primitives and alert evaluation; routes are not registered automatically |
| AI | `Mammu\Ai` | Initial primitives | Provider-neutral HTTP client, pinned local model storage and `ai:models`; provider adapters, agents and MCP are not implemented |
| Module & Console | `Mammu\Module`, `Mammu\Console` | Implemented | Module registry, console runner, service startup and `bin/framework`/`bin/phinx` |

## Planned (Not Yet Implemented)

- **Watch**: integrated observability user interface.
- **Intelligence & MCP**: provider adapters, agent workflows and Model Context Protocol primitives.
- **Desktop & Cloud**: see [DESKTOP.md](DESKTOP.md) and [CLOUD.md](CLOUD.md).
