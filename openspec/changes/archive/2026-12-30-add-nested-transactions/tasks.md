## 1. Test double

- [x] 1.1 Add an optional `query_results` map (SQL → return value, default `true`) to `tests/Support/Database/TestWpdb.php`, plus `hide_errors()`/`show_errors($show = true)` that return the previous value and record each toggle
- [x] 1.2 Add `tests/Unit/Database/Connection/TransactionTest.php` (extends `TestCase`, uses `make_test_connection()`) with the failing tests from section 2 before implementing

## 2. Tests (write first, see specs/database-transactions/spec.md)

- [x] 2.1 One level: exactly `START TRANSACTION`+`COMMIT`, and `START TRANSACTION`+`ROLLBACK`; return values passed through (`0` stays `0`)
- [x] 2.2 Three levels: `SAVEPOINT trans2`, `SAVEPOINT trans3`, `RELEASE SAVEPOINT trans3`, `RELEASE SAVEPOINT trans2`, `COMMIT`; level back to 0
- [x] 2.3 SQL sequences for inner-commit/outer-rollback, inner-rollback/outer-commit, two inner with the second failing (record as NOT verified on real InnoDB)
- [x] 2.4 `rollback($to_level)`: level 4 → `rollback(1)` sends `ROLLBACK TO SAVEPOINT trans2`; `rollback(0)` sends `ROLLBACK`; out-of-range sends nothing and returns `true`
- [x] 2.5 Extra `commit()`/`rollback()` at level 0 send today's SQL and never make the level negative
- [x] 2.6 `after_commit()`: immediate at level 0; inner-level callback runs once after outermost `COMMIT`; order across levels; inner rollback drops only its own; outer rollback drops all
- [x] 2.7 Throwing callback is logged, next runs, `commit()` does not throw; re-entrant callback opens its own transaction and registers another callback
- [x] 2.8 `ROLLBACK TO SAVEPOINT` fails: `rollback()` silent, outer `commit()` sends `ROLLBACK` and throws `RuntimeException`, no callback, next transaction normal
- [x] 2.9 `RELEASE SAVEPOINT` fails: outer commit succeeds; `COMMIT` returns `false`: `false` returned, no callback; savepoint statements toggle `hide_errors`/`show_errors` and restore
- [x] 2.10 `transaction()`: returns value; rolls back and rethrows on `Error` and `Exception`; nested failure leaves outer open; failed `COMMIT` throws `RuntimeException`; lost savepoint does not trigger a second `ROLLBACK`
- [x] 2.11 Worker (in `tests/Unit/Queue/WorkerTest.php`): a job that leaves a transaction open is rolled back to the starting level and logged before its record is written, and the next job's `COMMIT` is sent

## 3. Connection

- [x] 3.1 Add protected `$transactions`, `$after_commit_callbacks`, `$transaction_lost` with docblocks (`@since 3.5.0`)
- [x] 3.2 Rework `begin_transaction()`, `commit()`, `rollback($to_level = null)` per design.md; fix their docblocks (wpdb, not PDO; `@return int|bool`); document the two-framework-copies limit on `begin_transaction()`
- [x] 3.3 Add `transaction_level()`, `after_commit(callable $callback)`, `transaction(Closure $callback)` with `@since 3.5.0`
- [x] 3.4 Add a protected helper that runs a savepoint statement with wpdb errors hidden and restored

## 4. Queue worker

- [x] 4.1 In `Worker::process()`, capture `transaction_level()` before `fire(JobProcessing)` and restore it after `call_handle()` on both paths, before any record write
- [x] 4.2 Add protected `restore_transaction_level(int $level, $job)` that calls `rollback($level)` and `Log::error()`s the job class when the level differs; leave `run_sync()` unchanged

## 5. Facade, docs, changelog

- [x] 5.1 `src/Supports/Facades/DB.php`: update `begin_transaction`/`commit`/`rollback` `@method` lines (`int|bool`, `$to_level`), add `transaction`, `transaction_level`, `after_commit`
- [x] 5.2 Write `docs/transactions.md` in the `docs/cache.md` shape: quick start, nesting/savepoints, `rollback($to_level)`, `after_commit`, failure modes (lost savepoint, DDL, catching only `Exception`), queue worker, "Where this differs from Laravel" (`rollback` spelling, no `$attempts`, callback errors logged not thrown, no cross-plugin coordination, no raw-SQL detection)
- [x] 5.3 `CHANGELOG.md` `[3.5.0]`: Added (API), Changed (outer rollback now undoes inner work; nested `begin_transaction` no longer commits implicitly). Leave `composer.json` version for the release
- [x] 5.4 Note `SeedCommand`'s success-after-failure message as a follow-up; do not fix here

## 6. Verify

- [x] 6.1 `composer phpcs && composer test:unit` pass
- [x] 6.2 Report changed files, results, the untested real-DB cases, and deviations from the brief (Laravel savepoint names, `rollback($to_level)`, `transaction()` added)
