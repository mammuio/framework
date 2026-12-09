# Console

The optional console requires Symfony Console (`^6.4`, `^7.0` or `^8.0`). The
repository's development dependencies already provide it. Consumers can install
it with `composer require symfony/console`. Module schema installation also
requires `robmorgan/phinx`.

Run the repository console with `php bin/framework doctor`. Composer installations
expose `vendor/bin/framework`. The Composer proxy's autoloader selects the consumer
project, including when this package is installed through a symlink.

The console loads `config/framework.php`, then `config.php`, from that project
root. Configuration files return the same array accepted by `ConfigRepository`.
Set `MAMMU_CONFIG` to select a different trusted PHP configuration file (relative
to the project root or absolute). An explicitly selected missing file fails.
With no configuration file, local diagnostics and command help remain available
using empty configuration. Loading configuration does not start the HTTP runtime.

Available commands:

| Command | Behavior |
| --- | --- |
| `scheduler:list` | Describe configured tasks without database connections. |
| `scheduler:run [--from ISO] [--until ISO] [--dry-run]` | Plan a window, or publish occurrences through durable history/outbox. |
| `scheduler:work [--max-seconds N] [--poll-seconds N]` | Publish periodic ticks with a cooperative deadline and signal handling. |
| `queue:status [--queue name]` | Report durable Queue metrics as JSON. |
| `queue:work [options]` | Process durable jobs in isolated PHP CLI subprocesses. |
| `queue:outbox:install [--source database]` | Explicitly install the origin outbox schema. |
| `queue:outbox:relay [--source database] [--limit N]` | Publish a finite outbox batch. |
| `queue:outbox:manifest [options]` | Save an origin snapshot without authorizing compaction. |
| `queue:outbox:control <action> [options]` | Administer outbox identities, fencing and certificate-backed compaction. |
| `doctor` | Inspect local PHP extensions and optional Phinx availability without service connections. |
| `module:list` | Describe registered capabilities and configured activation; does not verify schemas. |
| `module:install <module> [-e database]` | Explicitly install a registered module's schema without changing its activation. |
| `monitor:install [-e database]` | Install the Monitor's separate migration history and schema. |
| `monitor:status [-e database]` | Connect to the Monitor database and report installation, activation and rollup watermark. |
| `monitor:rollup [-e database] [--max-hours N]` | Aggregate raw telemetry by hour; default limit is 48 hours. |
| `monitor:prune [-e database]` | Delete expired raw and aggregate telemetry according to configured retention. |
| `monitor:maintain [-e database] [--max-hours N]` | Aggregate, then prune; pruning is attempted even when aggregation fails. |

The default module registry contains Monitor, Queue, Scheduler, Events and Cache.
Events has no schema of its own: install Queue and its outbox origin separately
when persistence is required. Installing Queue or Scheduler requires their real
supported backend; the console does not provision external services.

Maintenance validates limits and retention before opening connections or writing.
Infrastructure failures return code 1 and the exception type without printing
driver exception messages or connection credentials. Monitor maintenance validation failures report the invalid option. Queue and
Scheduler failures through Runner report only the exception type. Successful commands return code 0. `monitor:status` reports
`Installed: no` for a missing schema; connection failures return code 1.

## Application commands and execution isolation

Pass a `ConfigRepository` to `Console\Runner::fromConfig()`. Register Symfony
`Command` objects through `Runner::register()` or the list in
`settings.console.commands`. This list can contain command instances or class
names with parameterless constructors. Use instances when dependencies must be
injected. Duplicate command names and aliases are rejected. Command names must
be explicit.

A Runner is worker-scoped and uses a fresh `Runtime\Execution` boundary for each
invocation. Commands implementing `ResettableInterface` are reset after each run;
additional services can be registered through `registerResettable()`. Environment
changes are restored. Cleanup failures propagate and permanently invalidate that
Runner so a supervisor can retire it.

Application command monitoring is opt-in through `settings.monitor.enabled` and
`settings.monitor.executions.enabled`. Database settings and the application
`environment` are passed to the Monitor. An optional injected Monitor supports
custom sinks. `run()` accepts explicit correlation, parent execution and origin
request identifiers. Aliases and command abbreviations resolve to their canonical
name in telemetry. Finalization occurs after cleanup, including command failures.

Help, list, doctor and operational `module:`, `monitor:`, `queue:` and `scheduler:`
commands do not create command telemetry scopes. Runner returns command exit codes
without exiting the process; only the executable terminates the CLI process.
There is currently no console signal-to-Monitor cancellation integration.

## Phinx and application startup

The `start` command supervises enabled background services, and the default skeleton is available in
`skeletons/default/`. The `bin/phinx` wrapper registers `make:model-from-table`, `make:migration-from-model` and
`analyze:table-vs-model`. Install `robmorgan/phinx` before using these commands. Server-driver validation remains
separate from SQLite test coverage.

## Scheduler commands

Scheduler must be explicitly enabled in `settings.scheduler.enabled`. Its
`registry` Closure returns a Scheduler Registry. Listing needs no Queue registry;
run and work use `settings.queue.registry` to validate jobs. `--dry-run` plans
without opening database connections or executing handlers. Output is JSON.
Dates require ISO 8601 with seconds and an explicit offset, such as
`2026-12-07T00:00:00Z`. The window is exclusive at `from`, inclusive at `until`.

Publication requires an enabled durable Queue and installed Scheduler/outbox
schemas. Scheduler and Queue use their own configured database keys from `db`.
`work` defaults to 3600 seconds with one second between ticks; accepted ranges
are 1–86400 and 1–60 respectively. SIGINT/SIGTERM request a cooperative stop when
pcntl is available. In-flight database operations finish before stopping, so the
deadline does not forcibly interrupt a tick. Command stop state resets at the
Runner execution boundary. Each invocation creates a fresh Scheduler instance.
Server-driver publication and long-running operation still require real-backend
validation; current CLI coverage verifies listing, preview and input rejection.

## Queue commands

Status, work and relay require `settings.queue.enabled = true` and a durable
`mysql` or `redis` driver. Queue connections use `settings.queue.database` or
`settings.queue.redis`; `--source` independently selects an origin from `db`.
Installation and manifest capture are explicit operations that do not enable
Queue. Command help does not open connections or validate service configuration.

`queue:work` accepts `--queue` (default `default`), `--max-jobs` (default 100,
range 1–1000000), `--max-seconds` (default 3600, range 1–86400), `--memory` in
MiB (default 128, range 16–1048576), and `--stop-when-empty`. Configure
`settings.queue.workerBootstrap` as a trusted readable absolute PHP file. The
bootstrap must load the consumer autoloader and return its configuration array
or ConfigRepository, including the Queue registry. The supervisor requires PHP
CLI (NTS or ZTS) on Linux/macOS with proc_open; pcntl is optional. Its lease/backoff settings come from the
injected Queue configuration. Each command invocation creates a fresh worker;
SIGINT/SIGTERM request a stop when pcntl is available. Worker references and stop
state are cleared between Runner invocations, including failures.

Relay defaults to 100 publications (range 1–10000). Manifest requires
`--source-id`, `--generation`, `--destination-id` and `--output`; its default
limit is 10000 (range 1–100000). Identity labels retain the existing outbox
contract. Manifest snapshots contain fingerprints rather than job payloads and
never authorize receipt deletion.

Control supports `install`, `destination`, `generation`, `bind-source`, `freeze`,
`inventory`, `quarantine`, `certify`, `certificate`, `verify-copy`, `compact` and
`reconcile`. `install --database <key>` explicitly installs the authority schema;
other actions use `settings.queue.outboxControlDatabase` and require `--actor`
and `--reason`. Use `--destination` for destination registration, `--source-id`
for generation registration, and `--identity` (a local JSON file) for binding,
inventory and quarantine. Inventory also requires `--inventory`. Certificate
operations require `--operation` with 32 lowercase hexadecimal characters;
`verify-copy` additionally requires `--copy`. `--limit` defaults to 100 and is
bounded at 1000 for compaction or 100000 for other actions. The existing core
requires a frozen origin, closed inventory, certificate and independently
verified copy before compaction. MySQL/Redis stores receive the same authority
configuration for binding, controlled publication and deletion checks.

Evidence inputs must be local regular JSON object files of at most 32 MiB.
`--output` must name a new file in a writable directory; evidence is saved with
exclusive creation and restrictive permissions, preserving existing files.
For control actions other than install, `--output` saves the result object;
install prints its completion message. A save failure after a committed control
operation does not roll back that operation; use its operation identity to
inspect or resume it. Service failures return code 1 without driver messages.
Tests use an injected Store and mocked MySQL reads; end-to-end relay, schema
installation, certificate workflows and Redis still require real-backend validation.
