<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Modules\Catalog\Database\Seeders\BrandSeeder as CatalogBrandSeeder;
use Modules\Catalog\Database\Seeders\CategorySeeder;
use Modules\Auth\Database\Seeders\CustomerDatabaseSeeder;
use Modules\Finance\Database\Seeders\TaxSeeder;
use Modules\Orders\Database\Seeders\OrdersDatabaseSeeder;
use Modules\Payments\Models\PaymentGateway;
use Modules\Product\Database\Seeders\ProductDatabaseSeeder;
use Modules\RBAC\Database\Seeders\RBACSeeder;
use Modules\Vendor\Database\Seeders\VendorDatabaseSeeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([
            RBACSeeder::class,
            TaxSeeder::class,
            CategorySeeder::class,
            CatalogBrandSeeder::class,
            VendorDatabaseSeeder::class,
            CustomerDatabaseSeeder::class,
            ProductDatabaseSeeder::class,
            OrdersDatabaseSeeder::class,
        ]);

        PaymentGateway::seedDefaults();
    }
}
