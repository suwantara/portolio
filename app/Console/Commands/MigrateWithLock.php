<?php

namespace App\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

#[Signature('app:migrate-locked')]
#[Description('Run database migrations while holding a cross-replica PostgreSQL advisory lock')]
class MigrateWithLock extends Command
{
    private const LOCK_KEY = 831627487392615041;

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $connection = DB::connection();

        if ($connection->getDriverName() !== 'pgsql') {
            return $this->call('migrate', ['--force' => true]);
        }

        $connection->statement('SELECT pg_advisory_lock('.self::LOCK_KEY.')');

        try {
            return $this->call('migrate', ['--force' => true]);
        } finally {
            $connection->statement('SELECT pg_advisory_unlock('.self::LOCK_KEY.')');
        }
    }
}
