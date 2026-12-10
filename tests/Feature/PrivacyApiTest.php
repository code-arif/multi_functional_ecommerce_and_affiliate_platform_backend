<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\PersonalAccessToken;
use Modules\Orders\Models\Order;
use Modules\RBAC\Database\Seeders\RBACSeeder;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(RBACSeeder::class);
    $this->user = makeCustomerUser();
});

it('exports the signed-in account without secrets', function () {
    Order::factory()->create(['user_id' => $this->user->id, 'status' => 'delivered']);

    $response = $this->actingAs($this->user, 'sanctum')
        ->getJson('/api/v1/auth/data-export')
        ->assertOk()
        ->assertJsonPath('data.profile.email', $this->user->email);

    expect($response->json('data'))->toHaveKeys(['profile', 'addresses', 'orders', 'reviews', 'wishlist']);
    expect($response->json('data.profile'))->not->toHaveKey('password');
    expect($response->json('data.orders'))->toHaveCount(1);
});

it('exports only the signed-in account data', function () {
    $other = makeCustomerUser();

    Order::factory()->create(['user_id' => $this->user->id, 'order_number' => 'MINE-1', 'status' => 'delivered']);
    Order::factory()->create(['user_id' => $other->id, 'order_number' => 'THEIRS-1', 'status' => 'delivered']);

    $orders = $this->actingAs($this->user, 'sanctum')
        ->getJson('/api/v1/auth/data-export')
        ->assertOk()
        ->json('data.orders');

    expect(collect($orders)->pluck('order_number')->all())->toBe(['MINE-1']);
});

it('refuses to erase the account without the correct password', function () {
    $this->actingAs($this->user, 'sanctum')
        ->deleteJson('/api/v1/auth/account', ['password' => 'wrong-password'])
        ->assertStatus(422);

    $this->assertNotSoftDeleted($this->user);
});

it('refuses to erase an account that still has open orders', function () {
    Order::factory()->create(['user_id' => $this->user->id, 'status' => 'processing']);

    $this->actingAs($this->user, 'sanctum')
        ->deleteJson('/api/v1/auth/account', ['password' => 'password'])
        ->assertStatus(422)
        ->assertJsonPath('message', 'You still have 1 open order(s). Finish or cancel them before deleting your account.');

    $this->assertNotSoftDeleted($this->user);
});

it('anonymises, erases and revokes the account once nothing is in flight', function () {
    Order::factory()->create(['user_id' => $this->user->id, 'status' => 'delivered']);
    $token = $this->user->createToken('test-device')->plainTextToken;
    $email = $this->user->email;

    $this->actingAs($this->user, 'sanctum')
        ->deleteJson('/api/v1/auth/account', ['password' => 'password'])
        ->assertOk();

    $this->assertSoftDeleted('users', ['id' => $this->user->id]);

    $erased = User::withTrashed()->find($this->user->id);
    expect($erased->name)->toBe('Deleted customer');
    expect($erased->email)->not->toBe($email);
    expect($erased->phone)->toBeNull();
    expect($erased->tokens()->count())->toBe(0);

    // The old bearer token is dead: the row is gone and a fresh request with it is refused.
    expect(PersonalAccessToken::findToken($token))->toBeNull();

    $this->app['auth']->forgetGuards();

    $this->withHeader('Authorization', "Bearer {$token}")
        ->getJson('/api/v1/auth/me')
        ->assertStatus(401);
});
