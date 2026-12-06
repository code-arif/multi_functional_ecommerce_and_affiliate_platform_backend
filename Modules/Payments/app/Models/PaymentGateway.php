<?php

namespace Modules\Payments\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Cache;
use Modules\Core\Traits\HasUuid;

class PaymentGateway extends Model
{
    use HasUuid;
    use SoftDeletes;

    public const CACHE_KEY_PUBLIC = 'payments:public_gateways:v1';

    protected $table = 'payment_gateways';

    protected $fillable = [
        'code',
        'driver',
        'name',
        'category',
        'description',
        'instructions',
        'icon',
        'mode',
        'acceptance_tested_at',
        'is_active',
        'is_default',
        'requires_online_action',
        'fee_type',
        'fee_amount',
        'min_order_amount',
        'max_order_amount',
        'supported_currencies',
        'credentials',
        'config',
        'settings',
        'sort_order',
    ];

    protected $hidden = [
        'id',
        'credentials',
        'deleted_at',
    ];

    protected $casts = [
        'is_active'              => 'boolean',
        'acceptance_tested_at'   => 'datetime',
        'is_default'             => 'boolean',
        'requires_online_action' => 'boolean',
        'fee_amount'             => 'decimal:2',
        'min_order_amount'       => 'decimal:2',
        'max_order_amount'       => 'decimal:2',
        'supported_currencies'   => 'array',
        'credentials'            => 'encrypted:array',
        'config'                 => 'array',
        'settings'               => 'array',
        'sort_order'             => 'integer',
    ];

    protected static function booted(): void
    {
        $flushCache = static function (): void {
            Cache::forget(self::CACHE_KEY_PUBLIC);
        };

        static::saved($flushCache);
        static::deleted($flushCache);
        static::restored($flushCache);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('sort_order')->orderBy('id');
    }

    public function calculateFee(float $amount): float
    {
        $feeAmount = (float) ($this->fee_amount ?? 0);
        if ($feeAmount <= 0 || $this->fee_type === 'none') {
            return 0.0;
        }

        if ($this->fee_type === 'percentage') {
            return round($amount * ($feeAmount / 100), 2);
        }

        if ($this->fee_type === 'fixed') {
            return round($feeAmount, 2);
        }

        return 0.0;
    }

    public function supportsCurrency(?string $currency): bool
    {
        if (! $currency || empty($this->supported_currencies)) {
            return true;
        }

        return in_array(strtoupper($currency), array_map('strtoupper', $this->supported_currencies), true);
    }

    /**
     * A live online gateway may only take customer money once a real transaction
     * has been confirmed through it. Offline methods never need acceptance, and
     * sandbox mode is how the test is run, so both are exempt.
     */
    public function acceptancePending(): bool
    {
        return $this->requires_online_action
            && $this->mode === 'live'
            && $this->acceptance_tested_at === null;
    }

    public function amountEligibilityError(float $amount): ?string
    {
        if ($this->min_order_amount !== null && $amount < (float) $this->min_order_amount) {
            return "Minimum order amount for {$this->name} is " . number_format((float) $this->min_order_amount, 2) . '.';
        }

        if ($this->max_order_amount !== null && $amount > (float) $this->max_order_amount) {
            return "Maximum order amount for {$this->name} is " . number_format((float) $this->max_order_amount, 2) . '.';
        }

        return null;
    }

    /**
     * Schema definitions for built-in gateway credential & setting fields
     * consumed dynamically by the Admin Panel (/settings/payment).
     */
    public static function driverSchemas(): array
    {
        return [
            'cod' => [
                'credentials' => [],
                'settings'    => [
                    ['key' => 'auto_confirm_order', 'label' => 'Auto-confirm COD orders', 'type' => 'boolean', 'default' => false],
                    ['key' => 'require_phone', 'label' => 'Require phone number on COD orders', 'type' => 'boolean', 'default' => true],
                    ['key' => 'allow_open_box_inspection', 'label' => 'Allow courier inspection note', 'type' => 'boolean', 'default' => false],
                ],
            ],
            'stripe' => [
                'credentials' => [
                    ['key' => 'publishable_key', 'label' => 'Publishable Key', 'secret' => false, 'placeholder' => 'pk_live_...'],
                    ['key' => 'secret_key', 'label' => 'Secret Key', 'secret' => true, 'placeholder' => 'sk_live_...'],
                    ['key' => 'webhook_secret', 'label' => 'Webhook Signing Secret', 'secret' => true, 'placeholder' => 'whsec_...'],
                ],
                'settings' => [],
            ],
            'sslcommerz' => [
                'credentials' => [
                    ['key' => 'store_id', 'label' => 'Store ID', 'secret' => false, 'placeholder' => 'yourstore123'],
                    ['key' => 'store_password', 'label' => 'Store Password', 'secret' => true, 'placeholder' => 'Store password'],
                ],
                'settings' => [],
            ],
            'bkash' => [
                'credentials' => [
                    ['key' => 'app_key', 'label' => 'App Key', 'secret' => false, 'placeholder' => 'bKash App Key'],
                    ['key' => 'app_secret', 'label' => 'App Secret', 'secret' => true, 'placeholder' => 'bKash App Secret'],
                    ['key' => 'username', 'label' => 'Username', 'secret' => false, 'placeholder' => 'Merchant username'],
                    ['key' => 'password', 'label' => 'Password', 'secret' => true, 'placeholder' => 'Merchant password'],
                ],
                'settings' => [],
            ],
            'nagad' => [
                'credentials' => [
                    ['key' => 'merchant_id', 'label' => 'Merchant ID', 'secret' => false, 'placeholder' => 'Nagad Merchant ID'],
                    ['key' => 'merchant_number', 'label' => 'Merchant Account Number', 'secret' => false, 'placeholder' => '01XXXXXXXXX'],
                    ['key' => 'public_key', 'label' => 'PG Public Key', 'secret' => false, 'placeholder' => 'RSA Public Key'],
                    ['key' => 'private_key', 'label' => 'Merchant Private Key', 'secret' => true, 'placeholder' => 'RSA Private Key'],
                ],
                'settings' => [],
            ],
            'manual' => [
                'credentials' => [],
                'settings'    => [
                    ['key' => 'account_name', 'label' => 'Account / Beneficiary Name', 'type' => 'text', 'default' => ''],
                    ['key' => 'account_number', 'label' => 'Account / IBAN Number', 'type' => 'text', 'default' => ''],
                    ['key' => 'bank_name', 'label' => 'Bank / Provider Name', 'type' => 'text', 'default' => ''],
                ],
            ],
        ];
    }

    /**
     * Built-in gateway catalog seeded automatically on fresh databases.
     */
    public static function defaultDefinitions(): array
    {
        return [
            [
                'code'                   => 'cod',
                'driver'                 => 'cod',
                'name'                   => 'Cash on Delivery (COD)',
                'category'               => 'cod',
                'description'            => 'Pay with cash when your order is delivered to your doorstep.',
                'instructions'           => 'Please keep the exact cash amount ready at delivery. Courier inspection depends on seller policy.',
                'icon'                   => 'banknote',
                'mode'                   => 'live',
                'is_active'              => true,
                'is_default'             => true,
                'requires_online_action' => false,
                'fee_type'               => 'none',
                'fee_amount'             => 0,
                'min_order_amount'       => null,
                'max_order_amount'       => null,
                'supported_currencies'   => ['BDT', 'USD'],
                'credentials'            => [],
                'config'                 => ['supports_refund' => false, 'offline' => true],
                'settings'               => [
                    'auto_confirm_order'        => false,
                    'require_phone'             => true,
                    'allow_open_box_inspection' => false,
                ],
                'sort_order'             => 1,
            ],
            [
                'code'                   => 'stripe',
                'driver'                 => 'stripe',
                'name'                   => 'Stripe (Cards)',
                'category'               => 'online',
                'description'            => 'Credit and debit card payments via Stripe.',
                'instructions'           => 'You will complete card verification securely using Stripe.',
                'icon'                   => 'credit-card',
                'mode'                   => 'sandbox',
                'is_active'              => false,
                'is_default'             => false,
                'requires_online_action' => true,
                'fee_type'               => 'none',
                'fee_amount'             => 0,
                'supported_currencies'   => ['USD', 'EUR', 'GBP', 'BDT'],
                'credentials'            => [],
                'config'                 => ['supports_refund' => true, 'upcoming' => true],
                'settings'               => [],
                'sort_order'             => 2,
            ],
            [
                'code'                   => 'sslcommerz',
                'driver'                 => 'sslcommerz',
                'name'                   => 'SSLCommerz',
                'category'               => 'online',
                'description'            => 'Cards, mobile banking & internet banking gateway for Bangladesh.',
                'instructions'           => 'Redirect securely to SSLCommerz to complete your payment.',
                'icon'                   => 'shield-check',
                'mode'                   => 'sandbox',
                // Sandbox acceptance run confirmed a real transaction end to end on
                // 2026-12-05 (docs/DEVELOPMENT_PROGRESS.md §3.22): a payment settled
                // from a live IPN and the replay was idempotent. Recorded here so the
                // gateway does not silently lose sellability when it goes live.
                'acceptance_tested_at'   => '2026-12-05 12:00:00',
                'is_active'              => false,
                'is_default'             => false,
                'requires_online_action' => true,
                'fee_type'               => 'none',
                'fee_amount'             => 0,
                'supported_currencies'   => ['BDT', 'USD'],
                'credentials'            => [],
                'config'                 => ['supports_refund' => true, 'upcoming' => true],
                'settings'               => [],
                'sort_order'             => 3,
            ],
            [
                'code'                   => 'bkash',
                'driver'                 => 'bkash',
                'name'                   => 'bKash',
                'category'               => 'online',
                'description'            => 'Mobile wallet checkout via bKash.',
                'instructions'           => 'Authorize payment with your bKash wallet PIN and OTP.',
                'icon'                   => 'wallet',
                'mode'                   => 'sandbox',
                'is_active'              => false,
                'is_default'             => false,
                'requires_online_action' => true,
                'fee_type'               => 'none',
                'fee_amount'             => 0,
                'supported_currencies'   => ['BDT'],
                'credentials'            => [],
                'config'                 => ['supports_refund' => true, 'upcoming' => true],
                'settings'               => [],
                'sort_order'             => 4,
            ],
            [
                'code'                   => 'nagad',
                'driver'                 => 'nagad',
                'name'                   => 'Nagad',
                'category'               => 'online',
                'description'            => 'Digital financial service wallet payment via Nagad.',
                'instructions'           => 'Authorize payment via your Nagad mobile account.',
                'icon'                   => 'zap',
                'mode'                   => 'sandbox',
                'is_active'              => false,
                'is_default'             => false,
                'requires_online_action' => true,
                'fee_type'               => 'none',
                'fee_amount'             => 0,
                'supported_currencies'   => ['BDT'],
                'credentials'            => [],
                'config'                 => ['supports_refund' => true, 'upcoming' => true],
                'settings'               => [],
                'sort_order'             => 5,
            ],
            [
                'code'                   => 'bank_transfer',
                'driver'                 => 'manual',
                'name'                   => 'Direct Bank Transfer',
                'category'               => 'manual',
                'description'            => 'Transfer directly to our corporate bank account and share reference ID.',
                'instructions'           => 'Your order remains pending until our finance team verifies the transfer.',
                'icon'                   => 'landmark',
                'mode'                   => 'live',
                'is_active'              => false,
                'is_default'             => false,
                'requires_online_action' => false,
                'fee_type'               => 'none',
                'fee_amount'             => 0,
                'supported_currencies'   => ['BDT', 'USD'],
                'credentials'            => [],
                'config'                 => ['supports_refund' => false, 'offline' => true],
                'settings'               => [
                    'account_name'   => '',
                    'account_number' => '',
                    'bank_name'      => '',
                ],
                'sort_order'             => 6,
            ],
        ];
    }

    public static function seedDefaults(): void
    {
        foreach (self::defaultDefinitions() as $item) {
            self::withTrashed()->firstOrCreate(['code' => $item['code']], $item);
        }
    }
}
