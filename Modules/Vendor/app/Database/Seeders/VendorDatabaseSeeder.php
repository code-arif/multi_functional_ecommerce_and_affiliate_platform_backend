<?php

namespace Modules\Vendor\Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Modules\Vendor\Models\Vendor;
use Modules\Vendor\Models\VendorAddress;
use Modules\Vendor\Models\VendorDocument;
use Modules\Vendor\Models\VendorProfile;
use Spatie\Permission\Models\Role;

class VendorDatabaseSeeder extends Seeder
{
    /**
     * Seed 10 verified, active marketplace sellers with profiles, verified KYC documents, and addresses.
     */
    public function run(): void
    {
        Role::firstOrCreate(['name' => 'vendor', 'guard_name' => 'web']);

        $adminId = User::whereHas('roles', fn($q) => $q->whereIn('name', ['super-admin', 'admin']))->value('id');

        $shops = [
            ['shop_name' => 'TechGalaxy Direct',     'owner' => 'Tariqul Islam',   'city' => 'Dhaka',      'commission' => 8.50,  'featured' => true,  'description' => 'Authorized flagship partner for laptops, smartphones, aerial drones, and workstation hardware.'],
            ['shop_name' => 'AudioPro Hub',          'owner' => 'Nadia Rahman',    'city' => 'Dhaka',      'commission' => 9.00,  'featured' => true,  'description' => 'Specialists in studio headphones, ANC earbuds, DAC amplifiers, and wireless Hi-Fi speakers.'],
            ['shop_name' => 'SmartLife Tech',        'owner' => 'Kamrul Hasan',    'city' => 'Chattogram', 'commission' => 10.00, 'featured' => true,  'description' => 'Smart home security cameras, IoT lighting, fitness bands, and wearable electronics.'],
            ['shop_name' => 'Zenith Camera Works',   'owner' => 'Farhana Kabir',   'city' => 'Dhaka',      'commission' => 8.00,  'featured' => true,  'description' => 'Certified optics retailer carrying mirrorless cameras, prime lenses, gimbals, and studio strobes.'],
            ['shop_name' => 'UrbanStyle Couture',    'owner' => 'Sadia Afrin',     'city' => 'Sylhet',     'commission' => 12.00, 'featured' => false, 'description' => 'Contemporary menswear, womenswear, denim essentials, and limited-edition footwear.'],
            ['shop_name' => 'Apex Home Essentials',  'owner' => 'Mahmudul Haque',  'city' => 'Rajshahi',   'commission' => 10.50, 'featured' => false, 'description' => 'Modern kitchen appliances, espresso machines, cookware sets, and smart climate appliances.'],
            ['shop_name' => 'VoltEdge Electronics',  'owner' => 'Rashedul Karim',  'city' => 'Dhaka',      'commission' => 9.50,  'featured' => true,  'description' => 'High-wattage GaN chargers, PD power banks, Thunderbolt docks, and surge protectors.'],
            ['shop_name' => 'PulseFit Athletics',    'owner' => 'Imran Chowdhury', 'city' => 'Khulna',     'commission' => 11.00, 'featured' => false, 'description' => 'Home gym equipment, running sneakers, yoga gear, and outdoor camping essentials.'],
            ['shop_name' => 'LuxeWatch Emporium',    'owner' => 'Tasnim Jahan',    'city' => 'Dhaka',      'commission' => 10.00, 'featured' => true,  'description' => 'Curated collection of luxury smartwatches, Swiss chronographs, and rugged digital watches.'],
            ['shop_name' => 'CyberGear Studios',     'owner' => 'Arifur Zaman',    'city' => 'Gazipur',    'commission' => 8.50,  'featured' => true,  'description' => 'Custom mechanical keyboards, esports mice, gaming monitors, and next-gen console bundles.'],
        ];

        foreach ($shops as $index => $shop) {
            $num = $index + 1;
            $email = "vendor{$num}@zenvex.test";
            $slug = Str::slug($shop['shop_name']);

            $user = User::updateOrCreate(
                ['email' => $email],
                [
                    'name'              => $shop['owner'],
                    'phone'             => sprintf('01711%06d', $num),
                    'password'          => Hash::make('password'),
                    'email_verified_at' => now(),
                    'status'            => 'active',
                ]
            );

            if (!$user->hasRole('vendor')) {
                $user->assignRole('vendor');
            }

            $vendor = Vendor::updateOrCreate(
                ['slug' => $slug],
                [
                    'user_id'         => $user->id,
                    'shop_name'       => $shop['shop_name'],
                    'email'           => "contact+{$slug}@zenvex.test",
                    'phone'           => sprintf('01819%06d', $num),
                    'description'     => $shop['description'],
                    'status'          => 'active',
                    'commission_rate' => $shop['commission'],
                    'commission_type' => 'percentage',
                    'approved_at'     => now()->subDays(30 - $num),
                    'approved_by'     => $adminId,
                ]
            );

            VendorProfile::updateOrCreate(
                ['vendor_id' => $vendor->id],
                [
                    'business_type'                => 'Private Limited Company',
                    'business_registration_number' => sprintf('TRD-BD-%04d-%03d', 2026, $num),
                    'tax_id'                       => sprintf('TIN-%09d', 900000000 + $num),
                    'website'                      => "https://{$slug}.zenvex.test",
                    'return_policy'                => '7-day easy replacement & return guarantee',
                    'shipping_policy'              => 'Same-day dispatch on orders before 3 PM',
                    'is_featured'                  => $shop['featured'],
                    'sort_order'                   => $num,
                ]
            );

            foreach (['trade_license', 'nid'] as $docType) {
                VendorDocument::updateOrCreate(
                    ['vendor_id' => $vendor->id, 'type' => $docType],
                    [
                        'document_path'   => "vendor-documents/{$slug}-{$docType}.pdf",
                        'document_number' => strtoupper($docType) . '-' . str_pad((string) $num, 5, '0', STR_PAD_LEFT),
                        'expiry_date'     => now()->addYears(3)->toDateString(),
                        'status'          => 'verified',
                        'verified_at'     => now()->subDays(25 - $num),
                        'verified_by'     => $adminId,
                    ]
                );
            }

            VendorAddress::updateOrCreate(
                ['vendor_id' => $vendor->id, 'label' => 'Primary Warehouse'],
                [
                    'address_line_1' => "Plot {$num}4, Sector {$num}, Commercial Hub",
                    'city'           => $shop['city'],
                    'state'          => $shop['city'],
                    'postal_code'    => (string) (1200 + $num),
                    'country'        => 'Bangladesh',
                    'is_default'     => true,
                ]
            );
        }

        $this->command?->info('VendorDatabaseSeeder: 10 verified active sellers seeded.');
    }
}
