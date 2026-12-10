# Mammu Roadmap

Updated 2026-12-09. This roadmap separates implemented capabilities, outstanding validation and planned APIs. The
`0.1.x` series is published on [Packagist](https://packagist.org/packages/mammu/framework); the current checkout
prepares the next patch release. Public planning is tracked here and through
[GitHub Issues](https://github.com/mammuio/framework/issues).

## Current baseline

- Foundation, dependency injection, configuration, execution lifecycle and request scopes.
- HTTP, routing, controllers, outbound requests and API documentation.
- Database CRUD, transactions, dialects, models, query building and hydration.
- Cache, Queue/Outbox, Events, Scheduler, Monitor, CLI and application skeleton.
- CloudStorage, Device and Webview ports completed; actual optional SDK integrations require consumer validation.
- Realtime and Operations primitives implemented; integrated production validation remains separate.
- Provider-neutral AI HTTP and local model-storage primitives implemented; provider adapters, agents and MCP remain planned.
- Isolated Composer consumer installation and bounded MySQL Monitor/Outbox proofs passed.

See [compatibility](COMPATIBILITY.md) and [homologation evidence](HOMOLOGATION.md) for the tested boundaries. Existing
checks do not establish production readiness.

## Current releases

The Model/Database acceptance work for generated and supplied primary keys, dialect-aware locks and atomic counters is
complete. [`mammuio/framework`](https://github.com/mammuio/framework) is public, `0.1.0` is tagged, and the package is
available from Packagist. Patch releases continue to require the quality gates and package/distribution review; they
do not by themselves establish production certification.

## Continue development through the first consumer

1. Follow [MIGRATION.md](MIGRATION.md) in a separate consumer copy/branch. Validate authentication/authorization,
   account and flag creation, counter changes, transaction rollback, job retry/idempotency and sequential worker
   isolation. Keep consumer business rules in the consumer.
2. Record each observed framework gap with a minimal reproduction and acceptance criteria. Prioritize migration
   blockers over adding optional modules.
3. Continue CP-08-T04 against the database, runtime and optional integrations used by the consumer. Explicitly record
   environments that have not been tested.
4. Use consumer feedback and backward-compatibility policy to plan subsequent `0.x` releases.

## Follow-up Model APIs

| Task | Status | Priority | Scope | Dependency |
| --- | --- | --- | --- | --- |
| CP-08-T06 | Implemented | P2 | Atomic increment/decrement with bound values, conditional predicates and affected-row count; no preliminary read. | Existing Database/Model core |
| CP-08-T07 | Planned | P2 | Atomic insert-or-report-unique-conflict API; true when inserted, false on the defined conflict, exceptions for other failures. Final API name remains to be decided. | CP-07-T03 |

These improvements do not block the initial migration unless a concrete consumer correctness requirement raises their
priority. A general SQL expression API is not required for the initial counter operations. Conflict handling must not
hide unrelated data errors and does not replace correct primary-key handling.

## Remaining homologation: CP-08-T04

Still in progress: PHP minimum-version execution, Redis, wider server-driver coverage, FPM/FrankenPHP ZTS, integrated
failure recovery, concurrency, load and soak. Follow [HOMOLOGATION.md](HOMOLOGATION.md) for evidence and benchmark
prerequisites. Completion of a local CLI suite does not close these items.

## Later ecosystem expansion

After stabilizing the first consumer, reassess scope and sequence using migration feedback rather than fixed calendar
promises:

- [Mammu Desktop](DESKTOP.md): local runtime and project management.
- Watch: integrated observability interface.
- Intelligence and MCP: provider adapters, agent and LLM workflow primitives.
- [Mammu Cloud / Deploy](CLOUD.md): deployment automation and optional hosting.

These remain planned. See [MODULES.md](MODULES.md) for the module inventory.
