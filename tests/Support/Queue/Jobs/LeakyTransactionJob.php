<?php

namespace Framework\Tests\Support\Queue\Jobs;

use Error;
use Framework\Contracts\ShouldQueue;
use Framework\Queue\Concerns\Queueable;
use Framework\Supports\Facades\DB;
use Throwable;

class LeakyTransactionJob implements ShouldQueue
{
    use Queueable;

    public function handle()
    {
        DB::begin_transaction();

        throw new Error('fatal inside a transaction');
    }

    public function failed(Throwable $exception)
    {
        Journal::write('level_when_failed', DB::transaction_level());
    }
}
