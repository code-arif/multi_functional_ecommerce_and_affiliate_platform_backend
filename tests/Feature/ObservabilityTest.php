<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Services\HealthService;
use Tests\TestCase;

/**
 * P7 — observability baseline: a correlation id on every request, plus
 * liveness/readiness probes that actually touch their dependencies.
 */
class ObservabilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_response_carries_a_request_id(): void
    {
        $response = $this->getJson('/api/v1/health');

        $response->assertHeader('X-Request-Id');
        $this->assertNotEmpty($response->headers->get('X-Request-Id'));
    }

    public function test_a_well_formed_caller_request_id_is_preserved(): void
    {
        $this->getJson('/api/v1/health', ['X-Request-Id' => 'gateway-abc-123456'])
            ->assertHeader('X-Request-Id', 'gateway-abc-123456');
    }

    public function test_a_malformed_request_id_is_replaced_instead_of_logged(): void
    {
        $response = $this->getJson('/api/v1/health', ['X-Request-Id' => "bad id\nwith injection"]);

        $this->assertNotSame("bad id\nwith injection", $response->headers->get('X-Request-Id'));
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{26}$/', $response->headers->get('X-Request-Id'));
    }

    public function test_liveness_answers_without_touching_a_dependency(): void
    {
        $this->getJson('/api/v1/health')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.status', 'ok');
    }

    public function test_readiness_reports_every_dependency_it_checked(): void
    {
        $response = $this->getJson('/api/v1/health/ready')
            ->assertOk()
            ->assertJsonPath('success', true);

        foreach (['database', 'cache', 'queue', 'storage', 'search'] as $dependency) {
            $response->assertJsonPath("data.checks.{$dependency}.ok", true);
        }
    }

    public function test_readiness_returns_503_and_names_the_failing_dependency(): void
    {
        $this->app->instance(HealthService::class, new class extends HealthService
        {
            public function checks(): array
            {
                return [
                    'database' => ['ok' => false, 'message' => 'SQLSTATE connection refused', 'ms' => 1.2],
                    'cache' => ['ok' => true, 'message' => 'ok', 'ms' => 0.1],
                ];
            }
        });

        $this->getJson('/api/v1/health/ready')
            ->assertStatus(503)
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'degraded')
            ->assertJsonPath('data.ok', false)
            ->assertJsonPath('data.checks.database.message', 'SQLSTATE connection refused');
    }
}
