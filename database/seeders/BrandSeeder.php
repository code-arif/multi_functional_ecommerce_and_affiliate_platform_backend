<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Modules\Catalog\Database\Seeders\BrandSeeder as CatalogBrandSeeder;

class BrandSeeder extends Seeder
{
    public function run(): void
    {
        $this->call(CatalogBrandSeeder::class);
    }
}
