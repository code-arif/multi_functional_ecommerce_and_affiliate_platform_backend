<?php

namespace Modules\Catalog\Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Str;
use Modules\Catalog\Models\Category;

class CategorySeeder extends Seeder
{
    /**
     * Seed 8 root categories and 18 subcategories (26 total) with descriptions & SEO metadata.
     */
    public function run(): void
    {
        $tree = [
            [
                'name'        => 'Electronics & Gadgets',
                'slug'        => 'electronics-gadgets',
                'icon'        => 'laptop',
                'is_featured' => true,
                'commission'  => 8.00,
                'description' => 'Explore flagship smartphones, ultrabooks, desktop workstations, and everyday consumer electronics engineered for performance.',
                'children'    => [
                    [
                        'name'        => 'Smartphones & Tablets',
                        'slug'        => 'smartphones-tablets',
                        'icon'        => 'smartphone',
                        'description' => 'Latest 5G smartphones, OLED tablets, styluses, and protective mobile accessories from certified brands.',
                    ],
                    [
                        'name'        => 'Laptops & Computers',
                        'slug'        => 'laptops-computers',
                        'icon'        => 'laptop',
                        'description' => 'Gaming rigs, thin-and-light ultrabooks, 4K monitors, SSDs, and workstation peripherals.',
                    ],
                    [
                        'name'        => 'Headphones & Audio',
                        'slug'        => 'headphones-audio',
                        'icon'        => 'headphones',
                        'description' => 'Active noise-cancelling headphones, wireless earbuds, studio monitors, and portable Bluetooth speakers.',
                    ],
                ],
            ],
            [
                'name'        => 'Cameras & Drones',
                'slug'        => 'cameras-drones',
                'icon'        => 'camera',
                'is_featured' => true,
                'commission'  => 9.00,
                'description' => 'Capture crisp photos and cinematic 4K footage with mirrorless cameras, aerial drones, lenses, and stabilization gear.',
                'children'    => [
                    [
                        'name'        => 'DSLR & Mirrorless',
                        'slug'        => 'dslr-mirrorless',
                        'icon'        => 'camera',
                        'description' => 'Full-frame and APS-C digital cameras for studio photography, vlogging, and commercial production.',
                    ],
                    [
                        'name'        => 'Action Cameras & Drones',
                        'slug'        => 'action-cameras-drones',
                        'icon'        => 'camera',
                        'description' => 'GPS-stabilized aerial quadcopters, waterproof action cams, and spare flight batteries.',
                    ],
                    [
                        'name'        => 'Lenses & Tripods',
                        'slug'        => 'lenses-tripods',
                        'icon'        => 'camera',
                        'description' => 'Prime lenses, zoom optics, carbon-fiber tripods, gimbals, and studio lighting kits.',
                    ],
                ],
            ],
            [
                'name'        => 'Smartwatches & Wearables',
                'slug'        => 'smartwatches-wearables',
                'icon'        => 'watch',
                'is_featured' => true,
                'commission'  => 10.00,
                'description' => 'Track workouts, heart rate, sleep, and notifications with AMOLED smartwatches and minimalist fitness bands.',
                'children'    => [
                    [
                        'name'        => 'Fitness Trackers',
                        'slug'        => 'fitness-trackers',
                        'icon'        => 'watch',
                        'description' => 'Lightweight waterproof activity bands with multi-day battery life and continuous SpO2 sensors.',
                    ],
                    [
                        'name'        => 'Luxury Smartwatches',
                        'slug'        => 'luxury-smartwatches',
                        'icon'        => 'watch',
                        'description' => 'Sapphire-glass titanium smartwatches and classic chronographs built for work and travel.',
                    ],
                ],
            ],
            [
                'name'        => 'Fashion & Apparel',
                'slug'        => 'fashion-apparel',
                'icon'        => 'shirt',
                'is_featured' => true,
                'commission'  => 12.00,
                'description' => 'Seasonal outerwear, casual essentials, athletic footwear, and tailored menswear & womenswear collections.',
                'children'    => [
                    [
                        'name'        => "Men's Wear",
                        'slug'        => 'mens-wear',
                        'icon'        => 'shirt',
                        'description' => 'Oxford shirts, denim jeans, polo tees, hoodies, and formal blazers tailored for daily comfort.',
                    ],
                    [
                        'name'        => "Women's Wear",
                        'slug'        => 'womens-wear',
                        'icon'        => 'shirt',
                        'description' => 'Contemporary dresses, knitwear, handbags, and office-to-weekend wardrobe staples.',
                    ],
                    [
                        'name'        => 'Footwear & Sneakers',
                        'slug'        => 'footwear-sneakers',
                        'icon'        => 'shirt',
                        'description' => 'Cushioned running sneakers, leather boots, casual trainers, and performance insoles.',
                    ],
                ],
            ],
            [
                'name'        => 'Home & Kitchen',
                'slug'        => 'home-kitchen',
                'icon'        => 'home',
                'is_featured' => true,
                'commission'  => 10.00,
                'description' => 'Upgrade every room with smart climate devices, espresso makers, air fryers, cookware, and modern home accents.',
                'children'    => [
                    [
                        'name'        => 'Kitchen Appliances',
                        'slug'        => 'kitchen-appliances',
                        'icon'        => 'home',
                        'description' => 'Digital air fryers, espresso machines, high-speed blenders, and electric kettles.',
                    ],
                    [
                        'name'        => 'Smart Home Devices',
                        'slug'        => 'smart-home-devices',
                        'icon'        => 'cpu',
                        'description' => 'Wi-Fi security cameras, robot vacuums, smart plugs, and voice-controlled ambient lighting.',
                    ],
                ],
            ],
            [
                'name'        => 'Gaming & Accessories',
                'slug'        => 'gaming-accessories',
                'icon'        => 'cpu',
                'is_featured' => true,
                'commission'  => 8.50,
                'description' => 'Competitive gaming consoles, hot-swappable mechanical keyboards, ultralight mice, and GaN fast-charging hubs.',
                'children'    => [
                    [
                        'name'        => 'Gaming Consoles & Gear',
                        'slug'        => 'gaming-consoles-gear',
                        'icon'        => 'cpu',
                        'description' => 'Next-gen consoles, wireless controllers, racing wheels, and surround gaming headsets.',
                    ],
                    [
                        'name'        => 'Chargers, Power Banks & Cables',
                        'slug'        => 'chargers-power-banks',
                        'icon'        => 'cpu',
                        'description' => '65W-140W GaN wall chargers, high-capacity USB-C power banks, and braided Thunderbolt cables.',
                    ],
                ],
            ],
            [
                'name'        => 'Health & Beauty',
                'slug'        => 'health-beauty',
                'icon'        => 'sparkles',
                'is_featured' => false,
                'commission'  => 14.00,
                'description' => 'Dermatologist-tested serums, electric toothbrushes, grooming trimmers, and wellness essentials.',
                'children'    => [
                    [
                        'name'        => 'Skincare & Serums',
                        'slug'        => 'skincare-serums',
                        'icon'        => 'sparkles',
                        'description' => 'Hydrating cleansers, vitamin C serums, SPF sunscreens, and barrier repair moisturizers.',
                    ],
                    [
                        'name'        => 'Personal Grooming',
                        'slug'        => 'personal-grooming',
                        'icon'        => 'sparkles',
                        'description' => 'Cordless hair clippers, ionic hair dryers, sonic toothbrushes, and travel shavers.',
                    ],
                ],
            ],
            [
                'name'        => 'Sports & Outdoors',
                'slug'        => 'sports-outdoors',
                'icon'        => 'cpu',
                'is_featured' => false,
                'commission'  => 11.00,
                'description' => 'Adjustable dumbbells, yoga mats, insulated flasks, weatherproof tents, and endurance training gear.',
                'children'    => [
                    [
                        'name'        => 'Gym & Fitness Gear',
                        'slug'        => 'gym-fitness-gear',
                        'icon'        => 'cpu',
                        'description' => 'Resistance bands, adjustable weights, foam rollers, and home workout stations.',
                    ],
                ],
            ],
        ];

        foreach ($tree as $rootIndex => $rootData) {
            $root = Category::updateOrCreate(
                ['slug' => $rootData['slug']],
                [
                    'parent_id'        => null,
                    'name'             => $rootData['name'],
                    'description'      => $rootData['description'],
                    'icon'             => $rootData['icon'],
                    'meta_title'       => $rootData['name'] . ' | Shop Online',
                    'meta_description' => Str::limit($rootData['description'], 155),
                    'meta_keywords'    => Str::lower($rootData['name']) . ', ecommerce, shop',
                    'sort_order'       => $rootIndex + 1,
                    'is_featured'      => $rootData['is_featured'],
                    'is_active'        => true,
                    'status'           => 'approved',
                    'commission_rate'  => $rootData['commission'],
                    'depth'            => 0,
                ]
            );

            foreach ($rootData['children'] as $childIndex => $childData) {
                Category::updateOrCreate(
                    ['slug' => $childData['slug']],
                    [
                        'parent_id'        => $root->id,
                        'name'             => $childData['name'],
                        'description'      => $childData['description'],
                        'icon'             => $childData['icon'],
                        'meta_title'       => $childData['name'] . ' — ' . $rootData['name'],
                        'meta_description' => Str::limit($childData['description'], 155),
                        'meta_keywords'    => Str::lower($childData['name'] . ', ' . $rootData['name']),
                        'sort_order'       => $childIndex + 1,
                        'is_featured'      => $childIndex === 0,
                        'is_active'        => true,
                        'status'           => 'approved',
                        'commission_rate'  => $rootData['commission'],
                        'depth'            => 1,
                    ]
                );
            }
        }

        $this->command?->info('CategorySeeder: 26 approved categories (8 root, 18 subcategories) seeded.');
    }
}
