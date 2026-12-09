# Homologation evidence

This matrix tracks CP-08-T04 against the legacy stage 08 acceptance criteria.
It records observed evidence, not a production certification. The package still
requires PHP >=8.2; installing a newer local runtime does not change that minimum.

## Local environment — 2026-12-08

Observed with `php -v`, `php -m`, and:

```sh
php -r 'echo json_encode(["phpVersion" => PHP_VERSION, "zts" => (bool) PHP_ZTS, "sapi" => PHP_SAPI, "pdoDrivers" => PDO::getAvailableDrivers()], JSON_PRETTY_PRINT), PHP_EOL;'
```

- PHP 8.5.9, CLI, NTS, Zend OPcache 8.5.9.
- PDO drivers: dblib, mysql, odbc, pgsql, sqlite.
- curl, pcntl and APCu extensions present; Redis extension absent.
- Docker, MySQL client and Nginx commands present on PATH.
- FrankenPHP, redis-server and php-fpm commands not found on PATH.
- Command availability does not prove a running or usable service. No external
  service was contacted and no consumer configuration was read or changed.

## Acceptance matrix

| Area | Evidence/status | Remaining validation |
| --- | --- | --- |
| PHP 8.2 minimum | Not run in this session | Run checks with compatible tooling on PHP 8.2 |
| PHP 8.4.23 CLI | Previously recorded in COMPATIBILITY.md | Historical evidence, not rerun here |
| PHP 8.5.9 CLI | Local quality suite recorded below | Does not establish server compatibility |
| Request isolation | Existing Integration/WorkerIsolationTest.php | Real ZTS concurrency and native memory measurements |
| SQLite/in-memory modules | Existing unit and integration suite | Live MySQL/Redis behavior and recovery |
| Apache, Nginx/FPM, FrankenPHP Classic | Not run | Isolated deployment profiles and HTTP smoke tests |
| FrankenPHP ZTS Worker | Not run; command absent on PATH | Install isolated runtime, measure concurrency and cleanup |
| HTTP/outbox/job/event/realtime | Isolated MySQL producer/outbox/relay/subprocess job/event/cache proof passed | HTTP/realtime chain, tenant isolation and broader failure recovery |
| Queue and scheduler | Unit/console coverage only | Crash/restart, leases, dead letters, DST and concurrent consumers |
| Operations and realtime authorization | Unit coverage only | Integrated endpoint/channel tests and secret redaction |
| Dependency licenses and candidate | Prior audit exists | Exact locked-version inventory and distribution review |
| Load and soak | Not run | Agree quantitative thresholds and resource envelope first |
| Infrastructure profiles | Disposable MySQL Compose profile with healthcheck and resource limits delivered | Server/Redis profiles, backup and production supervision |

Missing infrastructure cases are **not run**, not passing tests or suite skips.
See [compatibility](COMPATIBILITY.md) for implemented isolation boundaries and
[migration](MIGRATION.md) for adoption and rollback.

## Reproduce the local quality gate

From the repository root with development dependencies installed:

```sh
composer format
composer check
```

`check` runs lint, static analysis and tests. Record runtime, exit status,
test/assertion counts and warnings together. PHP-CS-Fixer uses a local socket
for parallel processes; a sandbox socket denial is an environment failure,
not a formatting result. Running the formatter on PHP 8.5 does not verify that
all source remains executable on PHP 8.2.

## Benchmark prerequisites

Before executing load, record approval of duration, warmup, concurrency, rotations,
resource limits, database versions/configuration and quantitative pass thresholds.
Use independent fixtures and infrastructure. Compare classic/FPM/worker, modules
and Monitor off/on; record p95/p99, throughput, CPU, native/process RAM, database
load, queue lag, scheduler delay and realtime latency. Record generator failures
and environmental noise. A short simulated worker test cannot establish absence
of leaks; the stage 08 soak target is 6/24 hours where resources permit.
No benchmark, deployment, tag or release was executed by this evidence pass.

## Local quality result — 2026-12-08

`composer format` and `composer check` exited 0 on PHP 8.5.9 CLI NTS.
Formatter changed 0/317 files; lint found 0/317 changes; PHPStan level 6
reported no errors in 228 files. Pest: 525 passed, 1755 assertions, 2 warnings.
Additional console warnings concerned ineffective global imports, running the
formatter above the package minimum PHP version, and Composer root-version fallback.
Initial sandbox execution failed to bind the formatter socket (EPERM); the
approved run outside the sandbox completed successfully.

## Transactional example increment — 2026-12-08

[Transactional Outbox example](../examples/transactional-outbox/README.md) provides
application-owned producer/job/event/cache composition. Four integration tests
exercise the consumer with SQLite and shared in-process cache storage: replay,
cache invalidation failure after commit, receipt rollback and the producer's
transaction precondition. They do not validate MySQL Outbox rollback/publication,
relay recovery, cross-process cache or concurrent workers. CP-04-T06 remains open.

This session observed PHP **8.4.23 CLI NTS (Laravel Herd)**, distinct from the prior
8.5.9 session above. `composer format` and `composer check` exited 0: lint 0/320,
PHPStan level 6 without errors in 228 files, **529 passed / 1772 assertions**,
2 existing Pest warnings. An explicit level 6 PHPStan pass over the example also
exited 0 (examples are outside the default analysis paths). Existing warnings
include duplicate herd/APCu loading, ineffective global imports, formatter runtime
above the minimum and Composer root-version fallback. Sandbox socket denials were
resolved by approved execution outside the sandbox. No external service was used.

## Isolated MySQL transactional proof — 2026-12-08

CP-04-T06 completed against MySQL **8.4.13** (Docker image `mysql:8.4`),
PHP **8.4.23 CLI NTS**, macOS and Docker Engine 29.7.2. Reproduce with the
[example instructions](../examples/transactional-outbox/README.md#isolated-mysql-proof).
The profile binds only localhost:33384, uses tmpfs data and 1 GB / 2 CPUs limits.
Actual memory/CPU consumption was not benchmarked. Each invocation creates and
removes its own random database. No consumer database or credentials were used.
The temporary Compose service and network were removed after validation.

The explicit proof exited 0, including:

- Uncommitted outbox invisibility; rollback removes the domain write and publishes no job.
- Commit followed by relay publication, stable job identity/correlation and durable
  target receipt deduplication on repeated publication.
- Real Queue subprocess commits receipt/effect, then injected cache invalidation
  fails; the next attempt has a distinct execution ID, repairs the shared cache
  and leaves exactly one effect/receipt.
- Two concurrently launched supervisors each process two additional jobs;
  all five committed records finish with one receipt/effect and cache keys removed.

The shared filesystem cache is local to one host. This proves functional
cross-process invalidation, not Redis, cross-host coherence, simultaneous delivery
of the same job, arbitrary crash recovery, throughput, or long-running soak.
The older SQLite evidence above remains historical. CP-04 and CP-08 stay open.

`composer format` and `composer check` exited 0: lint 0/322, PHPStan level 6
without errors in 228 files, 529 passed / 1772 assertions, 2 existing Pest warnings.
An additional level 6 analysis of `examples/transactional-outbox/` exited 0.
The MySQL proof is separate from those 529 tests and fails explicitly rather than
skipping when infrastructure is unavailable. Sandbox sockets required approved
execution outside the sandbox. Existing environment/tooling warnings persist.

## Monitor MySQL functional proof — 2026-12-08

`php examples/monitor/prove-mysql.php` passed on PHP 8.4.23 CLI NTS and MySQL
8.4.13. Ten migrations install twice with separate history; two distinct requests
persist without exception leakage; Reader, four metric rollups, idempotent
reaggregation, raw/aggregate retention and transaction cleanup pass. Database
removed in finally. Reproduction: [Monitor proof](../examples/monitor/README.md).
This closes the bounded Monitor port acceptance in CP-04-T01; extended runtime,
server matrix and load acceptance remain CP-08-T04. No production certification.
