<?php

namespace Framework\Tests\Support\Queue\Jobs;

use Framework\Contracts\ShouldQueue;
use Framework\Queue\Concerns\Queueable;
use Framework\Supports\Facades\DB;

class TransactionalJob implements ShouldQueue
{
    use Queueable;

    public function handle()
    {
        DB::transaction(function () {
            Journal::write('saved', DB::transaction_level());
        });
    }
}
