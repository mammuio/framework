# PortalPass migration and rollback

Mammu is available from [Packagist](https://packagist.org/packages/mammu/framework) as stable `0.1.x` releases. The Composer package lives at the repository root, and `packages/framework/` contains source rather than an independent Composer manifest. Mammu is distributed under the MIT license. Review [compatibility](COMPATIBILITY.md) before selecting modules. Bounded MySQL Monitor/Outbox proofs have passed; Redis, the wider server matrix and FrankenPHP ZTS load validation remain pending. Installation success alone does not establish production readiness.

## Local development checkout

Use a separate copy or branch of the consumer. Preserve its current `composer.json`, `composer.lock`, configuration and deployment artifact. Do not edit the live PortalPass application as part of framework installation.

Merge these entries into the consumer's Composer manifest, replacing the path with the absolute path of this checkout:

```json
{
    "repositories": [
        {
            "type": "path",
            "url": "/absolute/path/to/mammu",
            "options": {
                "symlink": true,
                "versions": {"mammu/framework": "0.1.1-dev"}
            }
        }
    ],
    "require": {
        "mammu/framework": "0.1.1-dev"
    }
}
```

The version override identifies this local candidate without tagging a release or changing global minimum stability. Run `composer update mammu/framework --with-dependencies` and review the lock diff. A symlink reflects source changes immediately: pin and preserve the evaluated checkout, and never point a production deployment at a mutable development tree. A consumer lock alone does not freeze symlinked source.

For a fresh development smoke application, copy `skeletons/default/` outside this repository, add the path repository above and replace its `^0.1` requirement with `0.1.1-dev`. Run `composer install --no-dev`. From that directory, `php -S 127.0.0.1:8080 index.php` serves the classic entrypoint; request `GET /v1/runtime`. For FrankenPHP use the supplied Caddyfiles after installing that runtime separately. See the [skeleton](../skeletons/default/README.md).

## Select runtime dependencies

Dependencies of Mammu's `require-dev` are not installed into consumers. Install only the packages needed by selected modules:

| Module | Consumer requirements |
| --- | --- |
| Core HTTP/runtime/models | PHP >=8.2; PDO and the appropriate driver for database operations |
| Default outbound HTTP | ext-curl |
| CLI | symfony/console (^6.4, ^7.0 or ^8.0) |
| Database migrations and module installation | robmorgan/phinx ^0.16 |
| Cache | psr/simple-cache ^3.0, symfony/cache ^6.4, symfony/lock ^6.4 |
| Scheduler | dragonmantank/cron-expression ^3.5; Queue dependencies for durable dispatch |
| Redis-backed services | A compatible Redis client/extension and configured server; validate the selected adapter |

Run `vendor/bin/framework doctor` and `vendor/bin/framework module:list` after installing CLI dependencies. Configure `config/framework.php`, or set `MAMMU_CONFIG` to a configuration file path; the skeleton uses `config.php`, so pass that path explicitly for CLI commands. See [console configuration](CONSOLE.md) and [Monitor installation](MONITOR.md). Schema installation and migrations are explicit deployment operations; review generated SQL and back up affected tables before running them. Automatic Monitor migration remains disabled by default.

## Adapt PortalPass in a separate migration change

Inventory actual PortalPass calls before replacing imports; this guide does not assert that PortalPass has been migrated.

| Legacy surface | Mammu adaptation |
| --- | --- |
| PSF global configuration | Inject `Foundation\ConfigRepository`; optional `LegacyPsfBridge::bind()` is explicit and must be reset when its lifecycle ends. It does not alias every legacy PSF method. |
| Static Connect / database access | Inject `Database\ConnectionManager`; register it with the application for execution cleanup. |
| Model globals | Construct and inject `Model\ModelContext`; inject database access into controllers. |
| Request and response termination | Run handlers inside `Runtime\Application::run()`; responses and `HttpResponseException` replace process termination. |
| Outbound Request failures | Catch transport `RuntimeException`; inject transport/tracking as needed. `Http::request()` is deprecated. |
| Static Monitor | Obtain `Application::monitor()` or inject a Monitor instance. |
| UUID default | `Support\Uuid::generate()` now uses v7; request `v4()` or `generate(4)` where the existing contract requires v4. |
| CloudStorage | Construct with the existing aws config array and optional Monitor. Calls no longer take a connection; errors propagate as exceptions. Install aws/aws-sdk-php or inject the operation callable. |
| Device | Construct Support\Device, then call getInfo(); install jenssegers/agent or inject a parser. No agent state persists across calls. |
| Webview | Construct with path/template, then pass renderize() output to a Response. It returns a string. Templates receive $data and execute on every render; paths must stay inside the template directory. |

Use top-level imports under `Mammu\`; preserve existing database columns, API keys, environment variables and protocol fields. Existing `mammu_monitor_*`, Queue and migration names are external contracts, not automatic rename targets. Consult [COMPATIBILITY.md](COMPATIBILITY.md) for public compatibility boundaries and runtime limitations.

Create an explicit service lifecycle: application configuration and factories may persist; request/auth state and job context must be reset per execution. Register resettable database services with `Application::registerResettable()`. Do not bind consumer request state to application singletons. Validate authenticated and anonymous requests sequentially in the same worker, transaction rollback after failures, representative HTTP/database flows, job retry/idempotency, and telemetry failure behavior. The framework suite covers its boundaries, not consumer business logic.

## Rollback procedure

1. Stop routing traffic to the candidate and stop its Queue/Scheduler processes before restarting the previous deployment. Avoid two versions consuming the same queue concurrently.
2. Restore the saved consumer code, configuration, `composer.json` and `composer.lock`; run `composer install` from that lock or restore the complete previous deployment artifact. Restore the previous runtime entrypoint and restart persistent workers to discard loaded classes and OPcache state.
3. Keep existing business tables and external contracts unchanged during the first migration. Framework rollback does not reverse schema changes. Restore a database backup or use a separately reviewed backward migration only when required and authorized; do not automatically drop Monitor/Queue tables or pending jobs.
4. Verify health, login/authorization, read/write flows and queue processing against the previous release. Preserve sanitized diagnostic evidence and record the candidate revision and failure before retrying.

A release/tag and production approval are separate from this local packaging task. Optional SDK and real-backend validation remain tracked in CP-04-T01 and CP-08-T04.
