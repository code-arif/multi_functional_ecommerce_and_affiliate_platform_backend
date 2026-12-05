<?php

namespace Modules\Finance\Http\Controllers;

use Modules\Finance\Services\FinanceService;
use Modules\Finance\Models\CodCollection;
use Modules\Finance\Models\Commission;
use Modules\Finance\Models\VendorPayoutRequest;
use Modules\Finance\Models\VendorSettlement;
use Modules\Finance\Models\PaymentReconciliationMismatch;
use Modules\Finance\Models\PaymentReconciliationRun;
use Modules\Finance\Http\Resources\CommissionResource;
use Modules\Finance\Http\Resources\PayoutResource;
use Modules\Finance\Http\Resources\SettlementResource;
use Modules\Core\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminFinanceController
{
    use ApiResponse;

    public function __construct(private FinanceService $financeService) {}

    // ─── Commissions ──────────────────────────────────────────────

    public function commissions(Request $request): JsonResponse
    {
        $filters = $request->only(['vendor_uuid', 'status', 'per_page']);
        if (!empty($filters['vendor_uuid'])) {
            $filters['vendor_id'] = \Modules\Vendor\Models\Vendor::findByUuid($filters['vendor_uuid'])?->id;
        }
        unset($filters['vendor_uuid']);

        $commissions = $this->financeService->getAllCommissions($filters);
        return $this->paginatedResponse(CommissionResource::collection($commissions));
    }

    public function approveCommission(Commission $commission): JsonResponse
    {
        $commission = $this->financeService->approveCommission($commission);
        return $this->successResponse(new CommissionResource($commission), 'Commission approved.');
    }

    // ─── Payouts ──────────────────────────────────────────────────

    public function payouts(Request $request): JsonResponse
    {
        $filters = $request->only(['vendor_uuid', 'status', 'date_from', 'date_to', 'per_page']);
        if (!empty($filters['vendor_uuid'])) {
            $filters['vendor_id'] = \Modules\Vendor\Models\Vendor::findByUuid($filters['vendor_uuid'])?->id;
        }
        unset($filters['vendor_uuid']);

        $payouts = $this->financeService->getAllPayouts($filters);
        return $this->paginatedResponse(PayoutResource::collection($payouts));
    }

    public function payoutSummary(): JsonResponse
    {
        $totals = \Modules\Vendor\Models\Vendor::selectRaw("
                COALESCE(SUM(total_earned), 0) as total_earned,
                COALESCE(SUM(total_withdrawn), 0) as total_withdrawn,
                COALESCE(SUM(wallet_balance), 0) as pending_balance,
                SUM(CASE WHEN wallet_balance > 0 THEN 1 ELSE 0 END) as vendors_due
            ")
            ->first();

        $pendingRequests = VendorPayoutRequest::where('status', 'pending')->count();
        $completedPayouts = (float) VendorPayoutRequest::where('status', 'completed')->sum('amount');

        return $this->successResponse([
            'total_earned'          => (float) ($totals->total_earned ?? 0),
            'total_withdrawn'       => (float) ($totals->total_withdrawn ?? 0),
            'pending_balance'       => (float) ($totals->pending_balance ?? 0),
            'vendors_due'           => (int) ($totals->vendors_due ?? 0),
            'pending_requests'      => $pendingRequests,
            'completed_payouts_sum' => $completedPayouts,
        ]);
    }

    public function approvePayout(VendorPayoutRequest $payout, Request $request): JsonResponse
    {
        $payout = $this->financeService->approvePayout($payout, $request->user());
        return $this->successResponse(new PayoutResource($payout), 'Payout approved.');
    }

    public function rejectPayout(VendorPayoutRequest $payout, Request $request): JsonResponse
    {
        $validated = $request->validate(['reason' => 'required|string|max:500']);
        $payout = $this->financeService->rejectPayout($payout, $request->user(), $validated['reason']);
        return $this->successResponse(new PayoutResource($payout), 'Payout rejected.');
    }

    public function completePayout(VendorPayoutRequest $payout): JsonResponse
    {
        $payout = $this->financeService->completePayout($payout);
        return $this->successResponse(new PayoutResource($payout), 'Payout completed.');
    }

    // ─── Settlements ──────────────────────────────────────────────

    public function generateSettlement(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'vendor_uuid' => 'required|exists:vendors,uuid',
            'start_date' => 'required|date',
            'end_date'   => 'required|date|after_or_equal:start_date',
        ]);

        $vendor = \Modules\Vendor\Models\Vendor::findByUuidOrFail($validated['vendor_uuid']);
        $settlement = $this->financeService->generateSettlement($vendor, $validated['start_date'], $validated['end_date']);

        return $this->createdResponse(new SettlementResource($settlement), 'Settlement generated.');
    }

    public function finalizeSettlement(VendorSettlement $settlement): JsonResponse
    {
        $settlement = $this->financeService->finalizeSettlement($settlement);
        return $this->successResponse(new SettlementResource($settlement), 'Settlement finalized.');
    }

    public function settlements(Request $request): JsonResponse
    {
        $query = VendorSettlement::with('vendor:id,shop_name');
        if ($request->vendor_uuid) {
            $query->where('vendor_id', \Modules\Vendor\Models\Vendor::findByUuid($request->vendor_uuid)?->id);
        }

        return $this->paginatedResponse(SettlementResource::collection($query->latest()->paginate(20)));
    }

    // ─── COD Remittance & Settlement ──────────────────────────────

    public function codCollections(Request $request): JsonResponse
    {
        $vendorId = $request->vendor_uuid
            ? \Modules\Vendor\Models\Vendor::findByUuid($request->vendor_uuid)?->id
            : null;

        $collections = $this->financeService->getCodCollections([
            'settlement_status' => $request->settlement_status,
            'vendor_id'         => $vendorId,
            'search'            => $request->search,
            'per_page'          => $request->per_page ?? 20,
        ]);

        return $this->paginatedResponse($collections, 'COD collections retrieved.');
    }

    public function remitCod(Request $request, CodCollection $codCollection): JsonResponse
    {
        $validated = $request->validate([
            'collected_amount' => 'nullable|numeric|min:0',
            'courier_fee'      => 'nullable|numeric|min:0',
            'reference_code'   => 'nullable|string|max:100',
            'notes'            => 'nullable|string|max:1000',
        ]);

        $updated = $this->financeService->remitCodToPlatform($codCollection, $validated);

        return $this->successResponse($updated, 'COD remittance marked received by platform.');
    }

    public function settleCod(CodCollection $codCollection): JsonResponse
    {
        $updated = $this->financeService->settleCodToVendor($codCollection);

        return $this->successResponse($updated, 'COD collection settled to vendor.');
    }

    // ─── Settlement reconciliation (T9) ───────────────────────────

    public function reconciliationRuns(Request $request): JsonResponse
    {
        $runs = PaymentReconciliationRun::query()
            ->when($request->query('provider'), fn ($query, $provider) => $query->where('provider', $provider))
            ->when($request->query('status'), fn ($query, $status) => $query->where('status', $status))
            ->when($request->query('date'), fn ($query, $date) => $query->whereDate('settled_on', $date))
            ->latest('id')
            ->paginate((int) $request->query('per_page', 20));

        return $this->paginatedResponse($runs, 'Reconciliation runs retrieved.');
    }

    public function reconciliationRun(PaymentReconciliationRun $run): JsonResponse
    {
        return $this->successResponse(
            $run->load('mismatches'),
            'Reconciliation run retrieved.'
        );
    }

    /**
     * The console's work queue: every disagreement still waiting for finance.
     */
    public function reconciliationMismatches(Request $request): JsonResponse
    {
        $state = $request->query('state', 'open');

        $mismatches = PaymentReconciliationMismatch::query()
            ->with(['run:id,uuid,provider,settled_on,status', 'payment:id,uuid,order_id,transaction_id,amount,currency,payment_status'])
            ->when($request->query('type'), fn ($query, $type) => $query->where('type', $type))
            ->when($request->query('provider'), fn ($query, $provider) => $query->whereHas('run', fn ($run) => $run->where('provider', $provider)))
            ->when($request->query('run'), fn ($query, $uuid) => $query->whereHas('run', fn ($run) => $run->where('uuid', $uuid)))
            ->when($state === 'open', fn ($query) => $query->whereNull('resolved_at'))
            ->when($state === 'resolved', fn ($query) => $query->whereNotNull('resolved_at'))
            ->latest('id')
            ->paginate((int) $request->query('per_page', 20));

        return $this->paginatedResponse($mismatches, 'Reconciliation mismatches retrieved.');
    }

    public function resolveReconciliationMismatch(Request $request, PaymentReconciliationMismatch $mismatch): JsonResponse
    {
        $validated = $request->validate([
            'note' => 'nullable|string|max:1000',
        ]);

        if ($mismatch->resolved_at !== null) {
            return $this->errorResponse('This mismatch is already resolved.', null, 422);
        }

        $mismatch->update([
            'resolved_at'     => now(),
            'resolved_by'     => $request->user()?->id,
            'resolution_note' => $validated['note'] ?? null,
        ]);

        return $this->successResponse($mismatch->fresh(), 'Mismatch marked resolved.');
    }
}
