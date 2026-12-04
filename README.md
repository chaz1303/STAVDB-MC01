# MCO2 Distributed Transactions

This repository contains the MCO2 three-node distributed transaction demo.
Start with the [deployment and run guide](transactions/README.md). The
[architecture guide](transactions/ARCHITECTURE.md) explains the schema,
fragmentation, concurrency and replication design, recovery behavior, and
trade-offs.

## Required source dataset

The app uses only five columns from `faker.Products`:
`id`, `productCode`, `category`, `name`, and `price`. The SQL dump is
[`Dump20250923/faker_Products.sql`](Dump20250923/faker_Products.sql).

## Project contents

- `transactions/schema.sql`: homogeneous schema installed on each node.
- `transactions/setup.php`: loads all products on Node 1 and disjoint
  even-ID/odd-ID fragments on Nodes 2 and 3. **It clears and reloads the
  transaction tables; use only for initial setup or a deliberate reset.**
- `transactions/`: PHP web app, replication worker, integration scenario runner,
  and test results.
