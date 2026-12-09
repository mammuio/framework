# Transactional Outbox example

This application-owned example links a domain transaction to Mammu Outbox,
a registered job, a synchronous domain event and repeatable cache invalidation.
It adds no framework dependency or automatic schema installation.

## Composition

Load `RecordProcessed.php` and `Workflow.php` explicitly, or add their namespace
to your application's Composer autoload. Install the Queue and Outbox schemas
through the documented [Queue commands](../../docs/CONSOLE.md), then explicitly
apply `schema.sql` to an **isolated MySQL >=8.4** domain database using InnoDB.
The Outbox schema and `example_records` must live on the same database/PDO.

At worker bootstrap, call `Workflow::register($jobs, $consumerPdo, $cache)` on the
same job Registry returned by the application Queue bootstrap. Use a dedicated
consumer PDO, and inject a shared Cache backend with the same namespace for all
consumers/readers. Create services in each worker process; do not serialize PDO,
cache objects or closures into job payloads. See the existing Queue bootstrap
contract in [Console](../../docs/CONSOLE.md).

For the producer, construct `new Outbox($jobs, $queueConfig, $dbConfigs)` with the
same durable configuration and authority bindings used by the relay. Then:

```php
$domain->beginTransaction();
try {
    $receipt = Workflow::create($domain, $outbox, 42, 'example-operation-42');
    $domain->commit();
} catch (Throwable $error) {
    if ($domain->inTransaction()) {
        $domain->rollBack();
    }
    throw $error;
}
```

Import `Mammu\Examples\TransactionalOutbox\Workflow`, `Mammu\Queue\Outbox` and
`Throwable` at the top of the application's PHP file as needed. A failed append
requires rollback by the caller. The returned receipt becomes durable only at
commit. Run the existing Outbox relay and Queue worker using independent
operational connections; the producer never publishes directly.

## Guarantees and limits

The payload carries only `recordId`. Outbox preserves `correlationId`; the consumer
passes it to the event with the current attempt's execution identity. The event
identity is the stable job ID. No HTTP headers, cookies or user object are copied.

The consumer inserts a unique receipt and increments `processed_count` in one
transaction. Replay skips the increment, but always dispatches the cache event
again. If invalidation fails after commit, the handler throws so Queue can retry
and repair the cache. A failure before commit rolls back both receipt and effect.
Concurrent duplicate receipt inserts may fail; the failed attempt rolls back and
must retry. Retain receipts for the entire possible replay horizon. An unrelated
external side effect would need its own idempotency mechanism.

Readers may cache `processed_count` under `record.<id>` with an explicit short TTL
(for example 30 seconds). Invalidation is eventual: reads between commit and
invalidation can see stale data. A concurrent reader can also repopulate an old
value after deletion; TTL bounds its residence after that fill. Do not use this
cache for authorization, balances or other correctness decisions. Array and APCu
caches do not invalidate other processes/hosts; use a shared driver for those
readers, or application-specific versioned keys where stronger coherence is needed.
A dead-lettered invalidation needs operational recovery or TTL expiry.

## Evidence

`tests/Integration/TransactionalOutboxExampleTest.php` runs the actual example
consumer against SQLite and shared in-process cache storage. It covers replay
across separately built consumers, failed invalidation after commit, rollback of
a consumer receipt and producer transaction preconditions. It does **not** execute
MySQL Outbox append, relay, server workers, cross-process cache or concurrency.
The separate isolated MySQL proof below exercises the full producer/relay path.
See [homologation](../../docs/HOMOLOGATION.md).

## Isolated MySQL proof

With Docker Compose and the repository's development dependencies installed, run
from the repository root:

```sh
docker compose -f examples/transactional-outbox/mysql/compose.yaml up -d --wait --wait-timeout 120
php examples/transactional-outbox/mysql/prove.php
docker compose -f examples/transactional-outbox/mysql/compose.yaml down
```

The profile publishes only `127.0.0.1:33384`, uses MySQL 8.4, a temporary data
filesystem and limits of 1 GB / 2 CPUs. Its empty root password belongs exclusively
to this disposable local profile. Do not reuse it for deployment. The proof uses
that fixed endpoint, creates a random `mammu_proof_<hex>` database and drops only
that database in `finally`. It never reads application credentials. Cache fixtures
and worker diagnostics are retained in the printed temporary directory. Each run
uses a separate database and cache namespace directory. Run `down` even after a
failed proof; the profile's data is disposable. An occupied port must be resolved
before running; do not point this proof at another database service.

The proof fails with an exception/nonzero exit if an expectation fails. It checks
uncommitted invisibility and rollback, commit/relay, durable publication receipt
replay, persisted correlation, subprocess attempts, injected invalidation failure
after domain commit, retry without repeating the effect, and two simultaneously
launched worker supervisors processing four additional jobs. Every worker builds
its own PDO and shared filesystem cache client. The filesystem cache demonstrates
coordination on one host; it does not certify Redis or multi-host operation.
The live proof runs separately from the default suite and never silently skips.
This is a bounded functional fixture, not a throughput benchmark or soak test.
