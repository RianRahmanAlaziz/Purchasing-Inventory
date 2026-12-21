<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Contracts\Foundation\MaintenanceMode;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

final class SystemMaintenanceResponseTest extends TestCase
{
    public function test_health_and_login_expose_the_same_downtime_signal(): void
    {
        $mode = $this->createStub(MaintenanceMode::class);
        $mode->method('active')->willReturn(true);
        $mode->method('data')->willReturn(['status' => 503, 'retry' => 90]);
        $this->app->instance(MaintenanceMode::class, $mode);

        foreach ([$this->getJson('/api/v1/health'), $this->postJson('/api/v1/auth/login')] as $response) {
            $response->assertStatus(503)
                ->assertHeader('Retry-After', '90')
                ->assertJsonPath('code', 'SYSTEM_MAINTENANCE');
        }
    }

    public function test_other_service_failures_do_not_signal_downtime(): void
    {
        Route::get('/api/test-unavailable', static fn () => abort(503));
        $this->getJson('/api/test-unavailable')->assertStatus(503)->assertJsonMissingPath('code');
        $this->getJson('/api/v1/health')->assertOk()->assertJsonPath('data.status', 'ok');
    }
}
