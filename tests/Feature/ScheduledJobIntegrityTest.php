<?php

use App\Jobs\CleanExpiredCarts;
use App\Jobs\ProcessInventoryUpdate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Cart\Models\Cart;
use Modules\Core\Services\Cache\CacheService;
use Modules\Product\Models\Product;
use Modules\Promotions\Services\FlashSaleService;

uses(RefreshDatabase::class);

it('clean expired carts job removes only expired guest carts', function () {
    $expired = Cart::create([
        'session_id' => 'expired-guest-session',
        'expires_at' => now()->subHour(),
    ]);

    $live = Cart::create([
        'session_id' => 'live-guest-session',
        'expires_at' => now()->addHour(),
    ]);

    (new CleanExpiredCarts)->handle(app(FlashSaleService::class));

    $this->assertDatabaseMissing('carts', ['id' => $expired->id]);
    $this->assertDatabaseHas('carts', ['id' => $live->id]);
});

it('process inventory update job applies stock movement to the module product model', function () {
    $product = Product::factory()->create([
        'stock_quantity' => 10,
        'total_sold' => 0,
        'low_stock_threshold' => 2,
        'stock_status' => 'in_stock',
    ]);

    (new ProcessInventoryUpdate($product->id, 3))->handle(app(CacheService::class));

    $product->refresh();

    $this->assertEquals(7, (int) $product->stock_quantity);
    $this->assertEquals(3, (int) $product->total_sold);
    $this->assertEquals('in_stock', $product->stock_status);
});
