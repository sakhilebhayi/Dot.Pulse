<?php

/**
 * Concurrency proof for the SQLite connection settings in config/database.php (EA-4, O-04).
 *
 * Starts N PHP processes at the same instant against one FILE SQLite database. Each sends messages on one shared
 * line (a transaction that writes, plus a notification insert), moves its read mark (a read, then an update and an
 * upsert), and runs a transaction that reads before it writes (the shape of a knock, a quote or a review: SQLite must
 * upgrade a read lock to a write lock, which DEFERRED cannot do while another writer waits). It then counts what
 * reached the database. A run passes when no write is lost and no process
 * saw "database is locked".
 *
 *   php tests/Concurrency/sqlite_concurrency.php                      # the settings in config/database.php
 *   php tests/Concurrency/sqlite_concurrency.php --workers=12 --ops=60
 *   DB_TRANSACTION_MODE=DEFERRED DB_BUSY_TIMEOUT=0 DB_JOURNAL_MODE=delete DB_SYNCHRONOUS=full \
 *       php tests/Concurrency/sqlite_concurrency.php                  # the old defaults, for comparison
 *
 * Exit code 0 when nothing was lost, 1 otherwise. It uses a throwaway database in the system temp directory and never
 * touches .env's database. tests/Feature/Lines/SqliteConcurrencyTest.php runs it when PULSE_CONCURRENCY_TEST=1.
 */

use App\Models\PulseConversation;
use App\Models\User;
use App\Services\Pulse\Lines\LineService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\LinesFixtures;

$root = dirname(__DIR__, 2);
$opts = getopt('', ['workers::', 'ops::', 'worker::', 'db::', 'line::', 'start::']);

$boot = function (string $db) use ($root) {
    foreach ([
        'APP_ENV' => 'testing', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $db, 'CACHE_STORE' => 'array', 'QUEUE_CONNECTION' => 'sync',
        'SESSION_DRIVER' => 'array', 'MAIL_MAILER' => 'array', 'BROADCAST_CONNECTION' => 'log', 'PULSE_LIMIT_MESSAGE' => '0',
    ] as $k => $v) {
        putenv("$k=$v");
        $_ENV[$k] = $_SERVER[$k] = $v;
    }

    require_once $root.'/vendor/autoload.php';
    $app = require $root.'/bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();

    return $app;
};

// ------------------------------------------------------------------------------------------------ worker
if (isset($opts['worker'])) {
    $boot($opts['db']);
    $c = PulseConversation::query()->findOrFail((int) $opts['line']);
    $people = [User::query()->findOrFail($c->initiator_id), User::query()->findOrFail($c->recipient_id)];
    $lines = app(LineService::class);
    $ops = (int) $opts['ops'];
    $result = ['sent' => 0, 'reads' => 0, 'bumps' => 0, 'errors' => 0, 'locked' => 0, 'first_error' => null];

    while (microtime(true) < (float) $opts['start']) {
        usleep(500);
    }

    for ($i = 0; $i < $ops; $i++) {
        $who = $people[$i % 2];
        try {
            $lines->send($who, $c, 'w'.$opts['worker'].'-'.$i);
            $result['sent']++;
            $lines->markRead($people[($i + 1) % 2], $c);
            $result['reads']++;
            DB::transaction(function () {
                $n = (int) DB::table('pulse_concurrency_counter')->where('id', 1)->value('n');
                usleep(200);
                DB::table('pulse_concurrency_counter')->where('id', 1)->update(['n' => $n + 1]);
            });
            $result['bumps']++;
        } catch (Throwable $e) {
            $result['errors']++;
            $result['locked'] += str_contains($e->getMessage(), 'locked') || str_contains($e->getMessage(), 'busy') ? 1 : 0;
            $result['first_error'] ??= substr($e->getMessage(), 0, 160);
        }
    }

    echo json_encode($result), "\n";
    exit(0);
}

// ------------------------------------------------------------------------------------------------ parent
$workers = (int) ($opts['workers'] ?? 8);
$ops = (int) ($opts['ops'] ?? 40);
$db = sys_get_temp_dir().'/pulse_concurrency_'.getmypid().'.sqlite';
@unlink($db);
touch($db);

$boot($db);
Artisan::call('migrate', ['--force' => true]);

$seed = new class
{
    use LinesFixtures {
        person as public;
        page as public;
        openLine as public;
    }
};
$line = $seed->openLine($seed->person(), $seed->person(['contact_policy' => 'anyone']), 'enquiry');
DB::statement('CREATE TABLE pulse_concurrency_counter (id INTEGER PRIMARY KEY, n INTEGER NOT NULL)');
DB::table('pulse_concurrency_counter')->insert(['id' => 1, 'n' => 0]);
$before = DB::table('pulse_messages')->where('pulse_conversation_id', $line->id)->count();
$config = DB::connection()->getConfig();
DB::disconnect();

$start = microtime(true) + 1.5;
$procs = [];
$t0 = microtime(true);
for ($w = 0; $w < $workers; $w++) {
    $cmd = [PHP_BINARY, '-d', 'memory_limit=512M', __FILE__, "--worker=$w", "--db=$db", "--line={$line->id}", "--ops=$ops", "--start=$start"];
    $procs[] = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $out[$w] = $pipes;
}

$sum = ['sent' => 0, 'reads' => 0, 'bumps' => 0, 'errors' => 0, 'locked' => 0];
$firstError = null;
foreach ($procs as $w => $p) {
    $stdout = stream_get_contents($out[$w][1]);
    $stderr = stream_get_contents($out[$w][2]);
    proc_close($p);
    $r = json_decode(trim((string) strrchr("\n".trim($stdout), "\n")), true);
    if (! is_array($r)) {
        $sum['errors'] += $ops;
        $firstError ??= 'worker '.$w.' crashed: '.substr($stderr.$stdout, 0, 300);

        continue;
    }
    foreach ($sum as $k => $_) {
        $sum[$k] += $r[$k];
    }
    $firstError ??= $r['first_error'];
}
$elapsed = microtime(true) - $start;

$stored = DB::table('pulse_messages')->where('pulse_conversation_id', $line->id)->count() - $before;
$attempted = $workers * $ops;
$counter = (int) DB::table('pulse_concurrency_counter')->where('id', 1)->value('n');
// Every send and every read-then-write must land: a counter below the attempts is a lost update, not just an error.
$lost = ($attempted - $stored) + ($attempted - $counter);

printf("settings: transaction_mode=%s busy_timeout=%s journal_mode=%s synchronous=%s\n",
    $config['transaction_mode'] ?? 'DEFERRED', var_export($config['busy_timeout'] ?? null, true), var_export($config['journal_mode'] ?? null, true), var_export($config['synchronous'] ?? null, true));
printf("workers=%d ops/worker=%d attempted=%d sends stored=%d read-then-write counter=%d lost=%d errors=%d locked=%d time=%.2fs\n",
    $workers, $ops, $attempted, $stored, $counter, $lost, $sum['errors'], $sum['locked'], $elapsed);
if ($firstError) {
    echo 'first error: ', $firstError, "\n";
}

DB::disconnect();
foreach (['', '-wal', '-shm', '-journal'] as $suffix) {
    @unlink($db.$suffix);
}

exit($lost === 0 && $sum['errors'] === 0 ? 0 : 1);
