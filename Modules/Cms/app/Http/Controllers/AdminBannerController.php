<?php

namespace Modules\Cms\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Modules\Cms\Http\Requests\StoreBannerRequest;
use Modules\Cms\Http\Requests\UpdateBannerRequest;
use Modules\Cms\Http\Resources\BannerResource;
use Modules\Cms\Models\Banner;
use Modules\Core\Traits\ApiResponse;

class AdminBannerController
{
    use ApiResponse;

    public function index(Request $request): JsonResponse
    {
        $query = Banner::query();

        if ($request->filled('position')) {
            $query->where('position', $request->string('position'));
        }

        if ($request->filled('is_active')) {
            $query->where('is_active', filter_var($request->input('is_active'), FILTER_VALIDATE_BOOLEAN));
        }

        if ($request->filled('search')) {
            $term = $request->string('search');
            $query->where(function ($q) use ($term) {
                $q->where('title', 'like', "%{$term}%")
                  ->orWhere('subtitle', 'like', "%{$term}%")
                  ->orWhere('position', 'like', "%{$term}%");
            });
        }

        $banners = $query->orderBy('position')
            ->orderBy('sort_order')
            ->orderByDesc('id')
            ->paginate($request->integer('per_page', 50));

        return $this->paginatedResponse(BannerResource::collection($banners));
    }

    public function show(Banner $banner): JsonResponse
    {
        return $this->successResponse(new BannerResource($banner));
    }

    public function store(StoreBannerRequest $request): JsonResponse
    {
        $data = $request->validated();

        if ($request->hasFile('image')) {
            $data['image'] = $request->file('image')->store('banners', 'public');
        }
        if ($request->hasFile('mobile_image')) {
            $data['mobile_image'] = $request->file('mobile_image')->store('banners/mobile', 'public');
        }

        $banner = Banner::create($data);

        return $this->createdResponse(new BannerResource($banner), 'Banner created.');
    }

    public function update(Banner $banner, UpdateBannerRequest $request): JsonResponse
    {
        $data = $request->validated();

        if ($request->hasFile('image')) {
            if ($banner->image && !str_starts_with($banner->image, 'http')) {
                Storage::disk('public')->delete($banner->image);
            }
            $data['image'] = $request->file('image')->store('banners', 'public');
        }
        if ($request->hasFile('mobile_image')) {
            if ($banner->mobile_image && !str_starts_with($banner->mobile_image, 'http')) {
                Storage::disk('public')->delete($banner->mobile_image);
            }
            $data['mobile_image'] = $request->file('mobile_image')->store('banners/mobile', 'public');
        }

        $banner->update($data);

        return $this->successResponse(new BannerResource($banner->fresh()), 'Banner updated.');
    }

    public function toggle(Banner $banner): JsonResponse
    {
        $banner->update(['is_active' => !$banner->is_active]);

        return $this->successResponse(
            new BannerResource($banner->fresh()),
            $banner->is_active ? 'Banner activated.' : 'Banner deactivated.'
        );
    }

    public function bulkStatus(Request $request): JsonResponse
    {
        $data = $request->validate([
            'ids'       => 'required|array|min:1',
            'ids.*'     => 'required',
            'is_active' => 'required|boolean',
        ]);

        $ids = collect($data['ids']);
        $numericIds = $ids->filter(fn($v) => is_numeric($v))->map(fn($v) => (int) $v)->all();
        $uuids = $ids->reject(fn($v) => is_numeric($v))->map(fn($v) => (string) $v)->all();

        $banners = Banner::query()
            ->where(function ($q) use ($numericIds, $uuids) {
                if (!empty($numericIds)) {
                    $q->orWhereIn('id', $numericIds);
                }
                if (!empty($uuids)) {
                    $q->orWhereIn('uuid', $uuids);
                }
            })
            ->get();

        if ($banners->isEmpty()) {
            return $this->errorResponse('No matching banners found.', null, 404);
        }

        $isActive = (bool) $data['is_active'];
        $updatedCount = Banner::whereIn('id', $banners->pluck('id'))->update(['is_active' => $isActive]);

        try {
            Cache::tags(['banners', 'cms', 'homepage'])->flush();
        } catch (\Throwable) {
            // Cache store may not support tags
        }
        Cache::forget('cms.homepage');
        foreach ($banners->pluck('position')->unique() as $position) {
            Cache::forget("cms.banners.{$position}");
        }

        return $this->successResponse(
            [
                'updated_count' => $updatedCount,
                'is_active'     => $isActive,
            ],
            $isActive
                ? "{$updatedCount} banner(s) activated."
                : "{$updatedCount} banner(s) deactivated."
        );
    }

    public function destroy(Banner $banner): JsonResponse
    {
        $banner->delete();

        return $this->noContentResponse('Banner deleted.');
    }
}
