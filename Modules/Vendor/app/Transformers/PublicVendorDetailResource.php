<?php

namespace Modules\Vendor\Transformers;

use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Product\Transformers\ProductListResource;

class PublicVendorDetailResource extends JsonResource
{
    public function toArray($request): array
    {
        $productsPaginator = $this->resource->getAttribute('detail_products');
        $filtersMeta = $this->resource->getAttribute('detail_filters') ?? [
            'categories'  => [],
            'price_range' => ['min' => 0, 'max' => 0],
        ];

        $baseData = (new PublicVendorResource($this->resource))->toArray($request);

        return array_merge($baseData, [
            'filters'  => $filtersMeta,
            'products' => $productsPaginator ? [
                'items'      => ProductListResource::collection($productsPaginator->getCollection()),
                'pagination' => [
                    'total'        => $productsPaginator->total(),
                    'per_page'     => $productsPaginator->perPage(),
                    'current_page' => $productsPaginator->currentPage(),
                    'last_page'    => $productsPaginator->lastPage(),
                    'from'         => $productsPaginator->firstItem(),
                    'to'           => $productsPaginator->lastItem(),
                ],
            ] : [
                'items'      => [],
                'pagination' => null,
            ],
        ]);
    }
}
