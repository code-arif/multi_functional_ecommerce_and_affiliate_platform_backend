<?php

namespace Modules\Payments\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Modules\Payments\Models\PaymentGateway;

class PaymentGatewayService
{
    public const MASKED_SECRET = '********';

    /**
     * Guarantee default gateways (including active COD) exist even before explicit seeding.
     */
    public function ensureDefaultsSeeded(): void
    {
        if (PaymentGateway::withTrashed()->count() === 0) {
            PaymentGateway::seedDefaults();
        }
    }

    /**
     * Cached public gateways list for Storefront Checkout (no secrets).
     */
    public function getPublicGateways(?float $orderAmount = null, ?string $currency = null): array
    {
        $this->ensureDefaultsSeeded();

        $currencyCode = strtoupper($currency ?: config('ecommerce.currency', 'BDT'));

        $raw = Cache::remember(PaymentGateway::CACHE_KEY_PUBLIC, 3600, function () {
            return PaymentGateway::query()
                ->active()
                ->ordered()
                ->get()
                ->filter(fn (PaymentGateway $gw) => $this->isSellable($gw))
                ->map(fn (PaymentGateway $gw) => [
                    'uuid'                   => $gw->uuid,
                    'code'                   => $gw->code,
                    'driver'                 => $gw->driver,
                    'name'                   => $gw->name,
                    'category'               => $gw->category,
                    'description'            => $gw->description,
                    'instructions'           => $gw->instructions,
                    'icon'                   => $gw->icon,
                    'mode'                   => $gw->mode,
                    'is_default'             => (bool) $gw->is_default,
                    'requires_online_action' => (bool) $gw->requires_online_action,
                    'fee_type'               => $gw->fee_type,
                    'fee_amount'             => (float) $gw->fee_amount,
                    'min_order_amount'       => $gw->min_order_amount !== null ? (float) $gw->min_order_amount : null,
                    'max_order_amount'       => $gw->max_order_amount !== null ? (float) $gw->max_order_amount : null,
                    'supported_currencies'   => $gw->supported_currencies ?? [],
                    'public_config'          => $gw->config ?? [],
                    'settings'               => $this->extractPublicSettings($gw),
                    'sort_order'             => (int) $gw->sort_order,
                ])
                ->values()
                ->all();
        });

        return array_map(function (array $gw) use ($orderAmount, $currencyCode) {
            $eligible = true;
            $reason = null;

            $supported = $gw['supported_currencies'] ?? [];
            if (! empty($supported) && ! in_array($currencyCode, array_map('strtoupper', $supported), true)) {
                $eligible = false;
                $reason = "Not available for {$currencyCode}.";
            }

            if ($eligible && $orderAmount !== null) {
                if ($gw['min_order_amount'] !== null && $orderAmount < (float) $gw['min_order_amount']) {
                    $eligible = false;
                    $reason = 'Minimum order ' . number_format((float) $gw['min_order_amount'], 2);
                } elseif ($gw['max_order_amount'] !== null && $orderAmount > (float) $gw['max_order_amount']) {
                    $eligible = false;
                    $reason = 'Maximum order ' . number_format((float) $gw['max_order_amount'], 2);
                }
            }

            $fee = 0.0;
            if ($orderAmount !== null && $gw['fee_amount'] > 0) {
                if ($gw['fee_type'] === 'fixed') {
                    $fee = round((float) $gw['fee_amount'], 2);
                } elseif ($gw['fee_type'] === 'percentage') {
                    $fee = round($orderAmount * ((float) $gw['fee_amount'] / 100), 2);
                }
            }

            $gw['eligible'] = $eligible;
            $gw['ineligible_reason'] = $reason;
            $gw['calculated_fee'] = $fee;

            return $gw;
        }, $raw);
    }

    /**
     * Resolve and validate a payment gateway for live checkout.
     */
    public function resolveActiveGatewayOrFail(string $code, float $orderAmount = 0, ?string $currency = null): PaymentGateway
    {
        $this->ensureDefaultsSeeded();

        $gateway = PaymentGateway::query()
            ->where('code', strtolower(trim($code)))
            ->first();

        if (! $gateway || ! $gateway->is_active) {
            throw new InvalidArgumentException("Payment method '{$code}' is currently unavailable.");
        }

        if ($gateway->acceptancePending()) {
            throw new InvalidArgumentException("Payment method '{$gateway->name}' is not available yet.");
        }

        if (! $this->isSellable($gateway)) {
            throw new InvalidArgumentException("Payment method '{$gateway->name}' is not available yet.");
        }

        $currencyCode = strtoupper($currency ?: config('ecommerce.currency', 'BDT'));
        if (! $gateway->supportsCurrency($currencyCode)) {
            throw new InvalidArgumentException("{$gateway->name} does not support {$currencyCode}.");
        }

        if ($orderAmount > 0 && ($error = $gateway->amountEligibilityError($orderAmount)) !== null) {
            throw new InvalidArgumentException($error);
        }

        return $gateway;
    }

    /**
     * Whether a gateway can actually collect money right now.
     *
     * Offline methods (COD, manual bank transfer) need no charge driver; every gateway
     * that requires an online action must have a concrete driver registered on
     * PaymentService. This stops an admin toggle from exposing a gateway that would
     * fail at capture time.
     */
    public function isSellable(PaymentGateway $gateway): bool
    {
        if (! $gateway->requires_online_action) {
            return true;
        }

        if (! array_key_exists($gateway->driver, PaymentService::driverClasses())) {
            return false;
        }

        // A driver on paper is not proof that money moves: a live gateway stays
        // unsellable until a real transaction has been confirmed through it.
        return ! $gateway->acceptancePending();
    }

    public function listForAdmin(): array
    {
        $this->ensureDefaultsSeeded();

        return PaymentGateway::query()
            ->ordered()
            ->get()
            ->map(fn (PaymentGateway $gw) => $this->serializeAdminGateway($gw))
            ->values()
            ->all();
    }

    public function listTrashedForAdmin(): array
    {
        $this->ensureDefaultsSeeded();

        return PaymentGateway::onlyTrashed()
            ->ordered()
            ->get()
            ->map(fn (PaymentGateway $gw) => $this->serializeAdminGateway($gw))
            ->values()
            ->all();
    }

    public function findByIdentifierOrFail(string $identifier, bool $withTrashed = false): PaymentGateway
    {
        $query = $withTrashed ? PaymentGateway::withTrashed() : PaymentGateway::query();

        return $query
            ->where(function ($q) use ($identifier) {
                $q->where('uuid', $identifier)
                  ->orWhere('code', strtolower($identifier));
            })
            ->firstOrFail();
    }

    public function softDeleteGateway(PaymentGateway $gateway): void
    {
        if ($gateway->is_default) {
            throw new InvalidArgumentException('Cannot delete the default payment gateway. Set another method as default first.');
        }

        DB::transaction(function () use ($gateway) {
            if ($gateway->is_active) {
                $gateway->update(['is_active' => false]);
            }
            $gateway->delete();
        });
    }

    public function restoreGateway(PaymentGateway $gateway): PaymentGateway
    {
        DB::transaction(function () use ($gateway) {
            if ($gateway->trashed()) {
                $gateway->restore();
            }
            // Keep disabled after restore so admin reviews configuration before enabling at checkout
            $gateway->update(['is_active' => false]);
        });

        return $gateway->fresh();
    }

    public function createGateway(array $data): PaymentGateway
    {
        $this->ensureDefaultsSeeded();

        $code = Str::slug($data['code'] ?? $data['name'], '_');

        return DB::transaction(function () use ($data, $code) {
            $maxOrder = (int) PaymentGateway::max('sort_order');

            if (! empty($data['is_default'])) {
                PaymentGateway::query()->update(['is_default' => false]);
            }

            return PaymentGateway::create([
                'code'                   => $code,
                'driver'                 => $data['driver'] ?? 'manual',
                'name'                   => $data['name'],
                'category'               => $data['category'] ?? (($data['driver'] ?? 'manual') === 'cod' ? 'cod' : 'manual'),
                'description'            => $data['description'] ?? null,
                'instructions'           => $data['instructions'] ?? null,
                'icon'                   => $data['icon'] ?? 'wallet',
                'mode'                   => $data['mode'] ?? 'live',
                'acceptance_tested_at'   => $data['acceptance_tested_at'] ?? null,
                'is_active'              => (bool) ($data['is_active'] ?? false),
                'is_default'             => (bool) ($data['is_default'] ?? false),
                'requires_online_action' => (bool) ($data['requires_online_action'] ?? (($data['category'] ?? 'manual') === 'online')),
                'fee_type'               => $data['fee_type'] ?? 'none',
                'fee_amount'             => $data['fee_amount'] ?? 0,
                'min_order_amount'       => $data['min_order_amount'] ?? null,
                'max_order_amount'       => $data['max_order_amount'] ?? null,
                'supported_currencies'   => $data['supported_currencies'] ?? ['BDT'],
                'credentials'            => $data['credentials'] ?? [],
                'config'                 => $data['config'] ?? [],
                'settings'               => $data['settings'] ?? [],
                'sort_order'             => $data['sort_order'] ?? ($maxOrder + 1),
            ]);
        });
    }

    public function updateGateway(PaymentGateway $gateway, array $data): PaymentGateway
    {
        return DB::transaction(function () use ($gateway, $data) {
            if (! empty($data['is_default'])) {
                PaymentGateway::where('id', '!=', $gateway->id)->update(['is_default' => false]);
            }

            if (array_key_exists('credentials', $data) && is_array($data['credentials'])) {
                $existing = $gateway->credentials ?? [];
                $merged = $existing;
                foreach ($data['credentials'] as $key => $val) {
                    if ($val === self::MASKED_SECRET) {
                        continue; // Keep previously stored secret intact
                    }
                    if ($val === null || $val === '') {
                        unset($merged[$key]);
                    } else {
                        $merged[$key] = $val;
                    }
                }
                $data['credentials'] = $merged;
            }

            if (array_key_exists('settings', $data) && is_array($data['settings'])) {
                $data['settings'] = array_merge($gateway->settings ?? [], $data['settings']);
            }

            if (array_key_exists('config', $data) && is_array($data['config'])) {
                $data['config'] = array_merge($gateway->config ?? [], $data['config']);
            }

            if (array_key_exists('mark_acceptance_tested', $data)) {
                $data['acceptance_tested_at'] = $data['mark_acceptance_tested']
                    ? ($gateway->acceptance_tested_at ?? now())
                    : null;
                unset($data['mark_acceptance_tested']);
            }

            $gateway->update($data);

            return $gateway->fresh();
        });
    }

    public function toggleGateway(PaymentGateway $gateway): PaymentGateway
    {
        $gateway->update([
            'is_active' => ! $gateway->is_active,
        ]);

        return $gateway->fresh();
    }

    public function reorderGateways(array $identifiers): void
    {
        DB::transaction(function () use ($identifiers) {
            foreach ($identifiers as $index => $identifier) {
                PaymentGateway::query()
                    ->where('uuid', $identifier)
                    ->orWhere('code', $identifier)
                    ->update(['sort_order' => $index + 1]);
            }
        });
    }

    public function serializeAdminGateway(PaymentGateway $gw): array
    {
        $schemas = PaymentGateway::driverSchemas();
        $schema = $schemas[$gw->driver] ?? $schemas['manual'];
        $rawCredentials = $gw->credentials ?? [];

        $secretKeys = collect($schema['credentials'] ?? [])
            ->filter(fn ($f) => ! empty($f['secret']))
            ->pluck('key')
            ->all();

        $maskedCredentials = [];
        foreach ($rawCredentials as $k => $v) {
            $isSecret = in_array($k, $secretKeys, true) || Str::contains($k, ['secret', 'password', 'private', 'token']);
            $maskedCredentials[$k] = ($isSecret && ! empty($v)) ? self::MASKED_SECRET : $v;
        }

        return [
            'uuid'                   => $gw->uuid,
            'code'                   => $gw->code,
            'driver'                 => $gw->driver,
            'name'                   => $gw->name,
            'category'               => $gw->category,
            'description'            => $gw->description,
            'instructions'           => $gw->instructions,
            'icon'                   => $gw->icon,
            'mode'                   => $gw->mode,
            'acceptance_tested_at'   => $gw->acceptance_tested_at?->toIso8601String(),
            'acceptance_pending'     => $gw->acceptancePending(),
            'is_sellable'            => $this->isSellable($gw),
            'is_active'              => (bool) $gw->is_active,
            'is_default'             => (bool) $gw->is_default,
            'requires_online_action' => (bool) $gw->requires_online_action,
            'fee_type'               => $gw->fee_type,
            'fee_amount'             => (float) $gw->fee_amount,
            'min_order_amount'       => $gw->min_order_amount !== null ? (float) $gw->min_order_amount : null,
            'max_order_amount'       => $gw->max_order_amount !== null ? (float) $gw->max_order_amount : null,
            'supported_currencies'   => $gw->supported_currencies ?? ['BDT'],
            'credentials'            => $maskedCredentials,
            'has_credentials'        => ! empty(array_filter($rawCredentials)),
            'config'                 => $gw->config ?? [],
            'settings'               => $gw->settings ?? [],
            'sort_order'             => (int) $gw->sort_order,
            'schema'                 => $schema,
            'webhook_url'            => $gw->requires_online_action
                ? url("/api/v1/payments/webhook/{$gw->code}")
                : null,
            'deleted_at'             => $gw->deleted_at,
            'updated_at'             => $gw->updated_at,
        ];
    }

    private function extractPublicSettings(PaymentGateway $gw): array
    {
        $settings = $gw->settings ?? [];
        if ($gw->category === 'manual') {
            return array_intersect_key($settings, array_flip(['account_name', 'account_number', 'bank_name']));
        }
        if ($gw->code === 'cod') {
            return array_intersect_key($settings, array_flip(['allow_open_box_inspection', 'require_phone']));
        }

        return [];
    }
}
