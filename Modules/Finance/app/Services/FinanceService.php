<?php

namespace Modules\Finance\Services;

use Modules\Finance\Models\CodCollection;
use Modules\Finance\Models\Commission;
use Modules\Finance\Models\VendorPayoutRequest;
use Modules\Finance\Models\VendorSettlement;
use Modules\Orders\Models\Order;
use Modules\Orders\Models\OrderItem;
use Modules\Orders\Models\ReturnRequest;
use Modules\Shipping\Models\Shipment;
use Modules\Vendor\Models\Vendor;
use Modules\Vendor\Models\VendorWalletTransaction;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class FinanceService
{
    // ─── Commission Management ─────────────────────────────────────

    /**
     * Calculate and create a commission record for a delivered order.
     *
     * D3: commission is charged on net merchandise (`subtotal − discount`), never
     * on tax, shipping or the gateway fee. The rate resolves per line in the order
     * product override → category rate → vendor rate → platform default, and the
     * resolved rate/base/source are frozen on the record so later rate changes
     * cannot rewrite history.
     */
    public function calculateCommission(Order $order): ?Commission
    {
        if (!$order->vendor_id) {
            return null; // General products (no vendor commission)
        }

        $vendor = $order->vendor;
        if (!$vendor || $vendor->status !== 'active') {
            return null;
        }

        // Prevent duplicate commission calculation
        if (Commission::where('order_id', $order->id)->where('vendor_id', $vendor->id)->exists()) {
            return null;
        }

        $lines = $this->commissionLines($order, $vendor);
        $base = round(array_sum(array_column($lines, 'base')), 2);
        $commissionAmount = round(array_sum(array_column($lines, 'amount')), 2);

        if ($base <= 0 || $commissionAmount <= 0) {
            return null;
        }

        [$rate, $type, $source] = $this->snapshotCommissionTerms($lines, $base, $commissionAmount);

        return Commission::create([
            'order_id'          => $order->id,
            'vendor_id'         => $vendor->id,
            // Kept for audit: the gross order total, not the base.
            'order_total'       => (float) $order->total,
            'commission_base'   => $base,
            'commission_rate'   => $rate,
            'commission_type'   => $type,
            'commission_source' => $source,
            'commission_amount' => $commissionAmount,
            'net_earning'       => round(max(0, $base - $commissionAmount), 2),
            'status'            => 'pending',
        ]);
    }

    /**
     * Build the per-line commission base and amount.
     *
     * The order is already split per vendor by checkout, so every line belongs to
     * the same vendor. The order discount is allocated across lines in integer
     * cents (remainder on the last line) so the bases sum to `subtotal − discount`.
     *
     * Percentage rates apply per line. A fixed vendor fee is an order-level charge,
     * so it is applied once (on the first line that resolves it) rather than once
     * per line.
     *
     * @return array<int, array{base: float, rate: float, type: string, source: string, amount: float}>
     */
    private function commissionLines(Order $order, Vendor $vendor): array
    {
        $items = $order->items()->with('product.category')->get();

        if ($items->isEmpty()) {
            $base = round(max(0, (float) $order->subtotal - (float) $order->discount_amount), 2);

            return $this->applyCommissionAmounts([[
                'base'   => $base,
                'amount' => 0.0,
                ...$this->resolveCommissionTerms(null, $vendor),
            ]]);
        }

        $itemsSubtotalCents = (int) round((float) $items->sum('subtotal') * 100);
        $discountCents = (int) round(min(
            (float) $order->discount_amount,
            (float) $items->sum('subtotal')
        ) * 100);

        $lines = [];
        $allocatedDiscountCents = 0;
        $lastIndex = $items->count() - 1;

        foreach ($items as $index => $item) {
            $lineCents = (int) round((float) $item->subtotal * 100);
            $lineDiscountCents = $index === $lastIndex
                ? $discountCents - $allocatedDiscountCents
                : ($itemsSubtotalCents > 0
                    ? intdiv($discountCents * $lineCents, $itemsSubtotalCents)
                    : 0);

            $allocatedDiscountCents += $lineDiscountCents;
            $base = round(max(0, $lineCents - $lineDiscountCents) / 100, 2);
            $terms = $this->resolveCommissionTerms($item, $vendor);

            $lines[] = [
                'base'   => $base,
                'amount' => 0.0,
                ...$terms,
            ];
        }

        return $this->applyCommissionAmounts($lines);
    }

    /**
     * Turn bases plus resolved terms into per-line amounts.
     *
     * Percentage terms are charged on their own line base. Fixed terms are charged
     * once against the whole net-merchandise base, even when several lines resolve
     * to the same fixed rate, so a flat vendor fee is not multiplied by line count.
     *
     * @param array<int, array{base: float, rate: float, type: string, source: string, amount: float}> $lines
     * @return array<int, array{base: float, rate: float, type: string, source: string, amount: float}>
     */
    private function applyCommissionAmounts(array $lines): array
    {
        $totalBase = round(array_sum(array_column($lines, 'base')), 2);
        $appliedFixed = [];

        foreach ($lines as &$line) {
            if (($line['type'] ?? 'percentage') === 'fixed') {
                $key = $line['source'] . ':' . round((float) $line['rate'], 4);
                if (isset($appliedFixed[$key])) {
                    $line['amount'] = 0.0;
                    continue;
                }

                $appliedFixed[$key] = true;
                $line['amount'] = Commission::calculate($totalBase, (float) $line['rate'], 'fixed');
                continue;
            }

            $line['amount'] = Commission::calculate((float) $line['base'], (float) $line['rate'], 'percentage');
        }
        unset($line);

        return $lines;
    }

    /**
     * @return array{rate: float, type: string, source: string}
     */
    private function resolveCommissionTerms(?OrderItem $item, Vendor $vendor): array
    {
        // A product-level override is not modelled yet; when the column lands this
        // branch starts working without touching the resolution order.
        $productRate = $item && $item->product ? (float) ($item->product->commission_rate ?? 0) : 0.0;
        if ($productRate > 0) {
            return ['rate' => $productRate, 'type' => 'percentage', 'source' => 'product'];
        }

        $categoryRate = $item && $item->product?->category
            ? (float) $item->product->category->commission_rate
            : 0.0;
        if ($categoryRate > 0) {
            return ['rate' => $categoryRate, 'type' => 'percentage', 'source' => 'category'];
        }

        $vendorRate = (float) $vendor->commission_rate;
        if ($vendorRate > 0) {
            return [
                'rate'   => $vendorRate,
                'type'   => $vendor->commission_type ?: 'percentage',
                'source' => 'vendor',
            ];
        }

        return [
            'rate'   => (float) config('ecommerce.vendor.default_commission_rate', 10),
            'type'   => (string) config('ecommerce.vendor.default_commission_type', 'percentage'),
            'source' => 'platform',
        ];
    }

    /**
     * Pick the terms to freeze on the record. A single resolution across all lines
     * is stored verbatim; mixed rates are stored as the effective percentage plus
     * a `mixed` source so the amount remains explainable.
     *
     * @param array<int, array{base: float, rate: float, type: string, source: string, amount: float}> $lines
     * @return array{0: float, 1: string, 2: string}
     */
    private function snapshotCommissionTerms(array $lines, float $base, float $amount): array
    {
        $first = $lines[0] ?? ['rate' => 0.0, 'type' => 'percentage', 'source' => 'platform'];
        $uniform = true;

        foreach ($lines as $line) {
            if (round((float) $line['rate'], 4) !== round((float) $first['rate'], 4)
                || $line['type'] !== $first['type']
                || $line['source'] !== $first['source']) {
                $uniform = false;
                break;
            }
        }

        if ($uniform) {
            return [(float) $first['rate'], (string) $first['type'], (string) $first['source']];
        }

        return [
            $base > 0 ? round($amount / $base * 100, 2) : 0.0,
            'percentage',
            'mixed',
        ];
    }

    /**
     * Approve a commission and credit the vendor's net merchandise earnings
     * (`commission_base − commission_amount`) to their wallet.
     */
    public function approveCommission(Commission $commission): Commission
    {
        if ($commission->status !== 'pending') {
            abort(400, 'Commission has already been ' . $commission->status . '.');
        }

        return DB::transaction(function () use ($commission) {
            $lockedCommission = Commission::whereKey($commission->id)->lockForUpdate()->firstOrFail();

            if ($lockedCommission->status !== 'pending') {
                abort(400, 'Commission has already been ' . $lockedCommission->status . '.');
            }

            $vendor = Vendor::whereKey($lockedCommission->vendor_id)->lockForUpdate()->firstOrFail();

            // T6: the vendor earns the net merchandise base minus commission. Legacy
            // rows without a base fall back to the gross total they were written with.
            $base = (float) $lockedCommission->commission_base;
            if ($base <= 0) {
                $base = (float) $lockedCommission->order_total;
            }
            $netEarning = round(max(0, $base - (float) $lockedCommission->commission_amount), 2);

            $lockedCommission->update([
                'status'          => 'approved',
                'commission_base' => $base,
                'net_earning'     => $netEarning,
                'approved_at'     => now(),
            ]);

            $before = (float) $vendor->wallet_balance;
            $after  = round($before + $netEarning, 2);

            VendorWalletTransaction::create([
                'vendor_id'      => $vendor->id,
                'type'           => 'commission',
                'amount'         => $netEarning,
                'balance_before' => $before,
                'balance_after'  => $after,
                'description'    => "Order #{$lockedCommission->order->order_number} earnings (Fee: {$lockedCommission->commission_amount})",
                'reference_type' => 'order',
                'reference_id'   => $lockedCommission->order_id,
                'status'         => 'completed',
            ]);

            $vendor->increment('wallet_balance', $netEarning);
            $vendor->increment('total_earned', $netEarning);

            Log::info('Commission approved', [
                'commission_id'     => $lockedCommission->id,
                'vendor_id'         => $vendor->id,
                'commission_amount' => $lockedCommission->commission_amount,
                'vendor_net_credit' => $netEarning,
            ]);

            $this->audit('commission.approved', $lockedCommission, ['status' => 'pending'], [
                'status'       => 'approved',
                'net_earning'  => $netEarning,
                'wallet_after' => $after,
            ]);

            return $lockedCommission->fresh();
        });
    }

    // ─── COD Collection & Financial Reversals (Phase 4) ───────────

    /**
     * Record a Cash-on-Delivery collection ledger entry when a COD order is delivered.
     */
    public function recordCodDelivery(Order $order, ?Shipment $shipment = null): ?CodCollection
    {
        if ($order->payment_method !== 'cod') {
            return null;
        }

        return DB::transaction(function () use ($order, $shipment) {
            $shipment ??= $order->shipments()->latest('id')->first();
            $expected = (float) ($order->total_amount ?? 0);

            return CodCollection::firstOrCreate(
                ['order_id' => $order->id],
                [
                    'vendor_id'             => $order->vendor_id,
                    'shipment_id'           => $shipment?->id,
                    'courier_id'            => $shipment?->courier_id,
                    'expected_amount'       => $expected,
                    'collected_amount'      => $expected,
                    'courier_fee'           => 0,
                    'net_remittable_amount' => $expected,
                    'settlement_status'     => CodCollection::STATUS_COLLECTED_BY_COURIER,
                    'collected_at'          => $order->delivered_at ?? now(),
                ]
            );
        }, 3);
    }

    /**
     * Mark courier COD cash as remitted to the platform.
     */
    public function remitCodToPlatform(CodCollection $cod, array $data = []): CodCollection
    {
        return DB::transaction(function () use ($cod, $data) {
            $locked = CodCollection::whereKey($cod->id)->lockForUpdate()->firstOrFail();

            $collected = isset($data['collected_amount'])
                ? (float) $data['collected_amount']
                : (float) $locked->collected_amount;
            $courierFee = isset($data['courier_fee'])
                ? max(0, (float) $data['courier_fee'])
                : (float) $locked->courier_fee;
            $net = round(max(0, $collected - $courierFee), 2);
            $previousStatus = $locked->settlement_status;

            $locked->update([
                'collected_amount'      => $collected,
                'courier_fee'           => $courierFee,
                'net_remittable_amount' => $net,
                'settlement_status'     => CodCollection::STATUS_REMITTED_TO_PLATFORM,
                'courier_remitted_at'   => now(),
                'reference_code'        => $data['reference_code'] ?? $locked->reference_code,
                'notes'                 => $data['notes'] ?? $locked->notes,
            ]);

            $this->audit('cod.remitted', $locked, ['settlement_status' => $previousStatus], [
                'settlement_status'     => CodCollection::STATUS_REMITTED_TO_PLATFORM,
                'net_remittable_amount' => $net,
                'reference_code'        => $locked->reference_code,
            ]);

            return $locked->fresh(['order', 'vendor', 'courier']);
        }, 3);
    }

    /**
     * Settle a remitted COD collection to the vendor (and approve pending commission if present).
     */
    public function settleCodToVendor(CodCollection $cod): CodCollection
    {
        return DB::transaction(function () use ($cod) {
            $locked = CodCollection::whereKey($cod->id)->lockForUpdate()->firstOrFail();

            $commission = Commission::where('order_id', $locked->order_id)->first();
            if ($commission && $commission->status === 'pending') {
                $this->approveCommission($commission);
            }

            $locked->update([
                'courier_remitted_at' => $locked->courier_remitted_at ?? now(),
                'vendor_settled_at'   => now(),
                'settlement_status'   => CodCollection::STATUS_SETTLED_TO_VENDOR,
            ]);

            $this->audit('cod.settled', $locked, [], [
                'settlement_status' => CodCollection::STATUS_SETTLED_TO_VENDOR,
                'vendor_id'         => $locked->vendor_id,
            ]);

            return $locked->fresh(['order', 'vendor', 'courier']);
        }, 3);
    }

    public function getCodCollections(array $filters = [])
    {
        return CodCollection::with(['order:id,uuid,order_number,total_amount,status', 'vendor:id,uuid,shop_name', 'courier:id,uuid,name,display_name'])
            ->when(! empty($filters['settlement_status']), fn ($q) => $q->where('settlement_status', $filters['settlement_status']))
            ->when(! empty($filters['vendor_id']), fn ($q) => $q->where('vendor_id', $filters['vendor_id']))
            ->when(! empty($filters['search']), function ($q) use ($filters) {
                $term = trim((string) $filters['search']);
                $q->where(function ($sub) use ($term) {
                    $sub->where('reference_code', 'like', "{$term}%")
                        ->orWhereHas('order', fn ($oq) => $oq->where('order_number', 'like', "{$term}%"));
                });
            })
            ->latest('id')
            ->paginate(min(max((int) ($filters['per_page'] ?? 20), 1), 100));
    }

    /**
     * Reverse or claw back platform commission & vendor wallet balance after a verified return/refund.
     */
    public function reverseCommissionForReturn(
        Order $order,
        float $refundAmount,
        ?ReturnRequest $rma = null,
        ?string $reason = null,
        ?float $commissionBaseRefund = null
    ): ?Commission {
        return DB::transaction(function () use ($order, $refundAmount, $rma, $reason, $commissionBaseRefund) {
            // Adjust COD collection ledger if one exists. This is a cash figure, so
            // it stays on the full refund (tax and shipping included).
            $cod = CodCollection::where('order_id', $order->id)->lockForUpdate()->first();
            if ($cod) {
                $cod->update([
                    'net_remittable_amount' => round(max(0, (float) $cod->net_remittable_amount - $refundAmount), 2),
                    'settlement_status'     => CodCollection::STATUS_REFUND_ADJUSTED,
                    'notes'                 => trim(($cod->notes ? $cod->notes . ' | ' : '') . "Adjusted by ৳{$refundAmount} for RMA " . ($rma?->rma_number ?? $order->order_number)),
                ]);
            }

            $commission = Commission::where('order_id', $order->id)->lockForUpdate()->first();
            if (! $commission) {
                return null;
            }

            // Commission is charged on net merchandise (D3), so the clawback is
            // measured on net merchandise too. The gross refund still drives the COD
            // ledger; the caller passes the net-merchandise portion separately.
            $commissionBase = (float) ($commission->commission_base ?? 0);
            if ($commissionBase <= 0) {
                $commissionBase = (float) ($commission->order_total ?: $order->total_amount);
            }
            $commissionBase = max(0.01, $commissionBase);

            $clawbackValue = $commissionBaseRefund ?? $refundAmount;
            $ratio = min(1.0, max(0.0, $clawbackValue / $commissionBase));
            $commissionClawback = round((float) $commission->commission_amount * $ratio, 2);
            $vendorNetClawback = round(max(0, $clawbackValue - $commissionClawback), 2);
            $note = $reason ?: ($rma ? "RMA #{$rma->rma_number} refund adjustment" : "Order #{$order->order_number} refund adjustment");

            if ($commission->status === 'pending') {
                if ($ratio >= 0.999) {
                    $commission->update([
                        'status'            => 'cancelled',
                        'commission_base'   => 0,
                        'commission_amount' => 0,
                        'net_earning'       => 0,
                        'reversed_amount'   => round((float) $commission->reversed_amount + (float) $commission->commission_amount, 2),
                        'reversed_at'       => now(),
                        'return_request_id' => $rma?->id ?? $commission->return_request_id,
                        'reversal_notes'    => $note,
                    ]);
                } else {
                    // Shrink the base alongside the amount so successive partial
                    // returns keep a correct ratio instead of under-clawing.
                    $newBase = round(max(0, $commissionBase - $clawbackValue), 2);
                    $newAmount = round(max(0, (float) $commission->commission_amount - $commissionClawback), 2);

                    $commission->update([
                        'commission_base'   => $newBase,
                        'commission_amount' => $newAmount,
                        'net_earning'       => round(max(0, $newBase - $newAmount), 2),
                        'reversed_amount'   => round((float) $commission->reversed_amount + $commissionClawback, 2),
                        'reversed_at'       => now(),
                        'return_request_id' => $rma?->id ?? $commission->return_request_id,
                        'reversal_notes'    => $note,
                    ]);
                }

                return $commission->fresh();
            }

            if ($commission->status === 'approved' && ($vendorNetClawback > 0 || $commissionClawback > 0)) {
                if ($vendorNetClawback > 0) {
                    $vendor = Vendor::whereKey($commission->vendor_id)->lockForUpdate()->first();
                    if ($vendor) {
                        $before = (float) $vendor->wallet_balance;
                        $after = round($before - $vendorNetClawback, 2);

                        VendorWalletTransaction::create([
                            'vendor_id'      => $vendor->id,
                            'type'           => 'refund',
                            'amount'         => -$vendorNetClawback,
                            'balance_before' => $before,
                            'balance_after'  => $after,
                            'description'    => "Clawback for {$note}",
                            'reference_type' => $rma ? 'return_request' : 'order',
                            'reference_id'   => $rma?->id ?? $order->id,
                            'status'         => 'completed',
                        ]);

                        $vendor->update([
                            'wallet_balance' => $after,
                            'total_earned'   => round(max(0, (float) $vendor->total_earned - $vendorNetClawback), 2),
                        ]);
                    }
                }

                $newBase = round(max(0, $commissionBase - $clawbackValue), 2);
                $newAmount = round(max(0, (float) $commission->commission_amount - $commissionClawback), 2);

                $commission->update([
                    'commission_base'   => $newBase,
                    'commission_amount' => $newAmount,
                    'net_earning'       => round(max(0, $newBase - $newAmount), 2),
                    'reversed_amount'   => round((float) $commission->reversed_amount + $commissionClawback, 2),
                    'reversed_at'       => now(),
                    'return_request_id' => $rma?->id ?? $commission->return_request_id,
                    'reversal_notes'    => $note,
                    ...($ratio >= 0.999 ? ['status' => 'cancelled'] : []),
                ]);
            }

            return $commission->fresh();
        }, 3);
    }

    /**
     * Get commissions for a vendor.
     */
    public function getVendorCommissions(int $vendorId, array $filters = [])
    {
        $query = Commission::with('order')
            ->where('vendor_id', $vendorId);

        if (!empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        return $query->latest()->paginate($filters['per_page'] ?? 20);
    }

    /**
     * Get all commissions (admin view).
     */
    public function getAllCommissions(array $filters = [])
    {
        $query = Commission::with(['vendor:id,shop_name', 'order']);

        if (!empty($filters['vendor_id'])) {
            $query->where('vendor_id', $filters['vendor_id']);
        }
        if (!empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        return $query->latest()->paginate($filters['per_page'] ?? 20);
    }

    // ─── Payout Management ─────────────────────────────────────────

    /**
     * Vendor requests a payout (row-locked to prevent concurrent wallet overdraft).
     */
    public function requestPayout(Vendor $vendor, float $amount, array $data = []): VendorPayoutRequest
    {
        if ($amount < 100) {
            abort(400, 'Minimum payout amount is 100.');
        }

        return DB::transaction(function () use ($vendor, $amount, $data) {
            $lockedVendor = Vendor::whereKey($vendor->id)->lockForUpdate()->firstOrFail();

            if ((float) $lockedVendor->wallet_balance < $amount) {
                abort(400, 'Insufficient wallet balance.');
            }

            $before = (float) $lockedVendor->wallet_balance;
            $after  = round($before - $amount, 2);

            $payout = VendorPayoutRequest::create([
                'vendor_id'       => $lockedVendor->id,
                'amount'          => $amount,
                'balance_before'  => $before,
                'balance_after'   => $after,
                'payment_method'  => $data['payment_method'] ?? null,
                'payment_details' => $data['payment_details'] ?? null,
                'notes'           => $data['notes'] ?? null,
                'status'          => 'pending',
            ]);

            // Hold the amount in wallet (reduce available balance)
            $lockedVendor->decrement('wallet_balance', $amount);

            VendorWalletTransaction::create([
                'vendor_id'       => $lockedVendor->id,
                'type'            => 'payout',
                'amount'          => -$amount,
                'balance_before'  => $before,
                'balance_after'   => $after,
                'description'     => "Payout request #{$payout->id}",
                'reference_type'  => 'payout',
                'reference_id'    => $payout->id,
                'status'          => 'pending',
            ]);

            return $payout;
        });
    }

    /**
     * Admin approves a payout request.
     */
    public function approvePayout(VendorPayoutRequest $payout, User $admin): VendorPayoutRequest
    {
        return DB::transaction(function () use ($payout, $admin) {
            $lockedPayout = VendorPayoutRequest::whereKey($payout->id)->lockForUpdate()->firstOrFail();

            if ($lockedPayout->status !== 'pending') {
                abort(400, 'Only pending payout requests can be approved.');
            }

            $lockedPayout->update([
                'status'      => 'approved',
                'approved_by' => $admin->id,
                'approved_at' => now(),
            ]);

            $lockedPayout->vendor()->increment('total_withdrawn', $lockedPayout->amount);

            $this->audit('payout.approved', $lockedPayout, ['status' => 'pending'], [
                'status' => 'approved',
                'amount' => (float) $lockedPayout->amount,
            ], $admin->id);

            Log::info('Payout approved', [
                'payout_id' => $lockedPayout->id,
                'vendor_id' => $lockedPayout->vendor_id,
                'amount'    => $lockedPayout->amount,
            ]);

            return $lockedPayout->fresh();
        });
    }

    /**
     * Admin rejects a payout request (refund to wallet).
     */
    public function rejectPayout(VendorPayoutRequest $payout, User $admin, string $reason): VendorPayoutRequest
    {
        return DB::transaction(function () use ($payout, $admin, $reason) {
            $lockedPayout = VendorPayoutRequest::whereKey($payout->id)->lockForUpdate()->firstOrFail();

            if (!in_array($lockedPayout->status, ['pending', 'approved'], true)) {
                abort(400, 'This payout request can no longer be rejected.');
            }

            $vendor = Vendor::whereKey($lockedPayout->vendor_id)->lockForUpdate()->firstOrFail();
            $before = (float) $vendor->wallet_balance;
            $after  = round($before + (float) $lockedPayout->amount, 2);

            $vendor->increment('wallet_balance', $lockedPayout->amount);
            if ($lockedPayout->status === 'approved') {
                $vendor->decrement('total_withdrawn', $lockedPayout->amount);
            }

            VendorWalletTransaction::create([
                'vendor_id'       => $vendor->id,
                'type'            => 'adjustment',
                'amount'          => $lockedPayout->amount,
                'balance_before'  => $before,
                'balance_after'   => $after,
                'description'     => "Payout #{$lockedPayout->id} rejected: {$reason}",
                'reference_type'  => 'payout',
                'reference_id'    => $lockedPayout->id,
                'status'          => 'completed',
            ]);

            $previous = $lockedPayout->status;

            $lockedPayout->update([
                'status'       => 'rejected',
                'approved_by'  => $admin->id,
                'approved_at'  => now(),
                'admin_notes'  => $reason,
            ]);

            $this->audit('payout.rejected', $lockedPayout, ['status' => $previous], [
                'status'      => 'rejected',
                'admin_notes' => $reason,
                'refunded'    => (float) $lockedPayout->amount,
            ], $admin->id);

            return $lockedPayout->fresh();
        });
    }

    /**
     * Mark payout as completed (disbursed).
     */
    public function completePayout(VendorPayoutRequest $payout): VendorPayoutRequest
    {
        return DB::transaction(function () use ($payout) {
            $lockedPayout = VendorPayoutRequest::whereKey($payout->id)->lockForUpdate()->firstOrFail();

            if ($lockedPayout->status !== 'approved') {
                abort(400, 'Only approved payout requests can be marked as completed.');
            }

            $lockedPayout->update([
                'status'       => 'completed',
                'completed_at' => now(),
            ]);

            VendorWalletTransaction::where('reference_type', 'payout')
                ->where('reference_id', $lockedPayout->id)
                ->update(['status' => 'completed']);

            $this->audit('payout.completed', $lockedPayout, ['status' => 'approved'], [
                'status' => 'completed',
                'amount' => (float) $lockedPayout->amount,
            ]);

            return $lockedPayout->fresh();
        });
    }

    /**
     * Get payout requests for a vendor.
     */
    public function getVendorPayouts(int $vendorId, array $filters = [])
    {
        $query = VendorPayoutRequest::where('vendor_id', $vendorId);

        if (!empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        return $query->latest()->paginate($filters['per_page'] ?? 20);
    }

    /**
     * Get all payout requests (admin view).
     */
    public function getAllPayouts(array $filters = [])
    {
        $query = VendorPayoutRequest::with('vendor:id,uuid,shop_name,email,commission_rate,wallet_balance');

        if (!empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (!empty($filters['vendor_id'])) {
            $query->where('vendor_id', $filters['vendor_id']);
        }
        if (!empty($filters['date_from'])) {
            $query->whereDate('created_at', '>=', $filters['date_from']);
        }
        if (!empty($filters['date_to'])) {
            $query->whereDate('created_at', '<=', $filters['date_to']);
        }

        return $query->latest()->paginate($filters['per_page'] ?? 20);
    }

    // ─── Settlement Reports ────────────────────────────────────────

    /**
     * Generate a settlement report for a vendor for a given period.
     */
    public function generateSettlement(Vendor $vendor, string $startDate, string $endDate): VendorSettlement
    {
        $orders = Order::where('vendor_id', $vendor->id)
            ->where('status', 'delivered')
            ->whereBetween('delivered_at', [$startDate, $endDate . ' 23:59:59'])
            ->get();

        // D3: sales for commission/settlement purposes is net merchandise, not the
        // tax-, shipping- and fee-inclusive order total.
        $totalSales = round($orders->sum(
            fn (Order $order) => max(0, (float) $order->subtotal - (float) $order->discount_amount)
        ), 2);

        $commissions = Commission::where('vendor_id', $vendor->id)
            ->whereBetween('created_at', [$startDate, $endDate . ' 23:59:59'])
            ->where('status', 'approved')
            ->get();

        $totalCommission = $commissions->sum('commission_amount');

        $payouts = VendorPayoutRequest::where('vendor_id', $vendor->id)
            ->where('status', 'completed')
            ->whereBetween('completed_at', [$startDate, $endDate . ' 23:59:59'])
            ->get();

        $totalPaid = $payouts->sum('amount');

        $settlement = VendorSettlement::create([
            'vendor_id'       => $vendor->id,
            'period_label'    => date('F Y', strtotime($startDate)),
            'period_start'    => $startDate,
            'period_end'      => $endDate,
            'total_sales'     => $totalSales,
            'total_commission' => $totalCommission,
            'net_earnings'    => $totalSales - $totalCommission,
            'total_paid'      => $totalPaid,
            'balance_carried' => ($totalSales - $totalCommission) - $totalPaid,
            'status'          => 'draft',
        ]);

        $this->audit('settlement.generated', $settlement, [], [
            'period_start' => $startDate,
            'period_end'   => $endDate,
            'net_earnings' => (float) $settlement->net_earnings,
        ]);

        return $settlement;
    }

    /**
     * Finalize a settlement report.
     */
    public function finalizeSettlement(VendorSettlement $settlement): VendorSettlement
    {
        $settlement->update([
            'status'       => 'finalized',
            'finalized_at' => now(),
        ]);

        $this->audit('settlement.finalized', $settlement, ['status' => 'draft'], ['status' => 'finalized']);

        return $settlement->fresh();
    }

    /**
     * One audit row per money action, with the actor the request belongs to.
     */
    private function audit(string $action, \Illuminate\Database\Eloquent\Model $subject, array $old, array $new, ?int $actorId = null): void
    {
        app(\Modules\Core\Services\ActivityLogger::class)->log('finance', $action, $subject, $old, $new, $actorId);
    }

    /**
     * Get settlements for a vendor.
     */
    public function getVendorSettlements(int $vendorId)
    {
        return VendorSettlement::where('vendor_id', $vendorId)
            ->latest('period_end')
            ->paginate(20);
    }

    /**
     * Get wallet transaction history for a vendor.
     */
    public function getWalletTransactions(int $vendorId, array $filters = [])
    {
        $query = VendorWalletTransaction::where('vendor_id', $vendorId);

        if (!empty($filters['type'])) {
            $query->where('type', $filters['type']);
        }

        return $query->latest()->paginate($filters['per_page'] ?? 20);
    }

    /**
     * Get vendor wallet summary.
     */
    public function getWalletSummary(Vendor $vendor): array
    {
        return [
            'balance'         => (float) $vendor->wallet_balance,
            'total_earned'    => (float) $vendor->total_earned,
            'total_withdrawn' => (float) $vendor->total_withdrawn,
            'pending_payouts' => (float) VendorPayoutRequest::where('vendor_id', $vendor->id)
                ->where('status', 'pending')->sum('amount'),
            'available'       => max(0, (float) $vendor->wallet_balance),
        ];
    }
}
