# A2A Forge — SQLite Task Store

`a2a-forge/storage-sqlite` is the durable, multi-process implementation of the
A2A Forge CORE task-store contract, `A2aForge\Core\TaskStoreInterface`, backed
by a single SQLite database file via PDO.

It is the store that makes asynchronous A2A execution real: the process that
serves HTTP and the process that runs the work are separate, and the only
thing they share is this file.

## Requirements

- PHP >= 8.3
- `ext-pdo`
- `ext-pdo_sqlite`
- `a2a-forge/core` ^1.0

No PSR packages, no framework, and no database abstraction library are
required — the store speaks PDO directly.

## Installation

From Packagist (once published):

```bash
composer require a2a-forge/storage-sqlite
```

During monorepo development (this repository is not yet published), reference
the in-tree packages with path repositories:

```json
{
    "repositories": [
        {"type": "path", "url": "/path/to/a2a-forge", "options": {"symlink": true}},
        {"type": "path", "url": "/path/to/a2a-forge/packages/storage-sqlite", "options": {"symlink": true}}
    ],
    "require": {
        "a2a-forge/core": "^1.0",
        "a2a-forge/storage-sqlite": "^1.0"
    }
}
```

## Database creation and initialization

There is nothing to migrate by hand. Constructing the store (first use)
creates the parent directory if needed and applies the schema with
`CREATE TABLE IF NOT EXISTS` statements, so a fresh path yields a ready
database and an existing database is reused unchanged:

```php
<?php

use A2aForge\Core\TaskExecutionService;
use A2aForge\Storage\Sqlite\SqliteTaskStore;

$store = new SqliteTaskStore('/var/lib/myapp/a2a-tasks.sqlite');
```

The constructor signature is `__construct(string $path, int $leaseSeconds = 60)`.
`:memory:` is accepted (single-connection use and tests).

The database file is chmodded `0640` after creation because it holds
delegated task content.

## Basic usage

The store is a plain `TaskStoreInterface`; wire it into CORE's
`TaskExecutionService` (the single lifecycle/persistence owner) and,
typically, CORE's `TaskWorker` in a separate process:

```php
<?php

use A2aForge\Core\TaskExecutionService;
use A2aForge\Core\TaskWorker;
use A2aForge\Storage\Sqlite\SqliteTaskStore;

$store   = new SqliteTaskStore($path);
$service = new TaskExecutionService($executor, $store, null, 'my-agent');

// Worker process:
$worker = new TaskWorker($store, $service, 'worker-1');
$worker->run(); // drains the queue; Ctrl-C / supervisor stops the process
```

## Transaction and concurrency behavior

- WAL journal mode is enabled, so readers (e.g. GetTask while a worker
  writes) do not block the writer. `busy_timeout` (5s) makes concurrent
  writers wait instead of failing instantly. Foreign keys are enforced.
- `claimNext()` reads the oldest runnable task and claims it with a
  compare-and-swap UPDATE on the observed state/lease, inside a transaction.
  Two workers racing for the same task: exactly one wins; the loser observes
  a zero-row update and reports no work.
- Runnable means `Submitted`, or `Working` with an expired (or absent) lease.
  A live lease blocks everyone, including its owner; restart recovery is the
  expired-lease path. Execution is at-least-once, not exactly-once.
- History sequence numbers are allocated inside the append transaction
  (`COALESCE(MAX(seq), 0) + 1` under a unique `(task_id, seq)` index), so
  interleaved appends from multiple processes stay gap-free and ordered.
- Message-ID uniqueness is enforced by a partial unique index
  (`message_id` where not null); duplicate submissions surface as the CORE
  `invalidRequest` error and are resolved idempotently by the service.

## Schema compatibility

Tables: `a2a_tasks` (one row per task) and `a2a_task_events` (append-only
history, `ON DELETE CASCADE` from tasks), plus claim/retention/message
indexes.

Compatibility guarantees, preserved from the originating implementation:

- **Readers accept both state vocabularies**: legacy lowercase kernel values
  (`submitted`, `working`, …) written by older builds, and protocol values
  (`TASK_STATE_SUBMITTED`, …). **Writers write protocol values only.**
- `TASK_STATE_UNSPECIFIED` round-trips losslessly.
- Unknown/corrupt persisted states fail explicitly on direct reads
  (`InvalidArgumentException` naming the raw value), are skipped in bulk
  listings, and are never selected by claiming.
- Additive schema evolution only: columns added after first release
  (currently `completed_at`) are backfilled with `ALTER TABLE … ADD COLUMN`
  when an older database is opened. No destructive migrations, no table or
  column renames.

Existing databases created by the originating host application (the host's
`DevFlow\A2a` store) open unchanged — same tables, same columns, same state
vocabulary rules.

## Limitations

- SQLite is a single-file store: it suits one host (or a small fleet sharing
  a filesystem), not a distributed write cluster. Use a server database
  behind the same `TaskStoreInterface` for multi-host deployments.
- `purgeExpiredTerminalTasks()` deletes terminal tasks (and, via cascade,
  their events) past the retention window; it never touches active, leased,
  or non-terminal tasks. Retention is clamped to at least one day.
- The optional `history()` convenience accessor (beyond
  `TaskStoreInterface`, mirroring CORE's `InMemoryTaskStore`) is provided
  for tests and diagnostics.
- The optional `TaskEventCursorReaderInterface` capability (S0/G3) reads
  persisted events by the per-task database sequence (`a2a_task_events.seq`):
  `eventsAfter()` returns rehydrated events with database sequence strictly
  greater than the supplied cursor (diagnostic rows skipped, cursor still
  advanced past them), and `snapshotWithCursor()` returns the task record
  with the latest database sequence from one read transaction. This is a
  persistence-read capability, not a streaming implementation; the database
  sequence is distinct from the per-execution sequence persisted inside
  each event payload.

## What is deliberately not included

- No host-specific run-state port (e.g. a host's `AgentRunStateStore`):
  hosts compose or decorate this store on their side.
- No connection pooling, migration CLI, or ORM integration.
- No listener invocation: lifecycle notification and listener-failure
  isolation remain `TaskExecutionService` responsibilities. Diagnostics are
  persisted through the store's dedicated `appendDiagnostic` path, which
  bypasses listeners by contract.

See `docs/ARCHITECTURE.md` in the repository root for the package graph,
subtree-split publishing model, and host cutover notes.

## License

MIT — see `LICENSE` in the repository root.
