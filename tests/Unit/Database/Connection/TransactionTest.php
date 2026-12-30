<?php

namespace Framework\Tests\Unit\Database\Connection;

use Error;
use Framework\Database\Connection\Connection;
use Framework\Managers\LogManager;
use Framework\Tests\Support\Queue\RecordingLogger;
use Framework\Tests\Unit\TestCase;
use RuntimeException;

class TransactionTest extends TestCase
{
    protected Connection $connection;

    protected RecordingLogger $log;

    protected function setUp(): void
    {
        parent::setUp();

        $this->log = new RecordingLogger();
        $this->bootstrap_application()->instance(LogManager::class, $this->log);
        $this->connection = $this->make_test_connection();
    }

    protected function connect(array $query_results): void
    {
        $this->connection = $this->make_test_connection(['query_results' => $query_results]);
    }

    protected function queries(): array
    {
        global $wpdb;

        return $wpdb->queries;
    }

    public function test_one_level_commit_sends_only_start_and_commit_and_passes_results_through(): void
    {
        $this->connect(['START TRANSACTION' => 0, 'COMMIT' => 0]);

        $this->assertSame(0, $this->connection->begin_transaction());
        $this->assertSame(1, $this->connection->transaction_level());
        $this->assertSame(0, $this->connection->commit());

        $this->assertSame(['START TRANSACTION', 'COMMIT'], $this->queries());
        $this->assertSame(0, $this->connection->transaction_level());
    }

    public function test_one_level_rollback_sends_only_start_and_rollback(): void
    {
        $this->connection->begin_transaction();
        $this->connection->rollback();

        $this->assertSame(['START TRANSACTION', 'ROLLBACK'], $this->queries());
        $this->assertSame(0, $this->connection->transaction_level());
    }

    public function test_three_levels_use_savepoints_named_after_the_new_level(): void
    {
        $this->connection->begin_transaction();
        $this->connection->begin_transaction();
        $this->connection->begin_transaction();
        $this->assertSame(3, $this->connection->transaction_level());

        $this->connection->commit();
        $this->connection->commit();
        $this->connection->commit();

        $this->assertSame([
            'START TRANSACTION',
            'SAVEPOINT trans2',
            'SAVEPOINT trans3',
            'RELEASE SAVEPOINT trans3',
            'RELEASE SAVEPOINT trans2',
            'COMMIT',
        ], $this->queries());
        $this->assertSame(0, $this->connection->transaction_level());
    }

    public function test_inner_commit_then_outer_rollback_ends_with_a_full_rollback(): void
    {
        $this->connection->begin_transaction();
        $this->connection->begin_transaction();
        $this->connection->commit();
        $this->connection->rollback();

        $this->assertSame(['START TRANSACTION', 'SAVEPOINT trans2', 'RELEASE SAVEPOINT trans2', 'ROLLBACK'], $this->queries());
    }

    public function test_inner_rollback_then_outer_commit_rolls_back_to_the_savepoint_only(): void
    {
        $this->connection->begin_transaction();
        $this->connection->begin_transaction();
        $this->connection->rollback();
        $this->connection->commit();

        $this->assertSame(['START TRANSACTION', 'SAVEPOINT trans2', 'ROLLBACK TO SAVEPOINT trans2', 'COMMIT'], $this->queries());
    }

    public function test_a_failing_second_inner_transaction_keeps_the_first(): void
    {
        $this->connection->begin_transaction();
        $this->connection->begin_transaction();
        $this->connection->commit();
        $this->connection->begin_transaction();
        $this->connection->rollback();
        $this->connection->commit();

        $this->assertSame([
            'START TRANSACTION',
            'SAVEPOINT trans2',
            'RELEASE SAVEPOINT trans2',
            'SAVEPOINT trans2',
            'ROLLBACK TO SAVEPOINT trans2',
            'COMMIT',
        ], $this->queries());
    }

    public function test_rollback_to_a_level_jumps_in_one_statement(): void
    {
        foreach (range(1, 4) as $ignored) {
            $this->connection->begin_transaction();
        }

        $this->connection->rollback(1);

        $this->assertSame('ROLLBACK TO SAVEPOINT trans2', $this->queries()[4]);
        $this->assertCount(5, $this->queries());
        $this->assertSame(1, $this->connection->transaction_level());
    }

    public function test_rollback_to_zero_sends_a_full_rollback(): void
    {
        foreach (range(1, 3) as $ignored) {
            $this->connection->begin_transaction();
        }

        $this->connection->rollback(0);

        $this->assertSame('ROLLBACK', $this->queries()[3]);
        $this->assertSame(0, $this->connection->transaction_level());
    }

    public function test_rollback_to_an_out_of_range_level_is_a_no_op(): void
    {
        $this->connection->begin_transaction();
        $this->connection->begin_transaction();

        $this->assertTrue($this->connection->rollback(2));
        $this->assertTrue($this->connection->rollback(5));
        $this->assertTrue($this->connection->rollback(-1));

        $this->assertCount(2, $this->queries());
        $this->assertSame(2, $this->connection->transaction_level());
    }

    public function test_extra_commit_and_rollback_at_level_zero_send_todays_sql_and_stay_at_zero(): void
    {
        $this->connection->commit();
        $this->connection->rollback();
        $this->connection->rollback();
        $this->connection->commit();

        $this->assertSame(['COMMIT', 'ROLLBACK', 'ROLLBACK', 'COMMIT'], $this->queries());
        $this->assertSame(0, $this->connection->transaction_level());

        $this->connection->begin_transaction();
        $this->connection->commit();
        $this->assertSame('START TRANSACTION', $this->queries()[4]);
        $this->assertSame('COMMIT', $this->queries()[5]);
    }

    public function test_after_commit_with_no_transaction_runs_at_once(): void
    {
        $ran = false;
        $this->connection->after_commit(function () use (&$ran) {
            $ran = true;
        });

        $this->assertTrue($ran);
    }

    public function test_an_inner_callback_runs_once_after_the_outermost_commit(): void
    {
        $runs = 0;
        $this->connection->begin_transaction();
        $this->connection->begin_transaction();
        $this->connection->after_commit(function () use (&$runs) {
            $runs++;
        });
        $this->connection->commit();

        $this->assertSame(0, $runs);

        $this->connection->commit();

        $this->assertSame(1, $runs);
    }

    public function test_callbacks_run_in_registration_order_across_levels(): void
    {
        $order = [];
        $record = function ($name) use (&$order) {
            return function () use (&$order, $name) {
                $order[] = $name;
            };
        };

        $this->connection->begin_transaction();
        $this->connection->after_commit($record('A'));
        $this->connection->begin_transaction();
        $this->connection->after_commit($record('B'));
        $this->connection->commit();
        $this->connection->after_commit($record('C'));
        $this->connection->commit();

        $this->assertSame(['A', 'B', 'C'], $order);
    }

    public function test_an_inner_rollback_drops_only_its_own_callbacks(): void
    {
        $order = [];
        $this->connection->begin_transaction();
        $this->connection->after_commit(function () use (&$order) {
            $order[] = 'outer';
        });
        $this->connection->begin_transaction();
        $this->connection->after_commit(function () use (&$order) {
            $order[] = 'inner';
        });
        $this->connection->rollback();
        $this->connection->commit();

        $this->assertSame(['outer'], $order);
    }

    public function test_an_outer_rollback_drops_all_callbacks_including_committed_inner_ones(): void
    {
        $ran = false;
        $this->connection->begin_transaction();
        $this->connection->begin_transaction();
        $this->connection->after_commit(function () use (&$ran) {
            $ran = true;
        });
        $this->connection->commit();
        $this->connection->rollback();

        $this->assertFalse($ran);

        $this->connection->begin_transaction();
        $this->connection->commit();

        $this->assertFalse($ran);
    }

    public function test_a_throwing_callback_is_logged_and_the_next_one_still_runs(): void
    {
        $ran = false;
        $this->connection->begin_transaction();
        $this->connection->after_commit(function () {
            throw new Error('mail server down');
        });
        $this->connection->after_commit(function () use (&$ran) {
            $ran = true;
        });

        $this->connection->commit();

        $this->assertTrue($ran);
        $this->assertCount(1, $this->log->errors);
        $this->assertStringContainsString('mail server down', $this->log->errors[0]);
    }

    public function test_a_callback_can_open_its_own_transaction_and_register_another_callback(): void
    {
        $ran = false;
        $connection = $this->connection;
        $connection->begin_transaction();
        $connection->after_commit(function () use ($connection, &$ran) {
            $connection->begin_transaction();
            $connection->after_commit(function () use (&$ran) {
                $ran = true;
            });
            $connection->commit();
        });

        $connection->commit();

        $this->assertTrue($ran);
        $this->assertSame(['START TRANSACTION', 'COMMIT', 'START TRANSACTION', 'COMMIT'], $this->queries());
        $this->assertSame(0, $connection->transaction_level());
    }

    public function test_a_lost_savepoint_makes_the_outer_commit_roll_back_and_throw(): void
    {
        global $wpdb;

        $this->connect(['ROLLBACK TO SAVEPOINT trans2' => false]);
        $ran = false;

        $this->connection->begin_transaction();
        $this->connection->after_commit(function () use (&$ran) {
            $ran = true;
        });
        $this->connection->begin_transaction();
        $this->assertFalse($this->connection->rollback());

        try {
            $this->connection->commit();
            $this->fail('The outer commit must throw when a savepoint was lost.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('savepoint', $exception->getMessage());
        }

        $this->assertSame('ROLLBACK', $this->queries()[3]);
        $this->assertCount(4, $this->queries());
        $this->assertFalse($ran);
        $this->assertSame(0, $this->connection->transaction_level());

        $wpdb->queries = [];
        $this->connection->begin_transaction();
        $this->connection->commit();
        $this->assertSame(['START TRANSACTION', 'COMMIT'], $this->queries());
    }

    public function test_a_failed_release_does_not_stop_the_outer_commit(): void
    {
        $this->connect(['RELEASE SAVEPOINT trans2' => false]);
        $ran = false;

        $this->connection->begin_transaction();
        $this->connection->begin_transaction();
        $this->connection->after_commit(function () use (&$ran) {
            $ran = true;
        });
        $this->connection->commit();

        $this->assertTrue($this->connection->commit());
        $this->assertTrue($ran);
    }

    public function test_a_failed_commit_returns_false_and_runs_no_callback(): void
    {
        $this->connect(['COMMIT' => false]);
        $ran = false;

        $this->connection->begin_transaction();
        $this->connection->after_commit(function () use (&$ran) {
            $ran = true;
        });

        $this->assertFalse($this->connection->commit());
        $this->assertFalse($ran);
        $this->assertSame(0, $this->connection->transaction_level());
    }

    public function test_savepoint_statements_hide_wpdb_errors_and_restore_the_setting(): void
    {
        global $wpdb;

        $this->connection->begin_transaction();
        $this->assertSame([], $wpdb->error_toggles);

        $this->connection->begin_transaction();
        $this->connection->commit();
        $this->connection->begin_transaction();
        $this->connection->rollback();

        $this->assertSame([false, true, false, true, false, true, false, true], $wpdb->error_toggles);
        $this->assertTrue($wpdb->show_errors);
    }

    public function test_transaction_commits_and_returns_the_callback_value(): void
    {
        $result = $this->connection->transaction(function ($connection) {
            $this->assertSame($this->connection, $connection);

            return 'saved';
        });

        $this->assertSame('saved', $result);
        $this->assertSame(['START TRANSACTION', 'COMMIT'], $this->queries());
    }

    public function test_transaction_rolls_back_and_rethrows_errors_and_exceptions(): void
    {
        foreach ([new Error('fatal'), new RuntimeException('bad')] as $thrown) {
            try {
                $this->connection->transaction(function () use ($thrown) {
                    throw $thrown;
                });
                $this->fail('transaction() must rethrow.');
            } catch (\Throwable $caught) {
                $this->assertSame($thrown, $caught);
            }
        }

        $this->assertSame(['START TRANSACTION', 'ROLLBACK', 'START TRANSACTION', 'ROLLBACK'], $this->queries());
        $this->assertSame(0, $this->connection->transaction_level());
    }

    public function test_a_failing_nested_transaction_leaves_the_outer_one_open(): void
    {
        $this->connection->begin_transaction();

        try {
            $this->connection->transaction(function () {
                throw new RuntimeException('metadata');
            });
        } catch (RuntimeException $ignored) {
        }

        $this->assertSame(1, $this->connection->transaction_level());
        $this->connection->commit();

        $this->assertSame(['START TRANSACTION', 'SAVEPOINT trans2', 'ROLLBACK TO SAVEPOINT trans2', 'COMMIT'], $this->queries());
    }

    public function test_transaction_throws_when_the_commit_fails(): void
    {
        $this->connection = $this->make_test_connection(['query_results' => ['COMMIT' => false], 'last_error' => 'Lock wait timeout']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Lock wait timeout');

        $this->connection->transaction(function () {
            return true;
        });
    }

    public function test_transaction_does_not_roll_back_twice_after_a_lost_savepoint(): void
    {
        $this->connect(['ROLLBACK TO SAVEPOINT trans2' => false]);

        try {
            $this->connection->transaction(function ($connection) {
                $connection->begin_transaction();
                $connection->rollback();
            });
            $this->fail('A lost savepoint must surface.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('savepoint', $exception->getMessage());
        }

        $this->assertSame(['START TRANSACTION', 'SAVEPOINT trans2', 'ROLLBACK TO SAVEPOINT trans2', 'ROLLBACK'], $this->queries());
    }
}
