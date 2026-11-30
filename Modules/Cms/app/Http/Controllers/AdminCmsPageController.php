<?php

namespace Modules\Cms\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Modules\Cms\Http\Requests\StoreCmsPageRequest;
use Modules\Cms\Http\Requests\UpdateCmsPageRequest;
use Modules\Cms\Http\Resources\CmsPageResource;
use Modules\Cms\Models\CmsPage;
use Modules\Core\Traits\ApiResponse;

class AdminCmsPageController
{
    use ApiResponse;

    public function index(Request $request): JsonResponse
    {
        $pages = CmsPage::when($request->search, fn($q) => $q->where('title', 'like', "%{$request->search}%"))
            ->orderBy(DB::raw('`cms_pages`.`order`'))
            ->paginate($request->per_page ?? 20);

        return $this->paginatedResponse(CmsPageResource::collection($pages));
    }

    public function show(CmsPage $page): JsonResponse
    {
        return $this->successResponse(new CmsPageResource($page));
    }

    public function store(StoreCmsPageRequest $request): JsonResponse
    {
        $data = $request->validated();

        if (empty($data['slug'])) {
            $data['slug'] = \Illuminate\Support\Str::slug($data['title']);
        }
        if (($data['is_published'] ?? false) && empty($data['published_at'])) {
            $data['published_at'] = now();
        }
        if ($request->hasFile('og_image')) {
            $data['og_image'] = $request->file('og_image')->store('cms/pages', 'public');
        }

        $page = CmsPage::create($data);

        return $this->createdResponse(new CmsPageResource($page), 'Page created.');
    }

    public function update(CmsPage $page, UpdateCmsPageRequest $request): JsonResponse
    {
        $data = $request->validated();

        if ($request->hasFile('og_image')) {
            $data['og_image'] = $request->file('og_image')->store('cms/pages', 'public');
        }

        $page->update($data);

        return $this->successResponse(new CmsPageResource($page->fresh()), 'Page updated.');
    }

    public function toggle(CmsPage $page): JsonResponse
    {
        $nextState = !$page->is_published;
        $page->update([
            'is_published' => $nextState,
            'published_at' => $nextState && !$page->published_at ? now() : $page->published_at,
        ]);

        return $this->successResponse(
            new CmsPageResource($page->fresh()),
            $nextState ? 'Page published.' : 'Page unpublished.'
        );
    }

    public function destroy(CmsPage $page): JsonResponse
    {
        $page->delete();
        return $this->noContentResponse('Page deleted.');
    }
}
