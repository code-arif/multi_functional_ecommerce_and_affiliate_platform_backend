<?php

namespace Modules\Cms\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Cms\Http\Resources\BannerResource;
use Modules\Cms\Http\Resources\CmsBlockResource;
use Modules\Cms\Http\Resources\CmsMenuResource;
use Modules\Cms\Http\Resources\CmsPageResource;
use Modules\Cms\Models\Banner;
use Modules\Cms\Services\CmsService;
use Modules\Cms\Services\SeoService;
use Modules\Core\Models\Setting;
use Modules\Core\Traits\ApiResponse;

class CmsController
{
    use ApiResponse;

    public function __construct(
        private CmsService $cmsService,
        private SeoService $seoService
    ) {}

    public function pages(): JsonResponse
    {
        $pages = $this->cmsService->getPublishedPages();

        return $this->successResponse(CmsPageResource::collection($pages));
    }

    public function page(string $slug): JsonResponse
    {
        $page = $this->cmsService->getPageBySlug($slug);

        return $this->successResponse(new CmsPageResource($page));
    }

    public function blocks(): JsonResponse
    {
        $blocks = $this->cmsService->getActiveBlocks();

        return $this->successResponse(CmsBlockResource::collection($blocks));
    }

    public function block(string $slug): JsonResponse
    {
        $block = $this->cmsService->getBlockBySlug($slug);
        if (! $block) {
            return $this->errorResponse('Block not found.', null, 404);
        }

        return $this->successResponse(new CmsBlockResource($block));
    }

    public function menus(): JsonResponse
    {
        $menus = $this->cmsService->getAllMenus();

        return $this->successResponse(CmsMenuResource::collection($menus));
    }

    public function menu(string $location): JsonResponse
    {
        $menu = $this->cmsService->getActiveMenuByLocation($location);
        if (! $menu) {
            return $this->errorResponse('Menu not found.', null, 404);
        }

        return $this->successResponse(new CmsMenuResource($menu));
    }

    public function banners(string $position): JsonResponse
    {
        $banners = Banner::active()->byPosition($position)->ordered()->get();

        return $this->successResponse(BannerResource::collection($banners));
    }

    public function allBanners(Request $request): JsonResponse
    {
        $query = Banner::active()->ordered();

        if ($request->filled('positions')) {
            $positions = array_filter(array_map('trim', explode(',', (string) $request->input('positions'))));
            if (! empty($positions)) {
                $query->whereIn('position', $positions);
            }
        }

        $grouped = $query->get()->groupBy('position')->map(
            fn ($items) => BannerResource::collection($items)->resolve()
        );

        return $this->successResponse($grouped);
    }

    public function homepage(): JsonResponse
    {
        $seo = $this->seoService->getHomepageMeta();

        $allActive = Banner::active()->ordered()->get()->groupBy('position');
        $heroBanners = $allActive->get('hero_slider') ?? $allActive->get('hero') ?? collect();

        $bannersByPosition = $allActive->map(
            fn ($items) => BannerResource::collection($items)->resolve()
        );

        return $this->successResponse([
            'seo' => $seo,
            'hero_banners' => BannerResource::collection($heroBanners)->resolve(),
            'banners' => $bannersByPosition,
            'settings' => config('ecommerce'),
        ]);
    }

    public function settings(): JsonResponse
    {
        $settings = Setting::public()->pluck('value', 'key');

        return $this->successResponse($settings);
    }
}
