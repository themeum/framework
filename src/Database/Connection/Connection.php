<?php
/**
 * Manage a shared PDO database connection.
 * Provide a singleton-style access point to a configured PDO instance 
 * used by the ORM for executing queries and transactions.
 * Handles DSN construction, error mode configuration, and connection lifecycle.
 * Consumers request the instance rather than constructing connections directly.
 *
 * @package    Framework
 * @subpackage Database\Connection
 * @since      1.0.0
 */
namespace Framework\Database\Connection;

defined('ABSPATH') || exit;

use Closure;
use DateTimeInterface;
use Framework\Database\Query\Expression;
use Framework\Database\Query\Model;
use Framework\Database\Query\QueryBuilder;
use Framework\Database\Query\QueryCompiler;
use Framework\Database\Schema\Compiler as SchemaCompiler;
use Framework\Exceptions\QueryException;
use Framework\Exceptions\UniqueConstraintViolationException;
use Framework\Supports\Facades\Log;
use Exception;
use RuntimeException;
use Throwable;

use function Framework\collection;
use function Framework\Polyfill\str_contains;
use function Framework\throw_anyway;
use function Framework\throw_if;

class Connection
{
    /**
     * The database connection instance.
     *
     * @var \wpdb
     *
     * @since 1.0.0
     */
    protected $db;

    /**
     * The last inserted ID.
     *
     * @var int
     *
     * @since 1.0.0
     */
    protected $last_insert_id = 0;

    /**
     * Whether to log the queries
     *
     * @var bool
     *
     * @since 1.0.0
     */
    protected $is_logging_queries = false;

    /**
     * The query log
     *
     * @var array
     *
     * @since 1.0.0
     */
    protected $query_log = [];

    /**
     * The total duration of the queries
     *
     * @var float
     *
     * @since 1.0.0
     */
    protected $total_query_duration = 0.0;

    /**
     * The open transaction level: 0 for none, 1 for a transaction, more for savepoints.
     *
     * @var int
     *
     * @since 3.5.0
     */
    protected $transactions = 0;

    /**
     * The after-commit callbacks, keyed by the level that registered them.
     *
     * @var array<int, callable[]>
     *
     * @since 3.5.0
     */
    protected $after_commit_callbacks = [];

    /**
     * Whether a ROLLBACK TO SAVEPOINT failed, so part of the transaction's work is gone.
     *
     * @var bool
     *
     * @since 3.5.0
     */
    protected $transaction_lost = false;

    /**
     * Initialize the connection with the given configuration.
     *
     * Accepts an array of database settings and immediately attempts to
     * establish a PDO connection using those values. Instances should be
     * requested via the instance methods rather than direct construction.
     *
     * @return void
     *
     * @since 1.0.0
     */
    public function __construct()
    {
        $this->connect();
    }

    /**
     * Establish the underlying PDO connection.
     *
     * Builds a MySQL DSN using charset and port defaults when not provided,
     * then creates the PDO with exceptions enabled and native prepared
     * statements. Throws an exception when connection fails.
     *
     * @return void
     *
     * @throws \Exception
     *
     * @since 1.0.0
     */
    protected function connect()
    {
        try {
            global $wpdb;
            $this->db = $wpdb;
        } catch (Exception $error) {
            throw_anyway("Database connection failed: " . $error->getMessage());
        }
    }

    /**
     * Get the underlying PDO instance.
     *
     * Exposes the PDO object for lower-level operations or integrations that
     * require direct database access beyond the ORM's query builder.
     *
     * @return \wpdb The active PDO connection object
     *
     * @since 1.0.0
     */
    public function get_db()
    {
        return $this->db;
    }

    /**
     * Begin a database transaction, or a savepoint when one is already open.
     *
     * MySQL does not nest transactions: a second START TRANSACTION commits the
     * first. So only the outermost call starts one; a nested call creates
     * savepoint trans{n}, named after the new level, which the matching commit()
     * releases and rollback() returns to. The level is counted even when the
     * statement fails, so the caller's commit() or rollback() stays balanced.
     *
     * The level lives on this connection only. Two plugins that each bundle
     * their own copy of the framework share $wpdb but not the level, so one can
     * still commit the other's transaction. Transactions opened with raw SQL
     * are not detected either.
     *
     * @return int|bool The wpdb result: 0 on success, false on failure.
     *
     * @since 1.0.0
     */
    public function begin_transaction()
    {
        if ($this->transactions === 0) {
            $this->reset_transaction_state();
            $this->transactions = 1;

            return $this->db->query('START TRANSACTION');
        }

        $this->transactions++;

        return $this->run_savepoint_statement('SAVEPOINT trans' . $this->transactions);
    }

    /**
     * Commit the current transaction level.
     *
     * An inner level releases its savepoint and hands its after-commit
     * callbacks to the parent level. The outermost level sends COMMIT and then
     * runs every queued callback. A failed RELEASE is ignored: it happens after
     * DDL has already committed the work implicitly.
     *
     * @return int|bool The wpdb result: 0 on success, false on failure.
     *
     * @throws \RuntimeException When a savepoint of this transaction was lost; the work is rolled back.
     *
     * @since 1.0.0
     */
    public function commit()
    {
        if ($this->transactions === 0) {
            return $this->db->query('COMMIT');
        }

        if ($this->transactions > 1) {
            $level = $this->transactions;
            $result = $this->run_savepoint_statement('RELEASE SAVEPOINT trans' . $level);

            $this->transactions--;
            $this->after_commit_callbacks[$this->transactions] = array_merge(
                $this->after_commit_callbacks[$this->transactions] ?? [],
                $this->after_commit_callbacks[$level] ?? []
            );
            unset($this->after_commit_callbacks[$level]);

            return $result;
        }

        if ($this->transaction_lost) {
            $this->db->query('ROLLBACK');
            $this->reset_transaction_state();

            throw new RuntimeException(
                'The database transaction was rolled back because one of its savepoints was lost; '
                . 'none of its work was saved.'
            );
        }

        $result = $this->db->query('COMMIT');
        $callbacks = $this->after_commit_callbacks[1] ?? [];

        $this->reset_transaction_state();

        if ($result === false) {
            return $result;
        }

        $this->run_after_commit_callbacks($callbacks);

        return $result;
    }

    /**
     * Roll back to the given transaction level, one level by default.
     *
     * Level 0 sends ROLLBACK; a lower open level rolls back to its savepoint in
     * one statement. Callbacks registered above the target level are dropped.
     * A target that is negative or not below the current level does nothing.
     * A failed ROLLBACK TO SAVEPOINT does not throw, because rollback() runs in
     * catch blocks where an exception would hide the original error; instead the
     * outermost commit() refuses to report success.
     *
     * @param int|null $to_level The level to return to, or null for one level down.
     *
     * @return int|bool The wpdb result, or true when there was nothing to roll back to.
     *
     * @since 1.0.0
     */
    public function rollback($to_level = null)
    {
        if ($to_level === null) {
            if ($this->transactions === 0) {
                return $this->db->query('ROLLBACK');
            }

            $to_level = $this->transactions - 1;
        }

        $to_level = (int) $to_level;

        if ($to_level < 0 || $to_level >= $this->transactions) {
            return true;
        }

        if ($to_level === 0) {
            $result = $this->db->query('ROLLBACK');
            $this->reset_transaction_state();

            return $result;
        }

        $result = $this->run_savepoint_statement('ROLLBACK TO SAVEPOINT trans' . ($to_level + 1));

        if ($result === false) {
            $this->transaction_lost = true;
        }

        foreach (array_keys($this->after_commit_callbacks) as $level) {
            if ($level > $to_level) {
                unset($this->after_commit_callbacks[$level]);
            }
        }

        $this->transactions = $to_level;

        return $result;
    }

    /**
     * Run the callback inside a transaction and return its value.
     *
     * Any throwable from the callback rolls back the level it opened and is
     * rethrown. The commit sits outside that guard: a commit that throws has
     * already rolled back, and a second rollback would reach the caller's level.
     *
     * @param \Closure $callback Receives this connection.
     *
     * @return mixed The callback's return value.
     *
     * @throws \RuntimeException When the outermost COMMIT fails or a savepoint was lost.
     *
     * @since 3.5.0
     */
    public function transaction(Closure $callback)
    {
        $this->begin_transaction();

        try {
            $result = $callback($this);
        } catch (Throwable $exception) {
            $this->rollback();

            throw $exception;
        }

        $is_outermost = $this->transactions === 1;

        if ($this->commit() === false && $is_outermost) {
            throw new RuntimeException(
                sprintf('The database transaction could not be committed: %s', $this->db->last_error)
            );
        }

        return $result;
    }

    /**
     * Get the current transaction nesting level, 0 when none is open.
     *
     * @return int
     *
     * @since 3.5.0
     */
    public function transaction_level()
    {
        return $this->transactions;
    }

    /**
     * Run the callback once the outermost transaction commits, or now when none is open.
     *
     * A rollback of the level that registered it drops it. A callback that
     * throws is logged and does not stop the others, so commit() never reports
     * failure for data that is already saved.
     *
     * @param callable $callback The callback to run.
     *
     * @return void
     *
     * @since 3.5.0
     */
    public function after_commit(callable $callback)
    {
        if ($this->transactions === 0) {
            $this->run_after_commit_callbacks([$callback]);

            return;
        }

        $this->after_commit_callbacks[$this->transactions][] = $callback;
    }

    /**
     * Run the given after-commit callbacks, logging each failure.
     *
     * @param callable[] $callbacks The callbacks, in registration order.
     *
     * @return void
     *
     * @since 3.5.0
     */
    protected function run_after_commit_callbacks(array $callbacks)
    {
        foreach ($callbacks as $callback) {
            try {
                $callback();
            } catch (Throwable $exception) {
                try {
                    Log::error(sprintf('An after-commit callback failed: %s', $exception->getMessage()));
                } catch (Throwable $ignored) {
                    // A log that cannot be written must not undo a commit that succeeded.
                }
            }
        }
    }

    /**
     * Run a savepoint statement with wpdb's error output hidden.
     *
     * Failures here are expected after a deadlock or DDL, and WP_DEBUG_DISPLAY
     * would otherwise print HTML into a REST response.
     *
     * @param string $sql The savepoint statement.
     *
     * @return int|bool The wpdb result.
     *
     * @since 3.5.0
     */
    protected function run_savepoint_statement($sql)
    {
        $show_errors = $this->db->hide_errors();
        $result = $this->db->query($sql);
        $this->db->show_errors($show_errors);

        return $result;
    }

    /**
     * Forget the transaction level, the queued callbacks and the lost flag.
     *
     * @return void
     *
     * @since 3.5.0
     */
    protected function reset_transaction_state()
    {
        $this->transactions = 0;
        $this->after_commit_callbacks = [];
        $this->transaction_lost = false;
    }

    /**
     * Get a new query builder instance with the table name wrapped.
     *
     * @param string|Expression|Model $table The table name.
     * @param string|null $as The alias of the table.
     *
     * @return QueryBuilder
     *
     * @since 1.0.0
     */
    public function table($table, $as = null)
    {
        return $this->query()->from($table, $as);
    }

    /**
     * Insert a new record into the database
     *
     * @param string $query The SQL query to execute.
     * @param array $bindings The bindings for the query.
     *
     * @return bool True if the insert was successful, false otherwise.
     *
     * @since 1.0.0
     */
    public function insert($query, $bindings = [])
    {
        return $this->statement($query, $bindings);
    }

    /**
     * Update the database
     *
     * @param string $query The SQL query to execute.
     * @param array $bindings The bindings for the query.
     *
     * @return int The number of rows updated.
     *
     * @since 1.0.0
     */
    public function update($query, $bindings = [])
    {
        return $this->affecting_statement($query, $bindings);
    }

    /**
     * Delete a record from the database
     *
     * @param string $query The SQL query to execute.
     * @param array $bindings The bindings for the query.
     *
     * @return int The number of rows deleted.
     *
     * @since 1.0.0
     */
    public function delete($query, $bindings = [])
    {
        return $this->affecting_statement($query, $bindings);
    }

    /**
     * Execute a statement and return the results
     *
     * @param string $query The SQL query to execute.
     * @param array $bindings The bindings for the query.
     *
     * @return bool True if the statement was successful, false otherwise.
     *
     * @since 1.0.0
     */
    protected function statement($query, $bindings = [])
    {
        return $this->run($query, $bindings, function ($query, $bindings) {
            $sql = $this->prepare_query($query, $bindings);

            return (bool) $this->db->query($sql);
        });
    }

    /**
     * Execute a statement and return the number of affected rows
     *
     * @param string $query The SQL query to execute.
     * @param array $bindings The bindings for the query.
     *
     * @return int The number of affected rows.
     *
     * @since 1.0.0
     */
    public function affecting_statement($query, $bindings = [])
    {
        return $this->run($query, $bindings, function ($query, $bindings) {
            $sql = $this->prepare_query($query, $bindings);

            $result = $this->db->query($sql);

            if ($result !== false) {
                return $this->db->rows_affected;
            }

            return 0;
        });
    }

    /**
     * Execute a raw SQL query and return the results.
     *
     * @param string $query The SQL query to execute.
     * @param array $bindings The bindings for the query.
     *
     * @return array The results of the query.
     *
     * @since 1.0.0
     */
    public function select($query, $bindings = [])
    {
        return $this->run($query, $bindings, function ($query, $bindings) {
            $sql = $this->prepare_query($query, $bindings);

            return $this->db->get_results($sql, ARRAY_A);
        });
    }

    /**
     * Run a query and return the results.
     * This is for handling the mysql errors properly
     *
     * @param string $query The SQL query to execute.
     * @param array $bindings The bindings for the query.
     * @param Closure $callback The callback function to execute.
     *
     * @return mixed The results of the query.
     *
     * @since 1.0.0
     */
    protected function run($query, $bindings, Closure $callback)
    {
        $start = microtime(true);

        try {
            $result = $this->run_query_callback($query, $bindings, $callback);
        } catch (QueryException $error) {
            throw $error;
        }

        $this->log_query($query, $bindings, $this->get_elapsed_time($start));

        return $result;
    }

    /**
     * Run a query callback and handle the mysql errors properly
     *
     * @param string $query The SQL query to execute.
     * @param array $bindings The bindings for the query.
     * @param Closure $callback The callback function to execute.
     *
     * @return mixed The results of the query.
     *
     * @throws Exception
     * @throws UniqueConstraintViolationException
     * @throws QueryException
     *
     * @since 1.0.0
     */
    protected function run_query_callback($query, array $bindings, Closure $callback)
    {
        try {
            $result = $callback($query, $bindings);

            throw_if(!empty($this->db->last_error), $this->db->last_error ?? '');

            throw_if($this->db->rows_affected < 0, sprintf(
                'Query failed: %s',
                $query
            ), Exception::class, 500);

            return $result;
        } catch (Exception $error) {
            throw_if(
                $this->is_unique_constraint_error($error),
                $query,
                UniqueConstraintViolationException::class,
                $this->prepare_bindings($bindings),
                $error
            );

            throw_anyway(
                $query,
                QueryException::class,
                $this->prepare_bindings($bindings),
                $error
            );
        }
    }

    /**
     * Log a query error
     *
     * @param mixed $query The query builder instance.
     * @param mixed $bindings The bindings.
     * @param float $time The time the query took.
     *
     * @return void
     *
     * @since 1.0.0
     */
    protected function log_query($query, $bindings, $time = 0.0)
    {
        $this->total_query_duration += $time;

        $query = $this->prepare_query($query, $bindings);

        if ($this->is_logging_queries) {
            $this->query_log[] = compact('query', 'bindings', 'time');
        }
    }

    /**
     * Get the elapsed time
     *
     * @param float $start The start time.
     *
     * @return float The elapsed time.
     *
     * @since 1.0.0
     */
    protected function get_elapsed_time($start)
    {
        return round((microtime(true) - $start) * 1000, 2);
    }

    /**
     * Check if the exception is a unique constraint error
     *
     * @param Exception $exception The exception to check.
     *
     * @return bool True if the exception is a unique constraint error, false otherwise.
     *
     * @since 1.0.0
     */
    protected function is_unique_constraint_error(Exception $exception)
    {
        return boolval(preg_match('#Integrity constraint violation: 1062#i', $exception->getMessage()));
    }

    /**
     * Prepare the bindings for the query
     *
     * @param array $bindings The bindings for the query.
     *
     * @return array The prepared bindings.
     *
     * @since 1.0.0
     */
    public function prepare_bindings(array $bindings)
    {
        $compiler = $this->get_query_compiler();

        $bindings = $this->clean_null_bindings($bindings);

        foreach ($bindings as $key => $value) {
            if ($value instanceof DateTimeInterface) {
                $bindings[$key] = $value->format($compiler->get_date_format());
            } elseif (is_bool($value)) {
                $bindings[$key] = (int) $value;
            }
        }

        return $bindings;
    }

    /**
     * Prepare the query for execution
     *
     * @param string $query The query to prepare.
     * @param array $bindings The bindings for the query.
     *
     * @return string The prepared query.
     *
     * @since 1.0.0
     */
    protected function prepare_query(string $query, array $bindings = [])
    {
        $bindings = $this->prepare_bindings($bindings);

        if (empty($bindings)) {
            return $query;
        }

        return $this->db->prepare($query, $bindings);
    }

    /**
     * Clean the null bindings from the query
     * This is for preventing the query from failing when a null value is passed
     *
     * @param array $bindings The bindings for the query.
     *
     * @return array The cleaned bindings.
     *
     * @since 1.0.0
     */
    protected function clean_null_bindings(array $bindings)
    {
        return collection($bindings)->filter(function ($value) {
            return $value !== null;
        })->all();
    }

    /**
     * Get a new query builder instance.
     *
     * @return \Framework\Database\Query\QueryBuilder
     *
     * @since 1.0.0
     */
    public function query()
    {
        return new QueryBuilder(
            $this,
            $this->get_query_compiler(),
            null
        );
    }

    /**
     * Get a new query compiler instance.
     *
     * @return QueryCompiler
     *
     * @since 1.0.0
     */
    public function get_query_compiler()
    {
        return new QueryCompiler($this);
    }

    /**
     * Get a new schema compiler instance.
     *
     * @return SchemaCompiler
     *
     * @since 1.0.0
     */
    public function get_schema_compiler()
    {
        return new SchemaCompiler($this);
    }

    /**
     * Check if the value is an expression
     *
     * @param mixed $value The value to check
     *
     * @return bool True if the value is an expression, false otherwise
     *
     * @since 1.0.0
     */
    public function is_expression($value)
    {
        return $value instanceof Expression;
    }

    /**
     * Get the table prefix
     *
     * @return string The table prefix
     *
     * @since 1.0.0
     */
    public function get_table_prefix()
    {
        return $this->db->prefix;
    }

    /**
     * Quote a string value.
     *
     * @param string $value The value to quote.
     *
     * @return string The quoted value.
     *
     * @since 1.0.0
     */
    public function quote_string($value)
    {
        if (is_array($value)) {
            return implode(', ', array_map([$this, 'quote_string'], $value));
        }

        return sprintf("'%s'", esc_sql($value));
    }

    /**
     * Escape a value.
     *
     * @param mixed $value The value to escape.
     *
     * @return string The escaped value.
     *
     * @throws \RuntimeException
     *
     * @since 1.0.0
     */
    public function escape($value)
    {
        if ($value === null) {
            return 'null';
        } elseif (is_int($value) || is_float($value)) {
            return (string) $value;
        } elseif (is_bool($value)) {
            return $this->escape_bool($value);
        } elseif (is_array($value)) {
            throw_anyway('Database connection does not support escaping arrays.', RuntimeException::class);
        } else {
            throw_if(
                str_contains($value, "\00"),
                'Strings with null bytes cannot be escaped.',
                RuntimeException::class
            );

            throw_if(
                preg_match('//u', $value) === false,
                'Strings with invalid UTF-8 byte sequences cannot be escaped.',
                RuntimeException::class
            );

            return sprintf("'%s'", esc_sql($value));
        }
    }

    /**
     * Get a placeholder for a value.
     *
     * @param mixed $value The value to get a placeholder for.
     *
     * @return string The placeholder.
     *
     * @since 1.0.0
     */
    public function placeholder($value)
    {
        if (is_int($value)) {
            return '%d';
        }

        if (is_float($value)) {
            return '%f';
        }

        if (is_null($value)) {
            return 'null';
        }

        return '%s';
    }

    /**
     * Escape a boolean value.
     *
     * @param bool $value The value to escape.
     *
     * @return string The escaped value.
     *
     * @since 1.0.0
     */
    protected function escape_bool($value)
    {
        return $value ? '1' : '0';
    }

    /**
     * Get the value of an expression
     *
     * @param mixed $expression The expression to get the value of
     *
     * @return mixed The value of the expression
     *
     * @since 1.0.0
     */
    public function get_value($expression)
    {
        if ($this->is_expression($expression)) {
            return $this->get_value($expression->get_value());
        }

        return $expression;
    }

    /**
     * Create a new Expression instance
     *
     * @param string|int|float $value The value to wrap in the expression
     *
     * @return Expression
     *
     * @since 1.0.0
     */
    public function raw($value)
    {
        return new Expression($value);
    }

    /**
     * Enable query log.
     *
     * @return void
     *
     * @since 1.0.0
     */
    public function enable_query_log()
    {
        $this->is_logging_queries = true;
    }

    /**
     * Disable query log.
     *
     * @return void
     *
     * @since 1.0.0
     */
    public function disable_query_log()
    {
        $this->is_logging_queries = false;
    }

    /**
     * Flush query log.
     *
     * @return void
     *
     * @since 1.0.0
     */
    public function flush_query_log()
    {
        $this->query_log = [];
    }

    /**
     * Get the query log.
     *
     * @return mixed
     *
     * @since 1.0.0
     */
    public function get_query_log()
    {
        return $this->query_log;
    }
}
