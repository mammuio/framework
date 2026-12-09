# Isolated MySQL Monitor proof

From the repository root, with development dependencies and Docker installed:

```sh
docker compose -f examples/transactional-outbox/mysql/compose.yaml up -d --wait --wait-timeout 120
php examples/monitor/prove-mysql.php
docker compose -f examples/transactional-outbox/mysql/compose.yaml down
```

Use only that disposable profile: fixed localhost port 33384, MySQL 8.4,
temporary data, 1 GB / 2 CPUs, empty local test password. No consumer credentials
are read. The proof creates a random `mammu_monitor_proof_*` database and drops
only that database in `finally`. Stop the profile even after failure.

The proof fails explicitly on missing infrastructure or failed assertions. It
checks all ten migrations twice, separate migration history, request identities,
exception isolation, raw Reader access, rollups of HTTP/SQL/exceptions/external
calls, idempotent reaggregation, raw/aggregate retention and closed transactions.
It is separate from Pest and is a bounded functional test. It does not certify
Redis, PostgreSQL, SQL Server, FrankenPHP ZTS, load or multi-host operation.
