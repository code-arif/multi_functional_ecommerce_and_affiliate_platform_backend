<?php

namespace Modules\Notifications\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Traits\ApiResponse;
use Modules\Notifications\Models\NotificationLog;
use Modules\Notifications\Services\NotificationDispatchService;
use Modules\Product\Models\Product;

class AdminNotificationController extends Controller
{
    use ApiResponse;
    public function __construct(
        private readonly NotificationDispatchService $dispatchService
    ) {}

    /**
     * Paginated, filterable notification dispatch log + summary metrics for Admin Notification Manager.
     */
    public function index(Request $request): JsonResponse
    {
        $perPage = min(max((int) $request->integer('per_page', 15), 1), 100);
        $search = trim((string) $request->input('search', ''));
        $channel = $request->input('channel');
        $context = $request->input('context');
        $status = $request->input('status');

        $query = NotificationLog::query()
            ->with([
                'sender:id,uuid,name,email',
                'recipient:id,uuid,name,email,phone',
                'product:id,uuid,name,slug,sku',
            ]);

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('title', 'like', "%{$search}%")
                    ->orWhere('message', 'like', "%{$search}%")
                    ->orWhereHas('recipient', function ($rq) use ($search) {
                        $rq->where('name', 'like', "%{$search}%")
                            ->orWhere('email', 'like', "%{$search}%");
                    })
                    ->orWhereHas('product', function ($pq) use ($search) {
                        $pq->where('name', 'like', "%{$search}%")
                            ->orWhere('sku', 'like', "%{$search}%");
                    });
            });
        }

        if (in_array($channel, ['in_app', 'email', 'both'], true)) {
            $query->where('channel', $channel);
        }

        if (in_array($context, ['general', 'wishlist_outreach', 'wishlist_vendor_alert', 'wishlist_admin_alert', 'vendor_follower_alert'], true)) {
            $query->where('context', $context);
        }

        if (in_array($status, ['dispatched', 'partial', 'failed'], true)) {
            $query->where('status', $status);
        }

        $logs = $query->orderByDesc('created_at')->paginate($perPage);

        $summary = [
            'total_dispatches'   => NotificationLog::count(),
            'outreach_sent'      => NotificationLog::where('context', 'wishlist_outreach')->count(),
            'in_app_deliveries'  => NotificationLog::where('in_app_sent', true)->count(),
            'email_deliveries'   => NotificationLog::where('email_sent', true)->count(),
            'failed_or_partial'  => NotificationLog::whereIn('status', ['failed', 'partial'])->count(),
        ];

        return response()->json([
            'success' => true,
            'message' => 'Notification dispatches fetched successfully.',
            'data'    => collect($logs->items())->map(fn (NotificationLog $log) => [
                'uuid'            => $log->uuid,
                'context'         => $log->context,
                'channel'         => $log->channel,
                'type'            => $log->type,
                'title'           => $log->title,
                'message'         => $log->message,
                'action_url'      => $log->action_url,
                'recipient_group' => $log->recipient_group,
                'in_app_sent'     => $log->in_app_sent,
                'email_sent'      => $log->email_sent,
                'status'          => $log->status,
                'error_message'   => $log->error_message,
                'sent_at'         => $log->sent_at?->toISOString(),
                'created_at'      => $log->created_at?->toISOString(),
                'sender'          => $log->sender ? [
                    'uuid'  => $log->sender->uuid,
                    'name'  => $log->sender->name,
                    'email' => $log->sender->email,
                ] : null,
                'recipient'       => $log->recipient ? [
                    'uuid'  => $log->recipient->uuid,
                    'name'  => $log->recipient->name,
                    'email' => $log->recipient->email,
                    'phone' => $log->recipient->phone,
                ] : null,
                'product'         => $log->product ? [
                    'uuid' => $log->product->uuid,
                    'name' => $log->product->name,
                    'slug' => $log->product->slug,
                    'sku'  => $log->product->sku,
                ] : null,
            ])->values(),
            'summary' => $summary,
            'meta'    => [
                'current_page' => $logs->currentPage(),
                'last_page'    => $logs->lastPage(),
                'per_page'     => $logs->perPage(),
                'total'        => $logs->total(),
            ],
        ]);
    }

    /**
     * Send a direct or wishlist-related notification to a customer (in_app, email, or both).
     */
    public function send(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'user_uuid'    => 'required|uuid|exists:users,uuid',
            'channel'      => 'required|in:in_app,email,both',
            'title'        => 'required|string|max:160',
            'message'      => 'required|string|max:2000',
            'type'         => 'nullable|string|in:system,promotion,wishlist,order,stock',
            'context'      => 'nullable|string|in:general,wishlist_outreach',
            'action_url'   => 'nullable|string|max:255',
            'product_uuid' => 'nullable|uuid|exists:products,uuid',
        ]);

        $recipient = User::where('uuid', $validated['user_uuid'])->firstOrFail();
        $product = !empty($validated['product_uuid'])
            ? Product::where('uuid', $validated['product_uuid'])->first()
            : null;

        $log = $this->dispatchService->sendToCustomer(
            recipient: $recipient,
            payload: [
                'channel'    => $validated['channel'],
                'title'      => $validated['title'],
                'message'    => $validated['message'],
                'type'       => $validated['type'] ?? 'promotion',
                'action_url' => $validated['action_url'] ?? null,
            ],
            sender: $request->user(),
            product: $product,
            context: $validated['context'] ?? ($product ? 'wishlist_outreach' : 'general')
        );

        return $this->successResponse([
            'uuid'        => $log->uuid,
            'channel'     => $log->channel,
            'status'      => $log->status,
            'in_app_sent' => $log->in_app_sent,
            'email_sent'  => $log->email_sent,
            'sent_at'     => $log->sent_at?->toISOString(),
        ], 'Notification dispatched successfully.', 201);
    }

    /**
     * Delete a notification dispatch log entry.
     */
    public function destroy(string $uuid): JsonResponse
    {
        $log = NotificationLog::where('uuid', $uuid)->first();

        if (!$log) {
            return $this->errorResponse('Notification dispatch log not found.', null, 404);
        }

        $log->delete();

        return $this->successResponse(null, 'Notification dispatch log deleted.');
    }
}
