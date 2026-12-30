## Purpose

Lets framework consumers nest database transactions safely through savepoints,
defer side effects until data is durably committed, and recover a clean
transaction state in long-running queue workers.

## ADDED Requirements

### Requirement: Single-level transactions are unchanged

A transaction that is never nested SHALL send exactly the SQL it sends today
and SHALL return the database driver's result unchanged.

#### Scenario: Begin and commit

- **WHEN** a caller begins a transaction at level 0 and commits it
- **THEN** exactly `START TRANSACTION` then `COMMIT` are sent
- **AND** each call returns the driver's result unchanged (integer `0` on success)

#### Scenario: Begin and roll back

- **WHEN** a caller begins a transaction at level 0 and rolls it back
- **THEN** exactly `START TRANSACTION` then `ROLLBACK` are sent

#### Scenario: Extra commit or rollback at level 0

- **WHEN** `commit()` or `rollback()` is called with no open transaction, any number of times
- **THEN** `COMMIT` or `ROLLBACK` is sent as today
- **AND** the transaction level stays 0 and never goes negative
- **AND** no after-commit callback runs

### Requirement: Nested transactions use savepoints

Beginning a transaction while one is open SHALL create a savepoint named
`trans{n}`, where `n` is the new level. The inner commit SHALL release that
savepoint; the inner rollback SHALL roll back to it. The level SHALL be counted
even when the statement fails, so the caller's `commit()`/`rollback()` stays balanced.

#### Scenario: Three levels

- **WHEN** a caller begins three times, then commits three times
- **THEN** the SQL is `START TRANSACTION`, `SAVEPOINT trans2`, `SAVEPOINT trans3`, `RELEASE SAVEPOINT trans3`, `RELEASE SAVEPOINT trans2`, `COMMIT`
- **AND** the transaction level is 0 afterwards

#### Scenario: Inner commit, outer rollback

- **WHEN** an inner transaction commits and the outer transaction then rolls back
- **THEN** `ROLLBACK` is the last statement sent and no work of either level is kept

#### Scenario: Inner rollback, outer commit

- **WHEN** an inner transaction rolls back and the outer transaction then commits
- **THEN** `ROLLBACK TO SAVEPOINT trans2` and then `COMMIT` are sent, keeping only the outer work

#### Scenario: Second inner transaction fails

- **WHEN** two inner transactions run in sequence, the first commits, the second rolls back, and the outer commits
- **THEN** the first inner and the outer work are kept

#### Scenario: Level reported

- **WHEN** `transaction_level()` is called
- **THEN** it returns the current nesting depth as an integer, 0 with no open transaction

### Requirement: Rollback to a given level

`rollback($to_level)` SHALL accept an optional target level. `null` SHALL roll
back one level. `0` SHALL send `ROLLBACK`. A level between 1 and the current
level minus one SHALL send one `ROLLBACK TO SAVEPOINT trans{to_level + 1}` and
set the level to `to_level`. A negative level, or one at or above the current
level, SHALL send nothing and return `true`.

#### Scenario: Jump several levels

- **WHEN** the level is 4 and `rollback(1)` is called
- **THEN** exactly `ROLLBACK TO SAVEPOINT trans2` is sent and the level is 1

#### Scenario: Roll back to zero

- **WHEN** the level is 3 and `rollback(0)` is called
- **THEN** exactly `ROLLBACK` is sent and the level is 0

#### Scenario: Out-of-range target

- **WHEN** the level is 2 and `rollback(2)`, `rollback(5)` or `rollback(-1)` is called
- **THEN** no SQL is sent, `true` is returned, and the level stays 2

### Requirement: Closure transactions

`transaction(Closure $callback)` SHALL begin a transaction, call the callback
with the connection, commit, and return the callback's value. When the callback
throws, it SHALL roll back one level and rethrow the original throwable. When the
outermost `COMMIT` fails, it SHALL throw a `RuntimeException` that includes the
database error. It SHALL NOT retry.

#### Scenario: Success

- **WHEN** the callback returns a value
- **THEN** the transaction is committed and that value is returned

#### Scenario: Callback throws

- **WHEN** the callback throws any `Throwable`
- **THEN** the level it opened is rolled back and the same throwable propagates

#### Scenario: Nested inside an open transaction

- **WHEN** `transaction()` is called at level 1
- **THEN** it uses a savepoint, and its failure leaves the outer transaction open and its work intact

#### Scenario: Commit fails

- **WHEN** the outermost `COMMIT` returns failure
- **THEN** a `RuntimeException` carrying the database error is thrown and no after-commit callback runs

### Requirement: After-commit callbacks

`after_commit(callable $callback)` SHALL run the callback immediately when no
transaction is open. Otherwise it SHALL run the callback only after the
outermost `COMMIT` succeeds, in registration order across levels. Before the
first callback runs, the level SHALL be 0 and the queue SHALL be empty, so a
callback can open its own transaction and register further callbacks. A
callback that throws SHALL be logged and SHALL NOT stop later callbacks or make
`commit()` throw.

#### Scenario: No open transaction

- **WHEN** `after_commit()` is called at level 0
- **THEN** the callback runs immediately

#### Scenario: Registered at an inner level

- **WHEN** a callback is registered at level 2 and both levels commit
- **THEN** it runs once, after the outermost `COMMIT`, and not after the inner commit

#### Scenario: Order across levels

- **WHEN** callbacks A (level 1), B (level 2) and C (level 1, after B's level committed) are registered
- **THEN** they run A, B, C

#### Scenario: Inner rollback drops only its own callbacks

- **WHEN** an inner level with a callback rolls back and the outer commits
- **THEN** the inner callback does not run and the outer callbacks run

#### Scenario: Outer rollback drops all callbacks

- **WHEN** an inner level with a callback commits and the outer then rolls back
- **THEN** no callback runs

#### Scenario: Throwing callback

- **WHEN** one callback throws during the outermost commit
- **THEN** the error is logged, the next callback runs, and `commit()` returns normally

#### Scenario: Re-entrant callback

- **WHEN** a callback begins and commits its own transaction and registers another callback
- **THEN** its transaction runs as a top-level transaction and the newly registered callback runs after that commit

#### Scenario: Outermost COMMIT fails

- **WHEN** `COMMIT` returns `false`
- **THEN** `commit()` returns `false`, the level is 0, and no callback runs

### Requirement: Lost savepoints are not reported as success

When `ROLLBACK TO SAVEPOINT` fails, the transaction SHALL be marked lost
without throwing. The outermost `commit()` of a lost transaction SHALL send
`ROLLBACK`, reset the level to 0, drop all callbacks, and throw a
`RuntimeException`. A failed `RELEASE SAVEPOINT` SHALL NOT mark it lost. Driver
error output SHALL be suppressed for savepoint statements and the previous
setting restored. The next transaction SHALL start clean.

#### Scenario: Rollback to savepoint fails

- **WHEN** `ROLLBACK TO SAVEPOINT trans2` returns failure
- **THEN** `rollback()` does not throw
- **AND** the outermost `commit()` sends `ROLLBACK`, throws `RuntimeException`, and runs no callback
- **AND** a following transaction commits normally

#### Scenario: Release savepoint fails

- **WHEN** `RELEASE SAVEPOINT trans2` returns failure
- **THEN** the outer commit sends `COMMIT` and succeeds

### Requirement: Queue worker restores the transaction level

The queue worker SHALL record the transaction level before each job and, after
the job succeeds or fails, roll back to that level before writing the job
record. It SHALL log an error naming the job class when it had to roll back.
Synchronous job execution SHALL NOT do this.

#### Scenario: Job leaves a transaction open

- **WHEN** a job begins a transaction and does not close it
- **THEN** the worker rolls back to the starting level, logs an error with the job class, and the job record is written outside the leaked transaction
- **AND** the next job's data is committed
