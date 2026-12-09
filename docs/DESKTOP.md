# Mammu Desktop *(Planned)*

> [!NOTE]
> Mammu Desktop is a **planned** future product. No desktop application code exists in this repository yet.

## Vision

Mammu Desktop is a local, multi-platform developer companion and runtime manager designed to simplify running, inspecting, and debugging Mammu applications without manual server or container setup.

## Planned Capabilities

- **Project & Runtime Manager**: Start, stop, and inspect local Mammu applications in traditional PHP or FrankenPHP worker mode (`php framework start` integration).
- **Local Services**: Manage local database, Redis, queue workers, and scheduler processes from a unified UI.
- **Watch / Observability Inspector**: View structured logs, traces, metrics, and `Monitor` diagnostics locally.
- **Database & Queue Explorer**: Inspect migrations, queued jobs, outbox records, and scheduled tasks.

## Architectural Boundary

- `mammu/framework` must remain **100% usable standalone** via CLI and standard web servers without requiring Mammu Desktop.
- Desktop will consume framework-exposed CLI commands and opt-in diagnostic endpoints rather than coupling to internal framework state.
