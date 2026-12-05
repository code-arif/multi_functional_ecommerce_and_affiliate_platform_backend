<?php

namespace Modules\Auth\Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Modules\Auth\Models\Address;
use Spatie\Permission\Models\Role;

/**
 * Seeds one known customer so the storefront's customer-facing API surface can be
 * exercised over HTTP on a fresh database. Previously no customer account existed,
 * which left login, address, cart, checkout and order-history flows unverified.
 */
class CustomerDatabaseSeeder extends Seeder
{
    public function run(): void
    {
        Role::findOrCreate('customer', 'web');

        $customer = User::firstOrCreate(
            ['email' => 'customer@zshop.test'],
            [
                'name'              => 'Demo Customer',
                'phone'             => '01700000099',
                'password'          => Hash::make('12345678'),
                'status'            => 'active',
                'email_verified_at' => now(),
            ]
        );

        if (! $customer->hasRole('customer')) {
            $customer->assignRole('customer');
        }

        Address::firstOrCreate(
            ['user_id' => $customer->id, 'is_default' => true],
            [
                'label'          => 'home',
                'recipient_name' => 'Demo Customer',
                'phone'          => '01700000099',
                'email'          => 'customer@zshop.test',
                'address_line1'  => 'House 12, Road 5, Dhanmondi',
                'city'           => 'Dhaka',
                'state'          => 'Dhaka',
                'postal_code'    => '1205',
                'country'        => 'Bangladesh',
            ]
        );
    }
}
