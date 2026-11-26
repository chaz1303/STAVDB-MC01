# Distributed Transactions Demo

This PHP/MySQL demo uses five columns from the source `Products` table:
`id`, `productCode`, `category`, `name`, and `price`.

The design rationale, schema map, transaction protocol, failure-case mapping,
and DDBMS trade-off analysis are in [`ARCHITECTURE.md`](ARCHITECTURE.md).

## Node layout and consistency policy

All three nodes use the same schema. Node 1 contains all product rows; Node 2
contains even IDs; Node 3 contains odd IDs. The two fragments are disjoint and
their union equals Node 1.

Node 1 is the write coordinator and authoritative copy. Every write from any
web node is sent to Node 1 and committed in a `READ COMMITTED` transaction that
locks the product row and checks its version. Concurrent stale writes receive
HTTP 409 and must reload before retrying. A shard never commits a write locally
when Node 1 is unavailable; this favors consistency over write availability.

Committed writes create a durable central replication event and outbox entry
in the same transaction. Shard apps pull updates after shard-originated writes
and periodically while open; Node 1's **Retry replication** button also pushes
pending events. If a shard is down, the central change remains committed and
the outbox retains it for recovery. Applying an event is version-checked and
idempotent. Reads on an isolated shard can be stale until replication succeeds.

This is an educational single-coordinator design, not a consensus-based or
high-availability production DDBMS. It needs network access from Nodes 2 and 3
to Node 1. During a central-node outage, shard reads continue but all writes
are rejected.

## Prepare each MySQL node

Install PHP 8.1+ with `pdo_mysql` and MySQL 8.0+ on each VM. This project needs
only the source `Products` table: create the `faker` database and import
`Dump20250923/faker_Products.sql` on each VM. On each node, run
`transactions/schema.sql` in the selected database, then configure the
environment below. Create the database first (the default name is
`ecommerce_tx`); `DB_NAME` must match the database you selected. Do not use
production credentials in source control.

Set these variables in each node's service environment:

```text
NODE_ID=1
DB_HOST=127.0.0.1
DB_PORT=3306
DB_NAME=ecommerce_tx
DB_USER=your_local_database_user
DB_PASSWORD=your_local_database_password
SOURCE_DB=faker
REPLICATION_TOKEN=generate_a_long_random_shared_token
APP_PASSWORD=set_a_shared_demo_login_password
CENTRAL_API_URL=http://node1-host:8080
NODE2_API_URL=http://node2-host:8080
NODE3_API_URL=http://node3-host:8080
```

Set `NODE_ID` to `1`, `2`, or `3` for each VM. `CENTRAL_API_URL` is used by
Nodes 2 and 3. Node 1 uses the two shard URLs for push retries. The
token must be the same on all nodes and must be configured outside this
repository. Set the same non-empty `APP_PASSWORD` on all nodes. The browser
app requires that password for access; do not use a class-wide or reused
personal password. Restrict MySQL and HTTP access to the project nodes; use
HTTPS and firewall rules when deploying beyond a trusted lab network.

From the project root, initialize each node's local product fragment once:

```powershell
php transactions\setup.php
```

The script clears the transaction tables' current contents and reloads the
selected rows from `SOURCE_DB.Products`. Run it only for initial setup or to
reset the demo.

Start the web application on each VM, binding to an interface reachable by the
other nodes. For actual concurrent HTTP requests, deploy under Apache/PHP-FPM
or another multi-worker PHP server; PHP's built-in server is suitable only for
smoke testing:

```powershell
php -S 0.0.0.0:8080 -t transactions\public
```

Configure the assigned HTTP service/port forwarding and deploy this repository
to each VM yourself. Do not expose MySQL to the public internet.

## Run and demonstrate

Open each node's HTTP URL. Search for an ID that exists in the corresponding
fragment. The page shows the local partition and supports price updates.

- **Concurrent reads:** open the same product on Node 1 and its owning shard.
- **Update with concurrent reads:** update the price on either site while
  refreshing the central and owning-shard views.
- **Conflicting writes:** submit two writes loaded from the same product
  version. The first commit advances the version; the stale write gets HTTP
  409. Reload before retrying.
- **Central-to-shard replication failure:** stop the owning shard's web service,
  commit a price update at Node 1, and observe a pending outbox entry. Restart
  the shard and click **Retry replication** on Node 1.
- **Central unavailable:** stop Node 1 and attempt a write through Node 2 or
  Node 3. The app reports an error and does not change the local product. Start
  Node 1 and retry the write. There is no accepted-but-missed shard write to
  replay because Node 1 is required to commit.

The app's retry button on Node 1 sends pending outbox events again. Shard apps
pull and acknowledge pending events while Node 1 is available. Node 1's status
also lists pending event IDs, target nodes, versions, delivery attempts, and
the latest error.

For replication independent of an open browser, run `php transactions\sync.php`
periodically on each node with that node's environment configured. Node 1
pushes pending outbox events; Nodes 2 and 3 pull, apply, and acknowledge events.
Schedule it with Task Scheduler or a service manager on deployment.

## Integration scenarios

The runner exercises all concurrency cases and both outage/recovery paths three
times. It pauses for you to stop/restart Node 1 and the owning shard for each
failure iteration. Run it from the project root after setting the node URLs,
the shared `APP_PASSWORD`, and an existing `TEST_PRODUCT_ID`. The runner also
requires PHP's `curl` extension:

```powershell
$env:NODE1_URL = "http://node1-host:8080"
$env:NODE2_URL = "http://node2-host:8080"
$env:NODE3_URL = "http://node3-host:8080"
$env:APP_PASSWORD = "your-demo-password"
$env:TEST_PRODUCT_ID = "2"
php transactions\tests\scenarios.php
```

Results are appended to `transactions/tests/results.jsonl` by default. Override
the output path with `TEST_LOG`. Each test updates the selected product's price.
For a local concurrency-only run without stopping services, set
`$env:SKIP_FAILURE_TESTS = "1"` before running the script; leave it unset for
the full three-run outage/recovery suite.

## Recovery and report notes

The central event and outbox are committed atomically with the product update.
After a shard returns, delivery applies the latest event if its version exceeds
the local version, then acknowledges the outbox entry. A lost acknowledgement
is safe: retrying the same event does not apply the update twice.

The app partially provides location transparency: it routes writes through
Node 1, but node-specific URLs and local shard search remain visible. It
provides eventual replica convergence after a shard returns, not synchronous
all-node commit. Thus, reads from an offline shard may be stale. Explain that
consistency/availability trade-off in the technical report rather than
claiming that a failed replica is immediately consistent.

The existing dataset includes product IDs suitable for the disjoint parity
partition. Verify the partition after loading:

```sql
-- On Node 1, compare this count with the sum of Node 2 and Node 3 counts.
SELECT COUNT(*) FROM ecommerce_tx.products;

-- Node 2 should contain no odd IDs; Node 3 should contain no even IDs.
SELECT COUNT(*) FROM ecommerce_tx.products WHERE MOD(id, 2) <> 0;
SELECT COUNT(*) FROM ecommerce_tx.products WHERE MOD(id, 2) <> 1;
```

