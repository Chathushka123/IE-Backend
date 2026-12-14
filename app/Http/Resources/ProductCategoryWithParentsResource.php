<?php

namespace App\Http\Resources;

use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\Resources\Json\JsonResource;

class ProductCategoryWithParentsResource extends JsonResource
{
    /**
     * novelSearch eager-loads only the relations named in the request. Both parents are loaded here
     * for the whole page at once so every row has them without N+1.
     */
    public static function collection($resource)
    {
        (new EloquentCollection($resource->all()))->loadMissing('productFamily', 'productGroup');

        return parent::collection($resource);
    }

    public function toArray($request)
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'code' => $this->code,
            'product_group_id' => $this->product_group_id,
            'product_family_id' => $this->product_family_id,
            'is_active' => $this->is_active,
            'created_by_id' => $this->created_by_id,
            'updated_by_id' => $this->updated_by_id,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
            'productGroup' => $this->whenLoaded('productGroup'),
            'productFamily' => $this->whenLoaded('productFamily'),
        ];
    }
}
