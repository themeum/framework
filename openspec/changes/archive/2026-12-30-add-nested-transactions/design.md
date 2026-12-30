## Context

`Connection` wraps the global `$wpdb` and is bound as a container singleton
(`CoreServiceProvider`), so per-process transaction state can live on it.
`DatabaseManager` (the `DB` facade's target) forwards unknown calls to
`Connection` via `__call`, so new public methods need no forwarding code.
`wpdb::query()` returns `int|bool`: `0` for a successful `START TRANSACTION`,
`false` on failure. The unit suite runs against `tests/Support/Database/TestWpdb`,
which records SQL and always returns `true`; there is no MySQL suite.

See proposal.md for motivation and specs/database-transactions/spec.md for the
required behaviour.

## Goals / Non-Goals

**Goals:**

- Laravel-shaped API in the framework's snake_case: `begin_transaction`,
  `commit`, `rollback($to_level = null)`, `transaction`, `transaction_level`,
  `after_commit`.
- Zero change to the SQL and return values of a single-level transaction.

**Non-Goals:**

- Deadlock retry (`$attempts`), isolation levels.
- Detecting transactions opened with raw SQL (the WP test library opens one).
- Coordinating levels between two plugins that each bundle a scoped copy of
  the framework — they share `$wpdb` but not the counter. Documented in
  `begin_transaction()`'s docblock and in docs.
- `SeedCommand`'s success message after a failure (separate fix).
- A real-database test suite.

## Decisions

### State on `Connection`

Three protected properties: `$transactions` (int level), `$after_commit_callbacks`
(array keyed by level, each a list of callables), `$transaction_lost` (bool).
Beginning at level 0 resets the callbacks and the lost flag.
*Alternative:* a separate `TransactionManager` like Laravel's
`DatabaseTransactionsManager`. Rejected — one connection, one consumer; a
second class adds a binding and indirection for no behaviour.

### Savepoint naming: `trans{new level}`

Laravel's convention. It makes `rollback($to_level)` a single statement,
`ROLLBACK TO SAVEPOINT trans{to_level + 1}`. *Alternative:* the brief's
`sp_{old level}`; same information, but not Laravel's SQL.

### `rollback($to_level = null)`

`null` → `level - 1`, preserving today's call. At level 0 with `null`, plain
`ROLLBACK` is still sent (SeedCommand relies on harmless extra calls).
Explicit `0` → `ROLLBACK`. Out of range → no SQL, return `true` (Laravel's
silent return). Callbacks at all levels above the target are dropped; the
target's own callbacks are kept. Adding an optional trailing parameter is
compatible for callers; no consumer currently overrides `rollback()`.
The worker uses one `rollback($level_before)` call instead of a loop.

### Commit order and callback dispatch

Outermost commit: send `COMMIT`, then — whatever the result — take the
level-1 queue, set level 0 and clear all queues, then run the queue only if
`COMMIT` succeeded. Clearing before running is what makes callbacks
re-entrant. Each callback runs in its own `try`/`catch (Throwable)` and failures
go to `Log::error()` with the exception message. Inner commit appends the
level's queue to the parent's, preserving registration order.

Laravel lets a callback exception propagate; we log instead because callers
write `try { …; DB::commit(); } catch { DB::rollback(); throw; }`, and an
exception from a post-commit callback would report failure for saved data.
Listed in docs' "differs from Laravel" section.

### Failure handling

- Return values pass through untouched; failure is tested with `=== false`
  (never `!$result`, which treats `0` as failure).
- The level is incremented/decremented even when the statement fails.
- `ROLLBACK TO SAVEPOINT` → `false`: set `$transaction_lost`, no throw (it runs
  in `catch` blocks and would mask the original error).
- `RELEASE SAVEPOINT` → `false`: ignore (happens after implicit commits from DDL,
  where the work is already durable).
- Outermost `commit()` with `$transaction_lost`: send `ROLLBACK`, reset level and
  callbacks and flag, throw `RuntimeException` ("a savepoint was lost …").
- Savepoint statements run between `$previous = $this->db->hide_errors()` and
  `$this->db->show_errors($previous)` so `WP_DEBUG_DISPLAY` cannot print HTML
  into REST responses. `START TRANSACTION`/`COMMIT`/`ROLLBACK` keep today's
  behaviour untouched.

### `transaction(Closure $callback)`

```
$this->begin_transaction();
try { $result = $callback($this); }
catch (Throwable $e) { $this->rollback(); throw $e; }
if ($this->commit() === false) throw new RuntimeException(... last_error);
return $result;
```

The commit sits outside the `try`, so a lost-savepoint `RuntimeException` from
`commit()` (which has already rolled back) is not followed by a second
rollback. Only the outermost `COMMIT` can return `false` meaningfully — an
inner commit's failed `RELEASE` is deliberately ignored, so the `false` check
is guarded by "the level was 1 before commit".

### Queue worker

In `Worker::process()`, read `transaction_level()` before
`fire(JobProcessing)`, and right after `call_handle()` — in both the success
path and the `catch (Throwable)` — call a protected
`restore_transaction_level($level, $job)` before `handle_exception`,
`fail_job`, `release` or `delete`. It does nothing when the level matches;
otherwise `rollback($level)` and `Log::error()` naming the job class.
`run_sync()` is unchanged: a sync job may legitimately run inside its caller's
transaction.

### Test double

`TestWpdb` gains an optional `query_results` map (SQL string → return value,
default `true`) and `hide_errors()`/`show_errors()` that record the toggle.
Unit tests assert the exact `$wpdb->queries` sequence. Real-InnoDB scenarios
(spec: inner commit/outer rollback, inner rollback/outer commit, second inner
fails) are covered only as SQL sequences and reported as not verified on a
real database.

## Risks / Trade-offs

- [Behavioural change: outer rollback now undoes inner committed work] →
  CHANGELOG "Changed" entry for 3.5.0 and a docs section on it.
- [A caller that catches only `Exception` leaves a level open; later
  `begin_transaction()` calls become savepoints that never commit] →
  worker restoration covers queue jobs; docs tell request code to use
  `transaction()` or catch `Throwable`.
- [Two bundled copies of the framework share `$wpdb` but not the level] →
  documented limit; out of scope.
- [Raw `START TRANSACTION` or DDL through `$wpdb` silently ends the transaction]
  → surfaces as a lost savepoint (throw on outer commit) or an ignored
  `RELEASE` failure; documented.
- [No real-DB verification] → stated explicitly in the change report.

## Migration Plan

Additive. Release as `3.5.0`; consumers can delete their
`*_without_transaction()` twins once upgraded. Rollback = downgrade to 3.4.x.
