<?php

namespace Modules\Auth\Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Modules\Auth\Services\TwoFactorService;
use Modules\RBAC\Database\Seeders\RBACSeeder;
use Tests\TestCase;

/**
 * P4.6 — two-factor step-up on money actions.
 *
 * Enrolment is two-step (stage a secret, then prove an authenticator has it), and
 * the money routes are behind a curated `twofactor` gate: an enrolled account must
 * answer a challenge before a payout, refund, settlement or COD remittance is
 * accepted. Accounts that never enrolled are untouched.
 */
class TwoFactorStepUpTest extends TestCase
{
    use RefreshDatabase;

    private const MONEY_ROUTE = '/api/v1/admin/finance/settlements/generate';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RBACSeeder::class);
    }

    private function admin(): User
    {
        $user = User::create([
            'name'     => 'Admin ' . uniqid(),
            'email'    => 'admin-' . uniqid() . '@example.com',
            'phone'    => '+88017' . mt_rand(10000000, 99999999),
            'password' => Hash::make('password'),
            'status'   => 'active',
        ]);
        $user->assignRole('super-admin');

        return $user->fresh();
    }

    private function code(User $user): string
    {
        return app(TwoFactorService::class)->code($user->fresh()->two_factor_secret);
    }

    private function enable(User $user): void
    {
        $this->actingAs($user, 'sanctum')->postJson('/api/v1/auth/2fa/enrol')->assertOk();
        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/auth/2fa/confirm', ['code' => $this->code($user)])
            ->assertOk();
    }

    public function test_enrolment_stages_a_secret_and_keeps_two_factor_off_until_confirmed(): void
    {
        $user = $this->admin();

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/auth/2fa/status')
            ->assertOk()
            ->assertJsonPath('data.enabled', false)
            ->assertJsonPath('data.pending', false);

        $response = $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/auth/2fa/enrol')
            ->assertOk()
            ->assertJsonPath('data.otpauth_uri', fn ($uri) => str_starts_with($uri, 'otpauth://totp/'));

        $secret = $response->json('data.secret');
        $codes = $response->json('data.recovery_codes');

        $this->assertNotEmpty($secret);
        $this->assertCount(8, $codes, 'eight single-use recovery codes');

        // Staged, not armed: a half-finished enrolment must not lock the account.
        $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/auth/2fa/status')
            ->assertJsonPath('data.enabled', false)
            ->assertJsonPath('data.pending', true);

        $this->assertNull($user->fresh()->two_factor_confirmed_at);

        // The secret and the recovery codes never ride along on the user payload.
        $me = $this->actingAs($user, 'sanctum')->getJson('/api/v1/auth/me')->assertOk()->json('data');
        $this->assertArrayNotHasKey('two_factor_secret', $me);
        $this->assertArrayNotHasKey('two_factor_recovery_codes', $me);
    }

    public function test_a_confirmed_code_turns_two_factor_on_and_a_wrong_code_does_not(): void
    {
        $user = $this->admin();
        $this->actingAs($user, 'sanctum')->postJson('/api/v1/auth/2fa/enrol')->assertOk();

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/auth/2fa/confirm', ['code' => '000000'])
            ->assertStatus(422);

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/auth/2fa/status')
            ->assertJsonPath('data.enabled', false);

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/auth/2fa/confirm', ['code' => $this->code($user)])
            ->assertOk()
            ->assertJsonPath('data.enabled', true);

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/auth/2fa/status')
            ->assertJsonPath('data.enabled', true);

        $this->assertNotNull($user->fresh()->two_factor_confirmed_at);
    }

    public function test_a_money_action_asks_for_a_challenge_when_two_factor_is_on(): void
    {
        $user = $this->admin();

        // No enrolment: the curated gate stays out of the way.
        $this->actingAs($user, 'sanctum')
            ->postJson(self::MONEY_ROUTE)
            ->assertStatus(422);

        $this->enable($user);

        $this->actingAs($user, 'sanctum')
            ->postJson(self::MONEY_ROUTE)
            ->assertStatus(423)
            ->assertJsonPath('code', 'two_factor_required');
    }

    public function test_the_challenge_lets_the_money_action_through(): void
    {
        $user = $this->admin();
        $this->enable($user);

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/auth/2fa/challenge', ['code' => $this->code($user)])
            ->assertOk()
            ->assertJsonStructure(['data' => ['verified_until']]);

        // Past the gate now: the request reaches the controller's own validation.
        $this->actingAs($user, 'sanctum')
            ->postJson(self::MONEY_ROUTE)
            ->assertStatus(422);
    }

    public function test_a_wrong_code_is_refused_and_the_action_stays_locked(): void
    {
        $user = $this->admin();
        $this->enable($user);

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/auth/2fa/challenge', ['code' => '123456'])
            ->assertStatus(422);

        $this->actingAs($user, 'sanctum')
            ->postJson(self::MONEY_ROUTE)
            ->assertStatus(423);

        // A wrong inline code is no better than a wrong challenge.
        $this->actingAs($user, 'sanctum')
            ->withHeader('X-2FA-Code', '123456')
            ->postJson(self::MONEY_ROUTE)
            ->assertStatus(423);
    }

    public function test_a_code_sent_inline_satisfies_the_gate_and_a_recovery_code_works_once(): void
    {
        $user = $this->admin();
        $response = $this->actingAs($user, 'sanctum')->postJson('/api/v1/auth/2fa/enrol')->assertOk();
        $recovery = $response->json('data.recovery_codes.0');

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/auth/2fa/confirm', ['code' => $this->code($user)])
            ->assertOk();

        // Inline TOTP clears the gate for that request.
        $this->actingAs($user, 'sanctum')
            ->withHeader('X-2FA-Code', $this->code($user))
            ->postJson(self::MONEY_ROUTE)
            ->assertStatus(422);

        // Log the window out again so the recovery code has to stand on its own.
        $user->forceFill(['two_factor_verified_at' => null])->save();

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/auth/2fa/challenge', ['code' => $recovery])
            ->assertOk();

        $user->forceFill(['two_factor_verified_at' => null])->save();

        // Recovery codes are single use.
        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/auth/2fa/challenge', ['code' => $recovery])
            ->assertStatus(422);
    }

    public function test_repeated_wrong_codes_are_throttled(): void
    {
        $user = $this->admin();
        $this->enable($user);

        $statuses = [];
        for ($i = 0; $i < 8; $i++) {
            $statuses[] = $this->actingAs($user, 'sanctum')
                ->postJson('/api/v1/auth/2fa/challenge', ['code' => '000000'])
                ->status();
        }

        $this->assertContains(429, $statuses, 'a run of wrong codes is rate limited');
        $this->assertSame(429, end($statuses));

        // While the limiter is tripped even the right code is refused, and the
        // money action stays locked.
        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/auth/2fa/challenge', ['code' => $this->code($user)])
            ->assertStatus(429);

        $this->actingAs($user, 'sanctum')
            ->postJson(self::MONEY_ROUTE)
            ->assertStatus(423);
    }

    public function test_the_step_up_gate_covers_the_curated_money_routes_only(): void
    {
        $protected = [
            'api/v1/admin/finance/commissions/{commission}/approve',
            'api/v1/admin/finance/payouts/{payout}/approve',
            'api/v1/admin/finance/payouts/{payout}/reject',
            'api/v1/admin/finance/payouts/{payout}/complete',
            'api/v1/admin/finance/settlements/generate',
            'api/v1/admin/finance/settlements/{settlement}/finalize',
            'api/v1/admin/finance/cod-collections/{codCollection}/remit',
            'api/v1/admin/finance/cod-collections/{codCollection}/settle',
            'api/v1/admin/finance/reconciliation-mismatches/{mismatch}/resolve',
            'api/v1/admin/payments/{payment}/refund',
            'api/v1/vendor/finance/payouts',
        ];

        $routes = collect(Route::getRoutes());
        $find = fn (string $uri, string $method) => $routes->first(
            fn ($route) => $route->uri() === $uri && in_array($method, $route->methods(), true)
        );

        foreach ($protected as $uri) {
            $route = $find($uri, 'POST');
            $this->assertNotNull($route, "{$uri} still exists");
            $this->assertContains(
                'twofactor',
                $route->gatherMiddleware(),
                "{$uri} moves money and must carry the step-up gate",
            );
        }

        // Reads are not stepped up: the queue has to stay viewable without a code.
        foreach (['api/v1/admin/finance/commissions', 'api/v1/admin/finance/payouts', 'api/v1/admin/finance/cod-collections'] as $uri) {
            $route = $find($uri, 'GET');
            $this->assertNotNull($route, "{$uri} still exists");
            $this->assertNotContains('twofactor', $route->gatherMiddleware(), "{$uri} is a read");
        }
    }
}
