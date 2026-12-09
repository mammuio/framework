# Mammu Cloud & Deploy *(Planned)*

> [!NOTE]
> Mammu Cloud and Deploy automation are **planned** future horizons. No cloud or deployment orchestration code exists in this repository yet.

## Vision

Mammu Cloud aims to provide repeatable, self-hosted deployment automation and an optional managed hosting layer tailored for PHP and FrankenPHP worker applications.

## Planned Capabilities

- **Self-Hosted Deployments**: Automated provisioning and zero-downtime rollouts for FrankenPHP worker mode, queue workers, and scheduler processes.
- **Sizing Engine**: Resource recommendations based on `Monitor` telemetry (throughput, memory footprint, worker concurrency).
- **Managed Hosting** *(optional)*: Turnkey hosting for Mammu applications with built-in observability, backups, and scaling.

## Architectural Boundary

- `mammu/framework` must remain **vendor-neutral** and deployable on any standard PHP/FrankenPHP infrastructure (bare metal, Docker, Kubernetes, PaaS) without requiring Mammu Cloud.
