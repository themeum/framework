<?php

namespace Example\App\Http\Controllers;

use Example\App\Models\Tag;
use Framework\Http\Request;
use Framework\Supports\Facades\DB;
use RuntimeException;
use Throwable;

use function Framework\response;

/**
 * Demonstrates nested transactions (savepoints) and DB::after_commit().
 *
 * Each scenario writes tags named "tx-demo-<scenario>-...", reports which ones
 * survived, and the route deletes every demo tag before answering, so it can be
 * called repeatedly.
 */
class TransactionController
{
	protected const PREFIX = 'tx-demo-';

	public function index(Request $request)
	{
		try {
			$scenarios = [
				'inner_commit_outer_rollback' => $this->inner_commit_outer_rollback(),
				'inner_rollback_outer_commit' => $this->inner_rollback_outer_commit(),
				'second_inner_fails' => $this->second_inner_fails(),
				'rollback_to_level' => $this->rollback_to_level(),
				'after_commit' => $this->after_commit(),
			];
		} finally {
			Tag::query()->where_like('name', static::PREFIX . '%')->delete();
		}

		return response()->json([
			'level_after_all_scenarios' => DB::transaction_level(),
			'scenarios' => $scenarios,
		]);
	}

	/**
	 * Example 1 of the brief: a service commits its own (inner) transaction, the
	 * caller later fails. Before savepoints the customer survived; now nothing does.
	 */
	protected function inner_commit_outer_rollback()
	{
		$scenario = 'inner-commit-outer-rollback';

		try {
			DB::transaction(function () use ($scenario) {
				$this->tag($scenario, 'customer');

				DB::transaction(function () use ($scenario) {
					$this->tag($scenario, 'address-1'); // SAVEPOINT trans2 ... RELEASE SAVEPOINT trans2
				});

				throw new RuntimeException('address 2 failed');
			});
		} catch (RuntimeException $e) {
			// ROLLBACK: the customer and address 1 are both gone.
		}

		return [
			'sql' => ['START TRANSACTION', 'INSERT customer', 'SAVEPOINT trans2', 'INSERT address-1', 'RELEASE SAVEPOINT trans2', 'ROLLBACK'],
			'expected' => [],
			'kept' => $this->kept($scenario),
		];
	}

	/**
	 * Example 4: undo one part, keep the rest.
	 */
	protected function inner_rollback_outer_commit()
	{
		$scenario = 'inner-rollback-outer-commit';

		DB::begin_transaction();
		$this->tag($scenario, 'order');

		try {
			DB::begin_transaction();               // SAVEPOINT trans2
			$this->tag($scenario, 'metadata');
			throw new RuntimeException('metadata failed');
		} catch (Throwable $e) {
			DB::rollback();                        // ROLLBACK TO SAVEPOINT trans2
		}

		DB::commit();                              // COMMIT: the order is saved

		return [
			'sql' => ['START TRANSACTION', 'INSERT order', 'SAVEPOINT trans2', 'INSERT metadata', 'ROLLBACK TO SAVEPOINT trans2', 'COMMIT'],
			'expected' => ['order'],
			'kept' => $this->kept($scenario),
		];
	}

	/**
	 * Two inner transactions in sequence; the second fails and is caught.
	 */
	protected function second_inner_fails()
	{
		$scenario = 'second-inner-fails';

		DB::transaction(function () use ($scenario) {
			$this->tag($scenario, 'outer');

			DB::transaction(function () use ($scenario) {
				$this->tag($scenario, 'first');
			});

			try {
				DB::transaction(function () use ($scenario) {
					$this->tag($scenario, 'second');
					throw new RuntimeException('second failed');
				});
			} catch (RuntimeException $e) {
				// only "second" is rolled back
			}
		});

		return [
			'expected' => ['first', 'outer'],
			'kept' => $this->kept($scenario),
		];
	}

	/**
	 * rollback($to_level) unwinds several levels in one statement.
	 */
	protected function rollback_to_level()
	{
		$scenario = 'rollback-to-level';
		$levels = [];

		DB::begin_transaction();                   // level 1
		$this->tag($scenario, 'level-1');
		DB::begin_transaction();                   // level 2: SAVEPOINT trans2
		$this->tag($scenario, 'level-2');
		DB::begin_transaction();                   // level 3: SAVEPOINT trans3
		$this->tag($scenario, 'level-3');
		$levels['before_rollback'] = DB::transaction_level();

		DB::rollback(1);                           // ROLLBACK TO SAVEPOINT trans2
		$levels['after_rollback'] = DB::transaction_level();

		DB::commit();                              // COMMIT
		$levels['after_commit'] = DB::transaction_level();

		return [
			'levels' => $levels,
			'expected' => ['level-1'],
			'kept' => $this->kept($scenario),
		];
	}

	/**
	 * Callbacks wait for the outermost COMMIT; a rolled-back level drops its own.
	 */
	protected function after_commit()
	{
		$scenario = 'after-commit';
		$events = [];

		DB::begin_transaction();
		$this->tag($scenario, 'order');
		DB::after_commit(function () use (&$events) {
			$events[] = 'order_paid (registered at level 1)';
		});

		DB::begin_transaction();
		DB::after_commit(function () use (&$events) {
			$events[] = 'receipt_sent (registered at level 2, committed)';
		});
		DB::commit();
		$events[] = '-- inner commit: nothing ran yet --';

		DB::begin_transaction();
		DB::after_commit(function () use (&$events) {
			$events[] = 'never runs: its level was rolled back';
		});
		DB::rollback();

		DB::after_commit(function () {
			throw new RuntimeException('a failing callback is logged, the others still run');
		});

		DB::commit();
		$events[] = '-- outermost commit done --';

		DB::after_commit(function () use (&$events) {
			$events[] = 'immediate (no transaction open)';
		});

		return [
			'events' => $events,
			'kept' => $this->kept($scenario),
		];
	}

	protected function tag(string $scenario, string $name)
	{
		$full_name = static::PREFIX . $scenario . '-' . $name;

		return Tag::create([
			'name' => $full_name,
			'slug' => $full_name . '-' . uniqid(),
		]);
	}

	protected function kept(string $scenario)
	{
		$prefix = static::PREFIX . $scenario . '-';

		return array_map(function ($name) use ($prefix) {
			return substr($name, strlen($prefix));
		}, Tag::query()->where_like('name', $prefix . '%')->order_by('name')->pluck('name')->all());
	}
}
