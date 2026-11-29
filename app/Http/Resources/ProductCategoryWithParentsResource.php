<?php

namespace App\Http\Resources;

use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\Resources\Json\JsonResource;

class ProductCategoryWithParentsResource extends JsonResource
{
    /**
     * novelSearch only eager-loads direct relations, and the product group sits one level further
     * up (category -> family -> group). Loaded here for the whole page at once to avoid N+1.
     */
    public static function collection($resource)
    {
        (new EloquentCollection($resource->all()))->loadMissing('productFamily.productGroup');

        return parent::collection($resource);
    }

    public function toArray($request)
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'code' => $this->code,
            'product_family_id' => $this->product_family_id,
            'is_active' => $this->is_active,
            'created_by_id' => $this->created_by_id,
            'updated_by_id' => $this->updated_by_id,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
            'productFamily' => $this->whenLoaded('productFamily'),
        ];
    }
}
