# Mammu Vision

Mammu is a modular PHP framework and developer ecosystem evolving from PSF (Porglin System Framework).

## Immediate Goal (v0.1.0)

Deliver an independent, standardized and tested framework that can guide real-world evolution through its first
consumers. The initial public release does not imply production certification for every supported integration.

## Ecosystem Pillars

The core framework must remain usable standalone without requiring any higher-level product:

- **Framework**: Modular HTTP, routing, database, models, migrations, cache, queue, scheduler, events and observability.
- **CLI & Runtime**: Unified application lifecycle (`php framework start`), supporting traditional PHP and FrankenPHP persistent workers.
- **Watch / Observability** *(planned interface)*: Structured logs, traces, metrics and runtime diagnostics.
- **Desktop** *(planned)*: Local multi-platform runtime and project manager.
- **Intelligence & MCP**: Provider-neutral AI HTTP/model-storage primitives are implemented; provider adapters, agent workflows and Model Context Protocol support are planned.
- **Cloud / Deploy** *(planned)*: Self-hosted deployment automation, sizing engine and optional managed hosting.

Only components explicitly implemented in this repository are available today. Public planning is tracked in
[docs/ROADMAP.md](ROADMAP.md) and [GitHub Issues](https://github.com/mammuio/framework/issues).
