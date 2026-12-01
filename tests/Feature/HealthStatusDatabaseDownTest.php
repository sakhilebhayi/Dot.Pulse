<?php

namespace Tests\Feature;

use App\Support\OpsHeartbeat;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** EA-6 O-05: /health/status with the database down says "degraded" and leaks nothing (no RefreshDatabase on purpose). */
class HealthStatusDatabaseDownTest extends TestCase
{
    public function test_status_hides_a_database_failure(): void
    {
        OpsHeartbeat::beatScheduler();
        OpsHeartbeat::beatQueue();
        config([
            'app.debug' => false,
            'database.default' => 'unreachable',
            'database.connections.unreachable' => ['driver' => 'sqlite', 'database' => '/nonexistent-folder/health.sqlite', 'prefix' => ''],
        ]);
        DB::purge('unreachable');

        $response = $this->getJson('/health/status');

        $response->assertStatus(503)->assertJson(['status' => 'degraded', 'failed_jobs' => null, 'checks' => ['failed_jobs' => 'unknown']]);
        $this->assertStringNotContainsString('nonexistent-folder', $response->getContent());
    }
}
