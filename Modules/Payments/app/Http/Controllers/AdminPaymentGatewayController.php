<?php

namespace Modules\Payments\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Traits\ApiResponse;
use Modules\Payments\Models\PaymentGateway;
use Modules\Payments\Models\Transaction;
use Modules\Payments\Services\PaymentGatewayService;

class AdminPaymentGatewayController
{
    use ApiResponse;

    public function __construct(private PaymentGatewayService $gatewayService) {}

    /**
     * GET /api/v1/admin/payments/gateways
     */
    public function index(): JsonResponse
    {
        return $this->successResponse($this->gatewayService->listForAdmin());
    }

    /**
     * GET /api/v1/admin/payments/gateways/trashed
     */
    public function trashed(): JsonResponse
    {
        return $this->successResponse($this->gatewayService->listTrashedForAdmin());
    }

    /**
     * POST /api/v1/admin/payments/gateways
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'code'                   => 'required|string|max:50|alpha_dash|unique:payment_gateways,code',
            'driver'                 => 'nullable|string|in:cod,stripe,sslcommerz,bkash,nagad,manual',
            'name'                   => 'required|string|max:120',
            'category'               => 'nullable|string|in:cod,online,manual',
            'description'            => 'nullable|string|max:500',
            'instructions'           => 'nullable|string|max:2000',
            'icon'                   => 'nullable|string|max:50',
            'mode'                   => 'nullable|string|in:sandbox,live',
            'is_active'              => 'boolean',
            'is_default'             => 'boolean',
            'requires_online_action' => 'boolean',
            'fee_type'               => 'nullable|string|in:none,fixed,percentage',
            'fee_amount'             => 'nullable|numeric|min:0',
            'min_order_amount'       => 'nullable|numeric|min:0',
            'max_order_amount'       => 'nullable|numeric|min:0',
            'supported_currencies'   => 'nullable|array',
            'supported_currencies.*' => 'string|max:10',
            'credentials'            => 'nullable|array',
            'config'                 => 'nullable|array',
            'settings'               => 'nullable|array',
            'acceptance_tested_at'   => 'nullable|date',
            'mark_acceptance_tested' => 'sometimes|boolean',
        ]);

        if ($blocked = $this->liveWithoutAcceptance($validated)) {
            return $blocked;
        }

        $gateway = $this->gatewayService->createGateway($validated);

        return $this->createdResponse(
            $this->gatewayService->serializeAdminGateway($gateway),
            'Payment gateway created successfully.'
        );
    }

    /**
     * GET /api/v1/admin/payments/gateways/{gateway}
     */
    public function show(string $gateway): JsonResponse
    {
        $record = $this->gatewayService->findByIdentifierOrFail($gateway);

        return $this->successResponse($this->gatewayService->serializeAdminGateway($record));
    }

    /**
     * PUT /api/v1/admin/payments/gateways/{gateway}
     */
    public function update(string $gateway, Request $request): JsonResponse
    {
        $record = $this->gatewayService->findByIdentifierOrFail($gateway);

        $validated = $request->validate([
            'name'                   => 'sometimes|required|string|max:120',
            'description'            => 'nullable|string|max:500',
            'instructions'           => 'nullable|string|max:2000',
            'icon'                   => 'nullable|string|max:50',
            'mode'                   => 'sometimes|string|in:sandbox,live',
            'acceptance_tested_at'   => 'nullable|date',
            'mark_acceptance_tested' => 'sometimes|boolean',
            'is_active'              => 'sometimes|boolean',
            'is_default'             => 'sometimes|boolean',
            'fee_type'               => 'sometimes|string|in:none,fixed,percentage',
            'fee_amount'             => 'nullable|numeric|min:0',
            'min_order_amount'       => 'nullable|numeric|min:0',
            'max_order_amount'       => 'nullable|numeric|min:0',
            'supported_currencies'   => 'nullable|array',
            'supported_currencies.*' => 'string|max:10',
            'credentials'            => 'nullable|array',
            'config'                 => 'nullable|array',
            'settings'               => 'nullable|array',
            'sort_order'             => 'nullable|integer|min:0',
        ]);

        if (
            isset($validated['min_order_amount'], $validated['max_order_amount']) &&
            $validated['max_order_amount'] < $validated['min_order_amount']
        ) {
            return $this->errorResponse('Maximum order amount must be greater than or equal to minimum order amount.', null, 422);
        }

        if ($blocked = $this->liveWithoutAcceptance($validated, $record)) {
            return $blocked;
        }

        $updated = $this->gatewayService->updateGateway($record, $validated);

        return $this->successResponse(
            $this->gatewayService->serializeAdminGateway($updated),
            'Payment gateway configuration updated.'
        );
    }

    /**
     * Refuse to put an online gateway into live mode with no acceptance record.
     *
     * The gate in `isSellable()` would otherwise hide the gateway from checkout
     * at the exact moment an admin switched it on for real money — a silent loss
     * of a payment method. Switching to live now has to be accompanied by the
     * sign-off (or a sign-off recorded earlier), and the error says so instead of
     * letting the admin discover it in a customer complaint.
     */
    private function liveWithoutAcceptance(array $validated, ?PaymentGateway $record = null): ?JsonResponse
    {
        $mode = $validated['mode'] ?? $record?->mode ?? 'live';
        $online = (bool) ($validated['requires_online_action'] ?? $record?->requires_online_action ?? false);

        if ($mode !== 'live' || ! $online) {
            return null;
        }

        if ($record?->acceptance_tested_at !== null) {
            return null;
        }

        $recordingNow = ($validated['mark_acceptance_tested'] ?? false)
            || ! empty($validated['acceptance_tested_at']);

        if ($recordingNow) {
            return null;
        }

        return $this->errorResponse(
            'This gateway has no acceptance test on record, so it cannot go live. Complete a real transaction in sandbox mode, then mark it acceptance tested before switching to live.',
            null,
            422
        );
    }

    /**
     * PATCH /api/v1/admin/payments/gateways/{gateway}/toggle
     */
    public function toggle(string $gateway): JsonResponse
    {
        $record = $this->gatewayService->findByIdentifierOrFail($gateway);
        $updated = $this->gatewayService->toggleGateway($record);

        return $this->successResponse(
            $this->gatewayService->serializeAdminGateway($updated),
            $updated->is_active ? "{$updated->name} enabled." : "{$updated->name} disabled."
        );
    }

    /**
     * DELETE /api/v1/admin/payments/gateways/{gateway}
     * Soft-delete a payment gateway (never deleting default method).
     */
    public function destroy(string $gateway): JsonResponse
    {
        $record = $this->gatewayService->findByIdentifierOrFail($gateway);

        try {
            $this->gatewayService->softDeleteGateway($record);
        } catch (\InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), null, 422);
        }

        return $this->successResponse(null, "{$record->name} moved to trash. You can restore it anytime.");
    }

    /**
     * POST /api/v1/admin/payments/gateways/{gateway}/restore
     * Restore a soft-deleted payment gateway.
     */
    public function restore(string $gateway): JsonResponse
    {
        $record = $this->gatewayService->findByIdentifierOrFail($gateway, withTrashed: true);
        $restored = $this->gatewayService->restoreGateway($record);

        return $this->successResponse(
            $this->gatewayService->serializeAdminGateway($restored),
            "{$restored->name} restored (currently disabled)."
        );
    }

    /**
     * POST /api/v1/admin/payments/gateways/reorder
     */
    public function reorder(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'order'   => 'required|array|min:1',
            'order.*' => 'required|string',
        ]);

        $this->gatewayService->reorderGateways($validated['order']);

        return $this->successResponse($this->gatewayService->listForAdmin(), 'Gateway order updated.');
    }

    /**
     * GET /api/v1/admin/payments/transactions
     */
    public function transactions(Request $request): JsonResponse
    {
        $perPage = min(50, max(5, (int) $request->query('per_page', 15)));
        $query = Transaction::query()
            ->with(['order:id,uuid,order_number,total_amount,payment_status', 'payment:id,uuid,gateway,payment_method,status'])
            ->latest();

        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }

        if ($search = trim((string) $request->query('search', ''))) {
            $query->where(function ($q) use ($search) {
                $q->where('transaction_id', 'like', "%{$search}%")
                  ->orWhereHas('order', fn ($oq) => $oq->where('order_number', 'like', "%{$search}%"));
            });
        }

        return $this->successResponse($query->paginate($perPage));
    }
}
