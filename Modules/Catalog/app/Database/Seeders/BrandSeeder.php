<?php

namespace Modules\Catalog\Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Str;
use Modules\Catalog\Models\Brand;

class BrandSeeder extends Seeder
{
    /**
     * Seed 20 marketplace brands with descriptions and SEO metadata.
     */
    public function run(): void
    {
        $brands = [
            ['name' => 'Apple',    'website' => 'https://www.apple.com',    'featured' => true,  'description' => 'Consumer electronics, iPhone smartphones, Mac laptops, iPad tablets, and wearable accessories.'],
            ['name' => 'Samsung',  'website' => 'https://www.samsung.com',  'featured' => true,  'description' => 'Global innovator in Galaxy mobile devices, QLED displays, smart appliances, and SSD storage.'],
            ['name' => 'Sony',     'website' => 'https://www.sony.com',     'featured' => true,  'description' => 'Industry-leading Alpha mirrorless cameras, PlayStation gaming consoles, and noise-cancelling audio.'],
            ['name' => 'LG',       'website' => 'https://www.lg.com',       'featured' => true,  'description' => 'UltraGear gaming monitors, OLED smart TVs, and energy-efficient smart home appliances.'],
            ['name' => 'Dell',     'website' => 'https://www.dell.com',     'featured' => true,  'description' => 'XPS ultrabooks, Precision workstations, Alienware gaming rigs, and enterprise monitors.'],
            ['name' => 'HP',       'website' => 'https://www.hp.com',       'featured' => false, 'description' => 'Spectre and Pavilion laptops, laser printers, and versatile office hardware solutions.'],
            ['name' => 'Lenovo',   'website' => 'https://www.lenovo.com',   'featured' => false, 'description' => 'ThinkPad business notebooks, Legion gaming laptops, and Android productivity tablets.'],
            ['name' => 'Asus',     'website' => 'https://www.asus.com',     'featured' => true,  'description' => 'ROG gaming laptops, ZenBook ultrabooks, motherboards, and high-refresh monitors.'],
            ['name' => 'Acer',     'website' => 'https://www.acer.com',     'featured' => false, 'description' => 'Swift thin laptops, Predator gaming hardware, and value home-office displays.'],
            ['name' => 'Huawei',   'website' => 'https://www.huawei.com',   'featured' => false, 'description' => 'Connected wearables, tablets, Wi-Fi 6 routers, and mobile computing devices.'],
            ['name' => 'Xiaomi',   'website' => 'https://www.mi.com',       'featured' => true,  'description' => 'Smart ecosystem electronics including phones, smart bands, robot vacuums, and audio gear.'],
            ['name' => 'Anker',    'website' => 'https://www.anker.com',    'featured' => true,  'description' => 'GaN Prime fast chargers, Soundcore headphones, high-capacity power banks, and USB-C hubs.'],
            ['name' => 'Logitech', 'website' => 'https://www.logitech.com', 'featured' => true,  'description' => 'MX Master productivity mice, mechanical keyboards, webcams, and esports peripherals.'],
            ['name' => 'DJI',      'website' => 'https://www.dji.com',      'featured' => true,  'description' => 'Stabilized 4K aerial drones, Osmo gimbals, wireless mics, and action cameras.'],
            ['name' => 'Canon',    'website' => 'https://www.canon.com',    'featured' => false, 'description' => 'EOS mirrorless cameras, RF cinema lenses, and professional photo printers.'],
            ['name' => 'Nike',     'website' => 'https://www.nike.com',     'featured' => true,  'description' => 'Performance running footwear, breathable athletic apparel, and training essentials.'],
            ['name' => 'Adidas',   'website' => 'https://www.adidas.com',   'featured' => true,  'description' => 'Sportswear, Ultraboost sneakers, and everyday streetwear collections.'],
            ['name' => 'Puma',     'website' => 'https://www.puma.com',     'featured' => false, 'description' => 'Athletic footwear, training bags, and modern activewear designed for speed and comfort.'],
            ['name' => 'Rolex',    'website' => 'https://www.rolex.com',    'featured' => false, 'description' => 'Precision Swiss chronometer timepieces crafted for durability and timeless styling.'],
            ['name' => 'Casio',    'website' => 'https://www.casio.com',    'featured' => false, 'description' => 'G-Shock rugged watches, classic digital timepieces, and fitness chronographs.'],
        ];

        foreach ($brands as $index => $brand) {
            $slug = Str::slug($brand['name']);

            Brand::updateOrCreate(
                ['slug' => $slug],
                [
                    'name'             => $brand['name'],
                    'description'      => $brand['description'],
                    'website'          => $brand['website'],
                    'meta_title'       => "{$brand['name']} Authorized Brand Store",
                    'meta_description' => $brand['description'],
                    'is_active'        => true,
                    'is_featured'      => $brand['featured'],
                    'status'           => 'approved',
                    'sort_order'       => $index + 1,
                ]
            );
        }

        $this->command?->info('BrandSeeder: 20 approved brands with descriptions seeded.');
    }
}
