## Why

`Connection::begin_transaction()` sends a bare `START TRANSACTION`, and MySQL does
not nest: a second `START TRANSACTION` silently commits the first. A service
that opens its own transaction inside a caller's (Kirki eCommerce
`CreateCustomerAction` → `AddressService::create()`) therefore commits the
caller's half-finished work, and the caller's later `ROLLBACK` undoes nothing —
a customer row survives a failed create. Services work around it with paired
`create()` / `create_without_transaction()` methods that callers pick wrongly,
and side effects (`do_action('order_paid')`) fire before the data they announce
is committed.

## What Changes

- `DB::begin_transaction()` inside an open transaction creates a savepoint
  (`SAVEPOINT trans{n}`, Laravel's naming); the matching `commit()` releases it
  and `rollback()` rolls back to it. One level sends exactly today's SQL.
- `DB::rollback()` gains an optional `$to_level = null` (Laravel's `rollBack($toLevel)`):
  `null` is one level, as today; `0` is a full `ROLLBACK`; an out-of-range value
  is a no-op returning `true`.
- New `DB::transaction(Closure $callback)`: begin, run, commit, return the
  closure's value; roll back and rethrow on any `Throwable`; throw a
  `RuntimeException` when the outermost `COMMIT` fails. No retry `$attempts`.
- New `DB::after_commit(callable $callback)`: runs after the outermost commit,
  is dropped by the rollback of the level that registered it, and runs at once
  with no open transaction. A throwing callback is logged and does not stop
  the others or make `commit()` throw.
- New `DB::transaction_level()`.
- Lost-savepoint handling: a failed `ROLLBACK TO SAVEPOINT` marks the
  transaction lost; the outermost `commit()` then rolls back and throws
  `RuntimeException` instead of reporting success.
- `Queue\Worker::process()` restores the transaction level it started with
  after every job, before writing the job record, and logs when it had to.
- **BREAKING (behavioural)**: an outer rollback now also undoes the work of an
  inner, already-committed transaction. Code that relied on the implicit commit
  of a nested `START TRANSACTION` keeps less data than before.

## Capabilities

### New Capabilities

- `database-transactions`: nesting via savepoints, `transaction()`,
  `after_commit()`, `transaction_level()`, `rollback($to_level)`, failure
  handling, and queue-worker level restoration.

### Modified Capabilities

None — no existing spec covers transactions.

## Impact

- `src/Database/Connection/Connection.php` — state (level, per-level
  callbacks, lost flag) and the new/changed methods. `DatabaseManager`
  forwards via `__call`, so it needs no change.
- `src/Supports/Facades/DB.php` — `@method` lines for the new API and the
  `rollback` parameter; corrected return types.
- `src/Queue/Worker.php` — level restoration in `process()` only.
- `tests/Support/Database/TestWpdb.php` — scripted per-statement return values
  and `hide_errors()`/`show_errors()`.
- `docs/transactions.md` (new), `CHANGELOG.md` (`3.5.0` entry; the `composer.json` version bump waits for the release).
- Consumers: Kirki, Kirki eCommerce, GrowFund. No signature is removed or
  narrowed; `rollback()` gains an optional parameter.
