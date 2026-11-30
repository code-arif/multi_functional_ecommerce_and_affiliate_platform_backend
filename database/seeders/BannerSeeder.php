<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Modules\Cms\Models\Banner;

class BannerSeeder extends Seeder
{
    public function run(): void
    {
        Banner::truncate();

        $banners = [
            // hero_slider
            [
                'title'       => 'Precision 4K Aerial Drones',
                'subtitle'    => 'High-speed quadcopters with 3-axis gimbal stabilization & smart tracking.',
                'badge'       => 'Exclusive Deal',
                'price_note'  => 'Starting at $275.00',
                'image'       => 'https://picsum.photos/seed/hero1/1200/500',
                'link'        => '/shop?category=cameras-photography',
                'button_text' => 'Shop Drones',
                'position'    => 'hero_slider',
                'sort_order'  => 1,
                'is_active'   => true,
            ],
            [
                'title'       => 'Wireless Studio Headphones',
                'subtitle'    => 'Immerse in pure acoustics with 40h playtime and active hybrid noise cancellation.',
                'badge'       => 'Audio Perfection',
                'price_note'  => 'Save 20% This Week',
                'image'       => 'https://picsum.photos/seed/hero2/1200/500',
                'link'        => '/shop?category=headphones-audio',
                'button_text' => 'Discover Audio',
                'position'    => 'hero_slider',
                'sort_order'  => 2,
                'is_active'   => true,
            ],
            [
                'title'       => 'Next-Gen Smartwatches',
                'subtitle'    => 'Always-on OLED display, comprehensive health analytics, and water resistance.',
                'badge'       => 'Trending Wearables',
                'price_note'  => 'Under $150.00',
                'image'       => 'https://picsum.photos/seed/hero3/1200/500',
                'link'        => '/shop?category=smartwatches',
                'button_text' => 'Explore Wearables',
                'position'    => 'hero_slider',
                'sort_order'  => 3,
                'is_active'   => true,
            ],

            // homepage_middle
            [
                'title'       => 'Free Nationwide Express Shipping',
                'subtitle'    => 'Enjoy complimentary express delivery on qualifying orders across all verified vendors.',
                'badge'       => 'Limited Time',
                'image'       => 'https://picsum.photos/seed/mid1/1200/320',
                'link'        => '/shop',
                'button_text' => 'Shop Now',
                'position'    => 'homepage_middle',
                'sort_order'  => 1,
                'is_active'   => true,
            ],
        ];

        foreach ($banners as $banner) {
            Banner::create($banner);
        }

        $this->command->info('Banners seeded inside Modules\Cms: 3 hero_slider + 1 homepage_middle');
    }
}
