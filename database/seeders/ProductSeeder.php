<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Modules\Product\Database\Seeders\ProductDatabaseSeeder;

class ProductSeeder extends Seeder
{
    public function run(): void
    {
        $this->call(ProductDatabaseSeeder::class);
    }
}
