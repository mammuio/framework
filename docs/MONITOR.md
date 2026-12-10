# Monitor installation and lifecycle

The Monitor is optional and disabled by default. Its services use injected configuration;
telemetry belongs to the current request or execution and is reset on completion.
`Runtime\Application` owns its Monitor instance. `Reader` and `MonitorApi` provide
read access; the API registers no routes and is disabled by default. Applications
must enforce authentication and authorization when exposing it.

## Installing the schema

Install the optional `robmorgan/phinx` dependency (`^0.16`) in the consuming application.
Mammu includes it as a development dependency to test the actual migrations.

```php
use Mammu\Monitor\Config;
use Mammu\Monitor\Installer;

$monitorConfig = Config::fromRepository($application->config());
$dbConfigs = $application->config()->get('db', []);
$installer = new Installer($monitorConfig, $dbConfigs);
$installer->install();
$installed = $installer->isInstalled();
```

Run installation explicitly during deployment with database DDL permissions.
The installer runs only the bundled Monitor migrations, recording their versions
in `mammu_monitor_migrations`. It leaves the application's `phinxlog` untouched.
The ten table names, column names, migration versions and `PsfMonitorCreate*`
migration classes preserve the legacy database/migration contract. Existing
installations require their corresponding migration history; the installer does
not infer or adopt manually created tables.

Installation is repeatable after a successful run. Partial schema creation after
a DDL failure may require operator repair, depending on the database's transaction
support. Explicit installation does not use the automatic migration lock; serialize
deployments at the application level.

## Optional automatic installation

`settings.monitor.autoMigrate` defaults to `false`. When explicitly set to `true`,
a failed database telemetry write checks whether the schema is missing and tries
installation before retrying that batch once. Other sinks do not trigger schema
changes. Schema-check failures follow the circuit breaker's normal failure path.

Automatic installation refuses `prd`, `prod` and `production` (case insensitive).
The Monitor also refuses it when no environment was provided. Production schema
changes must use the explicit installer. A nonblocking file lock serializes
automatic installation attempts for the configured database key on the local
filesystem; this does not coordinate separate hosts without a shared lock directory.
Lock contention discards the current telemetry batch without counting a breaker
failure. Migration refusal or unavailability trips the breaker. An unsuccessful
retry records a normal write failure.

`AutoMigrator::run()` returns `migrated`, `locked`, `unavailable` or `refused`.
`lastError()` describes unavailability without exposing driver messages or credentials.
Each run clears the prior diagnostic; file handles and locks are released in `finally`.

## Validation and remaining integrations

SQLite tests run the real Phinx migrations, verify separate history and repeatability,
exercise lock contention and production refusal, and validate automatic batch retry.
MySQL, PostgreSQL and SQL Server migrations still require validation against real servers.
Monitor console commands and their output helpers are available through
`bin/framework`; see [Console](CONSOLE.md) for configuration and command options.
The email notification channel is available.

`Monitor::bootJob(JobContext $context)` opens a job execution scope with the
persisted attempt execution ID, job name and explicit correlation fields. Queue
subprocesses use this entry point. Enable `settings.monitor.jobs.enabled` explicitly
to record jobs; command execution monitoring is configured independently. Call
`finishExecution()` after cleanup with an explicit outcome (zero for success,
an exception for failure, or `executionCancelled()` for cancellation). Job rows
have kind `job` and no exit code. Finalization resets scope state before reuse;
job payloads are never passed to the Monitor.

## 4xx counts and ignored routes

Hourly rollups keep a weighted `client_errors` count (4xx) beside `errors` (5xx). `Reader` rankings return
`clientErrors` and `clientErrorRate`; `throughput()` returns `clientErrors`. The column comes from migration
`20261211000001`; until `monitor:install` applies it, rollups and reads keep working and report zero.

`settings.monitor.ignoreRoutes` is a list of glob patterns matched against the route pattern (for example
`system/monitor/*`). Matching requests are never recorded, so dashboard polling does not inflate aggregates.

## Queries and user

Every statement run through `Read`, `Create`, `Update` and `Delete` is recorded (SQL and duration) once the
`ConnectionManager` knows the Monitor. Wire it once when building the application:

```php
$context = ModelContext::fromConfig($config);
$application = new Application($config, $container);
$context->connections->setMonitor($application->monitor());
```

The request's user comes from what `settings.verifyAuth` returns. If your verifier returns `true`, call
`$monitor->user($user)` yourself after validating the session; otherwise the user column stays empty.
