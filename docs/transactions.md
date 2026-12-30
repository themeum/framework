# Database transactions

This guide covers grouping queries into transactions, nesting them safely with savepoints, and running side effects only after the data is committed. The API follows Laravel's, adapted to the framework's snake_case method naming and to `wpdb`, which reports failure with a return value instead of an exception.

## Table of contents

1. [Quick start](#1-quick-start)
2. [Manual transactions](#2-manual-transactions)
3. [Nesting and savepoints](#3-nesting-and-savepoints)
4. [Rolling back to a level](#4-rolling-back-to-a-level)
5. [Running code after commit](#5-running-code-after-commit)
6. [Failure modes](#6-failure-modes)
7. [Queue workers](#7-queue-workers)
8. [Upgrading from 3.4](#8-upgrading-from-34)
9. [Where this differs from Laravel](#9-where-this-differs-from-laravel)

---

## 1. Quick start

```php
use Framework\Supports\Facades\DB;

$order = DB::transaction(function () use ($payload) {
    $order = Order::create($payload);
    $order->items()->create_many($payload['items']);

    DB::after_commit(fn () => do_action('order_created', $order->id));

    return $order;
});
```

`transaction()` begins a transaction, runs the closure (it receives the connection), commits, and returns the closure's value. If the closure throws anything — an `Exception` or a PHP `Error` — the transaction is rolled back and the same throwable is rethrown. If the final `COMMIT` fails, it throws a `RuntimeException` with the database error.

---

## 2. Manual transactions

```php
DB::begin_transaction();

try {
    $customer = $this->customers->create($payload);
    DB::commit();
} catch (Throwable $e) {
    DB::rollback();
    throw $e;
}
```

Catch `Throwable`, not `Exception`. A PHP `Error` that escapes a `catch (Exception)` leaves the transaction open, and every later `begin_transaction()` in the same request becomes a savepoint inside it (see [§6](#6-failure-modes)). `transaction()` does this for you.

The three methods return the `wpdb` result unchanged: `0` on success and `false` on failure. Test with `=== false`; `if (!$result)` treats every success as a failure.

Calling `commit()` or `rollback()` with no open transaction is harmless: it sends `COMMIT` or `ROLLBACK` exactly as before.

---

## 3. Nesting and savepoints

MySQL does not nest transactions — a second `START TRANSACTION` silently commits the first. So only the outermost call starts a transaction. A nested call creates a savepoint, and the inner `commit()` and `rollback()` act on that savepoint only:

| Call | Level before | SQL |
|---|---|---|
| `begin_transaction()` | 0 | `START TRANSACTION` |
| `begin_transaction()` | n ≥ 1 | `SAVEPOINT trans{n+1}` |
| `commit()` | n ≥ 2 | `RELEASE SAVEPOINT trans{n}` |
| `commit()` | 1 | `COMMIT` |
| `rollback()` | n ≥ 2 | `ROLLBACK TO SAVEPOINT trans{n}` |
| `rollback()` | 1 | `ROLLBACK` |

A service can therefore always protect its own work, whether or not its caller opened a transaction — there is no need for `create()` / `create_without_transaction()` pairs:

```php
DB::transaction(function () use ($payload, $addresses) {
    $customer = $this->customers->create($payload);

    foreach ($addresses as $address) {
        $this->addresses->create($address); // its own transaction() becomes a savepoint
    }
});
```

If the second address fails, everything — the customer and the first address — is rolled back.

Undoing one part and keeping the rest:

```php
DB::transaction(function () {
    $order = create_order();

    try {
        DB::transaction(fn () => save_optional_metadata($order));
    } catch (Throwable $e) {
        // only the metadata is gone; the order is still in the open transaction
    }
});
```

`DB::transaction_level()` returns the current depth: `0` with nothing open.

---

## 4. Rolling back to a level

`rollback()` takes an optional target level:

```php
DB::rollback();     // one level down (the default)
DB::rollback(0);    // ROLLBACK the whole transaction
DB::rollback(1);    // back to level 1 in one statement: ROLLBACK TO SAVEPOINT trans2
```

A target that is negative, or not below the current level, does nothing and returns `true`.

---

## 5. Running code after commit

```php
OrderManager::mark_payment_as_paid($id);
DB::after_commit(fn () => do_action('order_paid', $id)); // email, external API
```

- With no transaction open, the callback runs immediately.
- Inside a transaction, it runs once, after the **outermost** `COMMIT` succeeds — never after an inner commit.
- Callbacks run in the order they were registered, across all levels.
- Rolling back a level drops the callbacks registered at that level and above. An outer rollback drops everything, including callbacks from an inner level that had already committed.
- When `COMMIT` fails, no callback runs.
- The transaction is fully closed before the first callback runs, so a callback can open its own transaction or register further callbacks.
- A callback that throws is logged with `Log::error()` and the next callback still runs. `commit()` does not throw because of it: the data is already saved, and an exception would send the caller into its `catch` block and report a failure for saved data.

---

## 6. Failure modes

**A lost savepoint.** A savepoint can disappear: an InnoDB deadlock rolls back the whole transaction, and DDL (`CREATE TABLE`, `ALTER TABLE`) or a raw `START TRANSACTION` through `$wpdb` commits it. When `ROLLBACK TO SAVEPOINT` fails, `rollback()` does not throw (it usually runs inside a `catch`, where an exception would hide the original error). Instead the transaction is marked lost, and the outermost `commit()` sends `ROLLBACK`, drops all callbacks, and throws a `RuntimeException`. Success is never reported when part of the work is gone. The next transaction starts clean.

**A failed `RELEASE SAVEPOINT`** is ignored. It happens after DDL, where the work is already committed.

**A failed `COMMIT`** returns `false` from `commit()` and drops the callbacks; `transaction()` throws.

`wpdb` error output is hidden for the savepoint statements and restored afterwards, so `WP_DEBUG_DISPLAY` cannot print HTML into a REST response.

**Raw SQL is not tracked.** A transaction opened with `$wpdb->query('START TRANSACTION')` is invisible to the level counter. The WordPress test library opens one around each test; that keeps working as before.

**Two plugins, two copies of the framework.** Each bundled (scoped) copy keeps its own level, but they share `$wpdb`. One plugin can still commit a transaction the other opened.

---

## 7. Queue workers

The worker runs many jobs in one process. Before each job it records `DB::transaction_level()`, and after the job — on success or failure — it rolls back to that level before writing the job record, logging an error that names the job class. Without this, a job that leaked a transaction would turn every later commit in the process into a savepoint that never reaches the database.

Synchronous jobs (`run_sync()`) are not touched: they may legitimately run inside their caller's transaction.

---

## 8. Upgrading from 3.4

Before 3.5.0, a nested `begin_transaction()` sent a second `START TRANSACTION`, which implicitly committed the outer work. Now an outer rollback also removes the work of an inner transaction, even one that already committed. Code that (knowingly or not) relied on the implicit commit keeps less data than before — which is almost always the intended behaviour.

---

## 9. Where this differs from Laravel

- **`rollback`, not `roll_back`.** Laravel's `rollBack($toLevel)` is spelled `rollback($to_level)`, the name this method has always had.
- **No retry.** `transaction()` takes no `$attempts` argument and does not retry after a deadlock.
- **Return values, not exceptions.** `begin_transaction()`, `commit()` and `rollback()` return the `wpdb` result; they throw only for a lost savepoint. Laravel throws on every failure. `transaction()` does throw when the commit fails.
- **After-commit callbacks never throw.** Laravel lets a callback exception propagate out of `commit()`; here it is logged and the remaining callbacks run.
- **No transaction events** (`TransactionBeginning`, `TransactionCommitted`, …) and no `ShouldQueueAfterCommit` / `after_commit()` on dispatched jobs.
- **One connection.** There is no per-connection level; plugins with separate copies of the framework are not coordinated, and transactions opened with raw SQL are not detected.
- **No isolation levels.**
