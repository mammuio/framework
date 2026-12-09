# Mammu Default Application Skeleton

Minimal application template supporting both classic PHP (FPM/CLI/FrankenPHP classic) and persistent FrankenPHP worker mode.

## Structure

- `bootstrap.php`: Loads `ConfigRepository` from `config.php` and returns a configured `Mammu\Runtime\Application` instance.
- `config.php`: Application configuration (`environment`, `settings.controllers`, `settings.cors`).
- `index.php`: Classic request-per-process entrypoint.
- `worker.php`: Persistent FrankenPHP worker entrypoint using `RouteCacheManager` and `FrankenPhpRuntime`.
- `Caddyfile.classic` / `Caddyfile.worker`: Reference FrankenPHP server configurations.
- `controllers/ExampleController.php`: Sample versioned controller (`GET /v1/runtime`, `POST /v1/runtime`).

## Local installation

The `^0.1` constraint targets public `0.1.x` releases. Until `v0.1.0` is published, use [the migration guide](../../docs/MIGRATION.md) to configure a local path repository with the `0.1.0-dev` candidate and review the optional module dependencies.
