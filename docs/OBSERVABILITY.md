# Operational observability (Queue, Scheduler, Events)

`Mammu\Operations\ObservabilityApi` is a transport-agnostic, read-only API over the state the framework already
records. Like `MonitorApi` it registers no routes and checks no permission: expose it behind your own authentication.
Every call returns `[message, data, httpStatus]` (camelCase data), never throws, never returns job payloads and never
leaks driver messages. `['installed' => false]` (HTTP 200) means a Mammu table is missing in that database.

```php
use Mammu\Operations\ObservabilityApi;
use Mammu\Queue\Connection;

$api = new ObservabilityApi(
    static fn (): PDO => Connection::fromRepository($config),
    $config->get('settings.scheduler', []),   // includes the task `registry`
    $eventRegistry,                            // optional
);

$api->addSection('notifications', static fn (): array => [...]);   // extra block in `queues`
$api->addCheck(static fn (): array => [ObservabilityApi::alert('warning', 'app.code', 'message', ['n' => 3])]);

[$message, $data, $status] = $api->handle('health');
```

| Endpoint | Answers |
|---|---|
| `health` | Prioritized alerts (`critical` before `warning`): stalled queue (due jobs, no live worker), backlog age, expired leases, failed attempts in the last hour, dead `scheduler:work`, late or failed tasks, plus your checks. Each alert has a stable `code` and machine-readable `context`, so a UI can translate it. |
| `queues` | Per queue: states, ready backlog, oldest ready wait, live workers, last success, last-hour outcomes, average wait and run time, health. |
| `jobs`, `job` | Job list (`state`, `queue`, `name`, `stuck`, `limit`) and one job with all attempts. |
| `stats`, `throughput` | Per job name: runs, outcomes, error rate, exact p50/p95/max run time and wait. Hourly throughput. |
| `workers` | Workers of the last day with heartbeat age and `alive`. |
| `schedule`, `scheduleRuns` | Scheduler liveness; per task next/last run, duration, 24 h outcomes and `late`; recent occurrences. |
| `events`, `eventDeliveries`, `eventTrace`, `outbox` | Event catalog with listeners and (async) delivery numbers; recent listener deliveries; everything one `correlationId` caused; transactional outbox backlog. |

Numbers come from the queue attempt ledger, so they are exact (no sampling). Request telemetry stays in `MonitorApi`.

## Notes

- Scheduler occurrences are only reconciled on a scheduler tick, so while an occurrence says `queued` the published job
  is the fresher truth; the observer reports the job state.
- Async listeners are queue jobs named `events.<listener>`; synchronous listeners run inside the dispatching request or
  job and appear in that execution's Monitor record.
- Job and command executions (duration, queries, external calls, exceptions) need `settings.monitor.jobs.enabled`;
  the queue subprocess now passes the database configuration to the Monitor so they are actually recorded.
- Use `settings.monitor.ignoreRoutes` to keep dashboard polling out of request aggregates.
