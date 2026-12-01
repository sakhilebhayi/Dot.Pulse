<?php

namespace Tests\Feature\Lines;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * EA-4 O-04 and P-04: the SQLite connection is tuned for concurrent writers, the tuning is a no-op for PostgreSQL,
 * and the unread-notifications index exists.
 */
class SqliteConcurrencyTest extends TestCase
{
    public function test_the_sqlite_connection_waits_for_the_lock_and_takes_it_up_front(): void
    {
        $sqlite = config('database.connections.sqlite');

        $this->assertSame(5000, $sqlite['busy_timeout']);
        $this->assertSame('wal', $sqlite['journal_mode']);
        $this->assertSame('normal', $sqlite['synchronous']);
        $this->assertSame('IMMEDIATE', $sqlite['transaction_mode']);

        foreach (['busy_timeout', 'journal_mode', 'synchronous', 'transaction_mode'] as $key) {
            $this->assertArrayNotHasKey($key, config('database.connections.pgsql'), "{$key} is SQLite only");
        }
    }

    public function test_the_unread_notifications_index_exists(): void
    {
        $this->artisan('migrate')->run();

        $this->assertTrue(Schema::hasIndex('notifications', 'notifications_notifiable_read_at_index'));
        $this->assertTrue(Schema::hasIndex('notifications', ['notifiable_type', 'notifiable_id', 'read_at']));
    }

    /**
     * Parallel PHP processes against a file database: no lost write, no "database is locked". Opt in, because it
     * starts processes: PULSE_CONCURRENCY_TEST=1 (or run tests/Concurrency/sqlite_concurrency.php directly).
     */
    public function test_parallel_writers_lose_nothing(): void
    {
        if (! getenv('PULSE_CONCURRENCY_TEST')) {
            $this->markTestSkipped('Starts processes. Run with PULSE_CONCURRENCY_TEST=1, or php tests/Concurrency/sqlite_concurrency.php');
        }

        DB::disconnect();
        $process = new Process([PHP_BINARY, base_path('tests/Concurrency/sqlite_concurrency.php'), '--workers=8', '--ops=30'], base_path(), [
            'DB_BUSY_TIMEOUT' => false, 'DB_JOURNAL_MODE' => false, 'DB_SYNCHRONOUS' => false, 'DB_TRANSACTION_MODE' => false,
        ]);
        $process->setTimeout(300)->run();

        $this->assertSame(0, $process->getExitCode(), $process->getOutput().$process->getErrorOutput());
        $this->assertStringContainsString('lost=0 errors=0 locked=0', $process->getOutput());
    }
}
