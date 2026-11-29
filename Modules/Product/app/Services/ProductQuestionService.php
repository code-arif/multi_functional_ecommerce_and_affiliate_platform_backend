<?php

namespace Modules\Product\Services;

use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Modules\Notifications\Services\NotificationDispatchService;
use Modules\Product\Models\Product;
use Modules\Product\Models\ProductQuestion;
use Modules\Product\Models\ProductQuestionVote;
use Modules\Vendor\Models\Vendor;

class ProductQuestionService
{
    public function __construct(
        private readonly ?NotificationDispatchService $notificationDispatchService = null
    ) {}

    public function invalidateProductQaCache(int $productId): void
    {
        $key = "product_qa_v_{$productId}";
        if (!Cache::has($key)) {
            Cache::forever($key, 1);
        } else {
            Cache::increment($key);
        }
    }

    /**
     * Public paginated Q&A list + aggregate counts for a product detail page.
     *
     * @return array{paginator: LengthAwarePaginator, summary: array<string, mixed>}
     */
    public function getPublicQuestions(Product $product, array $filters = []): array
    {
        $version = (int) Cache::get("product_qa_v_{$product->id}", 1);
        $cacheKey = "product_qa_{$product->id}_v{$version}_" . md5(serialize($filters));

        return Cache::remember($cacheKey, now()->addMinutes(5), function () use ($product, $filters) {
            $perPage = min(max((int) ($filters['per_page'] ?? 10), 1), 50);
            $search = trim((string) ($filters['search'] ?? ''));
            $status = $filters['status'] ?? 'all';

            $basePublic = ProductQuestion::query()
                ->where('product_id', $product->id)
                ->where('is_public', true)
                ->where('status', '!=', 'hidden');

            $stats = (clone $basePublic)
                ->selectRaw("
                    COUNT(*) as total,
                    SUM(CASE WHEN status = 'answered' THEN 1 ELSE 0 END) as answered,
                    SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) as pending,
                    AVG(CASE WHEN status = 'answered' THEN response_seconds ELSE NULL END) as avg_response_seconds
                ")
                ->first();

            $query = (clone $basePublic)
                ->with([
                    'user:id,uuid,name',
                    'answeredBy:id,uuid,name',
                    'vendor:id,uuid,shop_name,slug',
                ]);

            if ($status === 'answered') {
                $query->where('status', 'answered');
            } elseif ($status === 'pending') {
                $query->where('status', 'pending');
            }

            if ($search !== '') {
                $query->where(function ($q) use ($search) {
                    $q->where('question', 'like', "%{$search}%")
                        ->orWhere('answer', 'like', "%{$search}%")
                        ->orWhere('asker_name', 'like', "%{$search}%");
                });
            }

            $paginator = $query
                ->orderByRaw("CASE WHEN status = 'answered' THEN 0 ELSE 1 END")
                ->orderByDesc('helpful_count')
                ->orderByDesc('created_at')
                ->paginate($perPage);

            return [
                'paginator' => $paginator,
                'summary'   => [
                    'total'                => (int) ($stats->total ?? 0),
                    'answered'             => (int) ($stats->answered ?? 0),
                    'pending'              => (int) ($stats->pending ?? 0),
                    'avg_response_seconds' => $stats?->avg_response_seconds !== null
                        ? (int) round((float) $stats->avg_response_seconds)
                        : null,
                ],
            ];
        });
    }

    /**
     * Customer asks a new product question.
     */
    public function askQuestion(Product $product, ?User $user, array $data): ProductQuestion
    {
        $askerName = trim((string) ($data['asker_name'] ?? $user?->name ?? 'Customer'));

        $question = DB::transaction(function () use ($product, $user, $data, $askerName) {
            return ProductQuestion::create([
                'product_id' => $product->id,
                'vendor_id'  => $product->vendor_id,
                'user_id'    => $user?->id,
                'asker_name' => $askerName ?: 'Customer',
                'question'   => trim((string) $data['question']),
                'status'     => 'pending',
                'is_public'  => true,
            ]);
        });

        $this->invalidateProductQaCache($product->id);

        $notifier = $this->notificationDispatchService ?? app(NotificationDispatchService::class);
        DB::afterCommit(function () use ($notifier, $question, $product, $askerName): void {
            $notifier->notifyProductQuestionAsked($question, $product, $askerName ?: 'Customer');
        });

        return $question->loadMissing(['user:id,uuid,name', 'vendor:id,uuid,shop_name,slug']);
    }

    /**
     * Vendor or Admin answers (or updates answer on) a question and records SLA response_seconds.
     */
    public function answerQuestion(
        ProductQuestion $question,
        User $actor,
        string $answer,
        string $role = 'vendor'
    ): ProductQuestion {
        $wasUnanswered = $question->status !== 'answered';

        $updated = DB::transaction(function () use ($question, $actor, $answer, $role, $wasUnanswered) {
            $now = now();
            $answeredAt = $question->answered_at ?? $now;
            $responseSeconds = $question->response_seconds;

            if ($wasUnanswered || $responseSeconds === null) {
                $responseSeconds = $question->created_at
                    ? max(0, (int) $question->created_at->diffInSeconds($now))
                    : 0;
                $answeredAt = $now;
            }

            $question->update([
                'answer'           => trim($answer),
                'answered_by'      => $actor->id,
                'answered_by_role' => $role,
                'answered_at'      => $answeredAt,
                'response_seconds' => $responseSeconds,
                'status'           => 'answered',
                'is_public'        => true,
            ]);

            return $question->fresh(['product.vendor', 'user:id,uuid,name,status', 'answeredBy:id,uuid,name', 'vendor:id,uuid,shop_name,slug']);
        });

        $this->invalidateProductQaCache($updated->product_id);

        if ($wasUnanswered && $updated->product) {
            $responderLabel = $role === 'vendor'
                ? ($updated->vendor?->shop_name ?? 'Verified Seller')
                : (config('ecommerce.store_name', 'Z-SHOP') . ' Support');

            $notifier = $this->notificationDispatchService ?? app(NotificationDispatchService::class);
            DB::afterCommit(function () use ($notifier, $updated, $responderLabel): void {
                $notifier->notifyProductQuestionAnswered($updated, $updated->product, $responderLabel);
            });
        }

        return $updated;
    }

    /**
     * Record a unique helpful upvote on a question.
     *
     * @return array{voted: bool, helpful_count: int}
     */
    public function voteHelpful(ProductQuestion $question, ?User $user, string $ip): array
    {
        $voterKey = $user ? "user:{$user->id}" : 'ip:' . sha1($ip);
        $voted = false;

        try {
            ProductQuestionVote::create([
                'question_id' => $question->id,
                'user_id'     => $user?->id,
                'voter_key'   => $voterKey,
            ]);
            ProductQuestion::where('id', $question->id)->increment('helpful_count');
            $voted = true;
        } catch (UniqueConstraintViolationException) {
            $voted = false;
        }

        if ($voted) {
            $this->invalidateProductQaCache($question->product_id);
        }

        return [
            'voted'         => $voted,
            'helpful_count' => (int) ProductQuestion::where('id', $question->id)->value('helpful_count'),
        ];
    }

    /**
     * Aggregated SLA & response timing ratios for a specific vendor or platform-wide admin monitor.
     *
     * @return array<string, mixed>
     */
    public function getSlaSummary(?int $vendorId = null): array
    {
        $cutoff24h = now()->subHours(24);

        $agg = ProductQuestion::query()
            ->when($vendorId !== null, fn ($q) => $q->where('vendor_id', $vendorId))
            ->selectRaw("
                COUNT(*) as total_questions,
                SUM(CASE WHEN status = 'answered' THEN 1 ELSE 0 END) as answered_count,
                SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) as pending_count,
                SUM(CASE WHEN status = 'hidden' THEN 1 ELSE 0 END) as hidden_count,
                SUM(CASE WHEN status = 'answered' AND answered_by_role = 'vendor' THEN 1 ELSE 0 END) as vendor_answered_count,
                SUM(CASE WHEN status = 'answered' AND answered_by_role = 'admin' THEN 1 ELSE 0 END) as admin_fallback_count,
                SUM(CASE WHEN status = 'answered' AND response_seconds <= 3600 THEN 1 ELSE 0 END) as within_1h_count,
                SUM(CASE WHEN status = 'answered' AND response_seconds > 3600 AND response_seconds <= 21600 THEN 1 ELSE 0 END) as between_1h_6h_count,
                SUM(CASE WHEN status = 'answered' AND response_seconds > 21600 AND response_seconds <= 86400 THEN 1 ELSE 0 END) as between_6h_24h_count,
                SUM(CASE WHEN status = 'answered' AND response_seconds > 86400 THEN 1 ELSE 0 END) as over_24h_count,
                SUM(CASE WHEN status = 'pending' AND created_at < ? THEN 1 ELSE 0 END) as overdue_pending_24h,
                AVG(CASE WHEN status = 'answered' THEN response_seconds ELSE NULL END) as avg_response_seconds,
                MIN(CASE WHEN status = 'answered' THEN response_seconds ELSE NULL END) as min_response_seconds,
                MAX(CASE WHEN status = 'answered' THEN response_seconds ELSE NULL END) as max_response_seconds
            ", [$cutoff24h])
            ->first();

        $total = (int) ($agg->total_questions ?? 0);
        $answered = (int) ($agg->answered_count ?? 0);
        $pending = (int) ($agg->pending_count ?? 0);
        $hidden = (int) ($agg->hidden_count ?? 0);
        $vendorAnswered = (int) ($agg->vendor_answered_count ?? 0);
        $adminFallback = (int) ($agg->admin_fallback_count ?? 0);

        $within1h = (int) ($agg->within_1h_count ?? 0);
        $between1h6h = (int) ($agg->between_1h_6h_count ?? 0);
        $between6h24h = (int) ($agg->between_6h_24h_count ?? 0);
        $over24h = (int) ($agg->over_24h_count ?? 0);

        $pct = fn (int $part, int $whole): float => $whole > 0 ? round(($part / $whole) * 100, 1) : 0.0;

        return [
            'total_questions'         => $total,
            'answered_count'          => $answered,
            'pending_count'           => $pending,
            'hidden_count'            => $hidden,
            'answer_rate_pct'         => $pct($answered, $total - $hidden),
            'vendor_answered_count'   => $vendorAnswered,
            'admin_fallback_count'    => $adminFallback,
            'vendor_answer_ratio_pct' => $pct($vendorAnswered, $answered),
            'admin_fallback_ratio_pct'=> $pct($adminFallback, $answered),
            'overdue_pending_24h'     => (int) ($agg->overdue_pending_24h ?? 0),
            'avg_response_seconds'    => $agg?->avg_response_seconds !== null ? (int) round((float) $agg->avg_response_seconds) : null,
            'min_response_seconds'    => $agg?->min_response_seconds !== null ? (int) $agg->min_response_seconds : null,
            'max_response_seconds'    => $agg?->max_response_seconds !== null ? (int) $agg->max_response_seconds : null,
            'timing_ratios'           => [
                'under_1h'      => ['count' => $within1h, 'pct' => $pct($within1h, $answered)],
                'between_1h_6h' => ['count' => $between1h6h, 'pct' => $pct($between1h6h, $answered)],
                'between_6h_24h'=> ['count' => $between6h24h, 'pct' => $pct($between6h24h, $answered)],
                'over_24h'      => ['count' => $over24h, 'pct' => $pct($over24h, $answered)],
                'within_24h_pct'=> $pct($within1h + $between1h6h + $between6h24h, $answered),
            ],
        ];
    }

    /**
     * Per-vendor SLA scorecard ranking slowest/unanswered vendors first so Admin can spot escalations.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getVendorSlaBreakdown(int $limit = 10): array
    {
        $cutoff24h = now()->subHours(24);

        return ProductQuestion::query()
            ->join('vendors', 'product_questions.vendor_id', '=', 'vendors.id')
            ->whereNull('vendors.deleted_at')
            ->selectRaw("
                vendors.uuid as vendor_uuid,
                vendors.shop_name,
                COUNT(*) as total_questions,
                SUM(CASE WHEN product_questions.status = 'pending' THEN 1 ELSE 0 END) as pending_count,
                SUM(CASE WHEN product_questions.status = 'pending' AND product_questions.created_at < ? THEN 1 ELSE 0 END) as overdue_count,
                SUM(CASE WHEN product_questions.status = 'answered' THEN 1 ELSE 0 END) as answered_count,
                SUM(CASE WHEN product_questions.status = 'answered' AND product_questions.answered_by_role = 'vendor' THEN 1 ELSE 0 END) as vendor_answered,
                SUM(CASE WHEN product_questions.status = 'answered' AND product_questions.answered_by_role = 'admin' THEN 1 ELSE 0 END) as admin_fallback,
                AVG(CASE WHEN product_questions.status = 'answered' THEN product_questions.response_seconds ELSE NULL END) as avg_response_seconds
            ", [$cutoff24h])
            ->groupBy('vendors.id', 'vendors.uuid', 'vendors.shop_name')
            ->orderByDesc('overdue_count')
            ->orderByDesc('pending_count')
            ->orderByDesc('total_questions')
            ->limit($limit)
            ->get()
            ->map(function ($row) {
                $total = (int) $row->total_questions;
                $answered = (int) $row->answered_count;
                return [
                    'vendor_uuid'          => $row->vendor_uuid,
                    'shop_name'            => $row->shop_name,
                    'total_questions'      => $total,
                    'pending_count'        => (int) $row->pending_count,
                    'overdue_count'        => (int) $row->overdue_count,
                    'answered_count'       => $answered,
                    'vendor_answered'      => (int) $row->vendor_answered,
                    'admin_fallback'       => (int) $row->admin_fallback,
                    'answer_rate_pct'      => $total > 0 ? round(($answered / $total) * 100, 1) : 0.0,
                    'avg_response_seconds' => $row->avg_response_seconds !== null ? (int) round((float) $row->avg_response_seconds) : null,
                ];
            })
            ->values()
            ->all();
    }
}
