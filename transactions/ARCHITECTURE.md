# MCO2 Distributed Database Design

## Design summary

The demo is a homogeneous, horizontally fragmented MySQL system with a
centralized write coordinator:

```text
                         +----------------------+
                         | Node 1: Central      |
                         | all Products rows    |
                         | leader + durable log |
                         +----------+-----------+
                                    |
                     versioned events/outbox
                         +----------+-----------+
                         |                      |
              +----------v---------+  +---------v----------+
              | Node 2             |  | Node 3             |
              | even product IDs   |  | odd product IDs    |
              +--------------------+  +--------------------+
```

Each node runs the same PHP application and the same SQL schema. The source
table is `faker.Products`; only `id`, `productCode`, `category`, `name`, and
`price` are copied into the transaction database. Node 1 stores all rows.
`setup.php` loads `MOD(id, 2) = 0` on Node 2 and `MOD(id, 2) = 1` on Node 3.
These predicates are disjoint and exhaustive, so the two fragments have no
overlapping product IDs and their union equals Node 1.

## Schema and data placement

`schema.sql` is installed in the same database name on each node.

| Table | Purpose | Node 1 | Nodes 2 and 3 |
|---|---|---|---|
| `products` | The five selected source columns; `id` is the primary key | All source rows | Only that node's parity fragment |
| `product_versions` | Monotonic version for each product row | All products | Matching local fragment |
| `replication_events` | Durable after-image events, ordered by `event_id` | Populated by accepted updates | Present for homogeneous schema; normally empty |
| `replication_outbox` | Per-event delivery attempts, errors, and acknowledgement time | Populated for the owning shard | Present for homogeneous schema; normally empty |

Version and replication metadata are separate from `products`, preserving the
assignment's approximately five-column source table. An event contains the
complete five-column product after-image and the owning node. Reapplying an
event with a version no newer than the local row is a no-op.

## Concurrent update and replication strategy

### Single-writer serialization

All writes from every web node go to Node 1. Node 2 and Node 3 do not modify
their local `products` rows first. This prevents independent leaders from
accepting conflicting versions while disconnected.

For each update:

1. The browser sends `product_id`, `price`, and the `expected_version` it read.
2. Node 1 starts a MySQL `READ COMMITTED` transaction and selects the product
   and version with `FOR UPDATE`. This row lock serializes writers to that
   product without locking unrelated products.
3. If the stored version differs from `expected_version`, Node 1 rolls back
   and returns HTTP 409. The client must reload before retrying.
4. Otherwise, Node 1 updates the price, increments the row version, inserts a
   versioned after-image into `replication_events`, and creates the matching
   `replication_outbox` row in the **same transaction**.
5. Node 1 commits once. That commit is the global serialization point.

Thus, two updates based on the same version cannot both succeed: one holds the
row lock and commits; the other observes the newer version and receives 409.
The optimistic version check communicates the conflict to the client, while
the database lock makes the check-and-update atomic.

### Replica delivery

After Node 1 commits, the authoritative value is already durable on Node 1.
The event is delivered to the one shard that owns `product_id`:

- A write submitted from a shard is forwarded to Node 1. After Node 1 responds,
  the originating shard pulls pending events and applies its event. This avoids
  callback deadlocks when the shard's web worker is waiting on Node 1.
- A Node 1 write leaves a durable outbox event. Shards poll while their app is
  open, can run `sync.php` as a scheduled worker, or Node 1 can push pending
  events using **Retry replication**.
- The receiving shard locks the local version row, applies the snapshot only
  if its version is newer, commits the product and version together, then
  acknowledges the event to Node 1.
- If delivery or acknowledgement fails, the outbox stays pending. A retry is
  safe because applying the same or an older version is idempotent.

This is asynchronous replication: replicas converge after a successful pull or
push, not in the same distributed commit. Node 1 remains authoritative. A shard
can temporarily serve stale reads if it is isolated.

## Recovery strategy and assignment cases

| Assignment case | Demo behavior | Recovery/result |
|---|---|---|
| Step 4, Case 1: shard write cannot reach central | Node 2/3 returns HTTP 503 and does not change its local row | No accepted write is lost or needs replay |
| Step 4, Case 2: central returns after outage | The user retries the rejected request | Node 1 commits it once; its version and event identify the committed update |
| Step 4, Case 3: central cannot write to a shard | Node 1 remains committed; event stays in the central outbox with attempt/error information | Central reads remain available; the shard may be stale |
| Step 4, Case 4: shard comes back | Run central `sync.php`, click **Retry replication**, or run the shard's `sync.php` | The shard applies the newer snapshot and acknowledges it; the outbox becomes delivered |

The chosen policy is **consistency-first for writes**: shard writes are
rejected while Node 1 is unavailable. Therefore, Cases 1–2 demonstrate a
rejected request and a retry after recovery, not an accepted shard write waiting
in a local queue. This avoids split-brain/conflicting offline commits. If the
instructor requires an accepted-but-missed shard write, the architecture must
instead add a durable shard-side write queue and an explicit conflict-resolution
policy; that is a different availability/consistency choice.

### Running the sync worker

`sync.php` is a one-shot CLI worker using the same functions as the web API. Run
it periodically with Task Scheduler, cron, or another process supervisor:

- On Node 1 (`NODE_ID=1`), it pushes pending outbox events to configured shard
  URLs and exits nonzero if any delivery fails.
- On Nodes 2 and 3, it pulls pending events from Node 1, applies them
  idempotently, and acknowledges each event.

Run from the project root with the node's normal environment variables set:

```powershell
php transactions\sync.php
```

Do not run `setup.php` for recovery: it clears and reseeds transaction tables.
Recovery uses the event/outbox and preserves committed state.

## Distributed database approach and trade-offs

| Choice | This design | Benefit | Cost/limitation |
|---|---|---|---|
| Homogeneous vs. heterogeneous schema | Homogeneous: the same SQL schema and app run on all nodes | Easier routing, deployment, testing, and recovery | Nodes contain metadata tables they do not normally populate |
| Full vs. partial replication | Node 1 has the full table; Nodes 2/3 hold partial row fragments | The central leader can validate writes; shard storage is smaller | Node 1 is a dependency for writes and a failure domain |
| Horizontal vs. vertical fragmentation | Horizontal by `id` parity; all five columns stay together | Each product's fields are available at its owning shard | Parity is a teaching/demo criterion, not necessarily a workload-optimal partition |
| Update propagation | Central leader, transactional outbox, asynchronous shard delivery | No lost committed central update; retries are idempotent | A shard can be stale until it syncs |
| Isolation/concurrency | `READ COMMITTED`, row locking, and expected-version checks | High concurrency across different products; same-product conflicts are explicit | A stale client must reload/retry; this is not multi-leader conflict-free writing |

### Transparency

- **Location transparency:** the same app is deployed on each node, and writes
  are routed to Node 1 without the user choosing a database connection. The
  demo still exposes node-specific URLs and local shard search, so it is not
  fully location-transparent for arbitrary reads.
- **Fragmentation transparency:** setup and routing use the parity rule; each
  shard app displays its local fragment. The operator does not manually split
  rows, but a user who opens the wrong shard may not find a product there.
- **Replication transparency:** users edit through the same form. Versioning,
  event delivery, acknowledgement, and retry are handled by the app; pending
  central-to-shard delivery is visible in the Node 1 status.

These are application-level transparency properties, not a MySQL federation
layer that makes every node appear as one globally queryable server.

## Evaluation and deployment limits

`tests/scenarios.php` runs each Step 3 case three times and logs JSONL results.
The full run also pauses for the operator to stop/restart the central and
owning-shard web services for Step 4. `SKIP_FAILURE_TESTS=1` is for local
concurrency-only smoke tests; it must be unset for the full recovery run.

Use Apache/PHP-FPM or another multi-worker server for genuine overlapping HTTP
requests. The PHP built-in server on Windows is a smoke-test server, not a
concurrency benchmark. The local laptop run does not replace deployment and
evaluation on the three assigned CCS VMs.
