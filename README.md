# Mammu

Mammu is a modular PHP framework for HTTP applications, persistent workers, databases, queues, realtime and
observability. The Composer package is `mammu/framework`, and the public source repository is
[`mammuio/framework`](https://github.com/mammuio/framework).

## Status

The initial `0.1.0` public release is being prepared. No stable tag or Packagist release has been published yet.
Implemented capabilities include the core framework, Realtime and Operations primitives, and provider-neutral AI
building blocks. Existing tests and bounded infrastructure proofs do not establish production certification; see
[compatibility](docs/COMPATIBILITY.md) and [homologation evidence](docs/HOMOLOGATION.md) for the tested boundaries.

## Requirements

- PHP 8.2 or newer;
- Composer 2.x;
- Additional extensions and packages only when required by the selected optional modules.

See [the migration guide](docs/MIGRATION.md) for the optional dependency matrix.

## Installation

After `v0.1.0` is published, install the package with:

```bash
composer require mammu/framework:^0.1
```

Until the release is available, use the local path-repository instructions in [docs/MIGRATION.md](docs/MIGRATION.md).

## Included capabilities

- Application lifecycle, dependency injection, configuration and request/execution scopes;
- HTTP routing, controllers, outbound requests and API documentation;
- Database CRUD, transactions, dialects, models, query building and hydration;
- Cache, Queue/Outbox, Events and Scheduler;
- Monitor telemetry, operations and realtime/presence primitives;
- Provider-neutral AI HTTP and local model-storage primitives; agent workflows and MCP are not implemented;
- Console commands, Phinx integration and a default application skeleton.

See [the module inventory](docs/MODULES.md) for implementation boundaries and optional integrations.

## Application skeleton

The [default skeleton](skeletons/default/README.md) contains classic and FrankenPHP worker entrypoints, a minimal
controller and reference configuration. Its `mammu/framework:^0.1` constraint targets the public `0.1.x` releases.

## Documentation

- [Architecture](docs/ARCHITECTURE.md)
- [Modules](docs/MODULES.md)
- [Console](docs/CONSOLE.md)
- [Monitor](docs/MONITOR.md)
- [Compatibility](docs/COMPATIBILITY.md)
- [Migration and rollback](docs/MIGRATION.md)
- [Roadmap](docs/ROADMAP.md)
- [Contributing](CONTRIBUTING.md)
- [Security](docs/SECURITY.md)

## Development

```bash
composer install
composer format
composer check
```

`composer check` runs formatting verification, PHPStan and the Pest test suite. Report issues through
[GitHub Issues](https://github.com/mammuio/framework/issues).

## License

Mammu is distributed under the [MIT License](LICENSE).
