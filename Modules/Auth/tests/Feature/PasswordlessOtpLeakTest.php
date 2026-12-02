<?php

namespace Modules\Auth\Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Modules\Auth\Models\OtpCode;
use Modules\Vendor\Models\Vendor;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PasswordlessOtpLeakTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_otp_send_never_returns_the_code(): void
    {
        Mail::fake();
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);

        $admin = User::factory()->create(['status' => 'active']);
        $admin->assignRole('admin');

        $response = $this->postJson('/api/v1/auth/admin/otp/send', ['email' => $admin->email]);

        $response->assertOk();

        $otp = OtpCode::where('user_id', $admin->id)->latest('id')->first();
        $this->assertNotNull($otp, 'An OTP should still be generated and emailed.');
        $this->assertArrayNotHasKey('code', $response->json('data') ?? []);
        $this->assertStringNotContainsString($otp->code, $response->getContent());
    }

    public function test_vendor_otp_send_never_returns_the_code(): void
    {
        Mail::fake();
        Role::firstOrCreate(['name' => 'vendor', 'guard_name' => 'web']);

        $vendorUser = User::factory()->create(['status' => 'active']);
        $vendorUser->assignRole('vendor');

        Vendor::factory()->create([
            'user_id' => $vendorUser->id,
            'status' => 'active',
        ]);

        $response = $this->postJson('/api/v1/auth/vendor/otp/send', ['email' => $vendorUser->email]);

        $response->assertOk();

        $otp = OtpCode::where('user_id', $vendorUser->id)->latest('id')->first();
        $this->assertNotNull($otp, 'An OTP should still be generated and emailed.');
        $this->assertArrayNotHasKey('code', $response->json('data') ?? []);
        $this->assertStringNotContainsString($otp->code, $response->getContent());
    }
}
