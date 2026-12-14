<?php

namespace App;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

/**
 * Middle level of the product hierarchy: ProductGroup <-> ProductFamily -> ProductCategory.
 * (The UI calls a ProductCategory a "Product Silhouette".)
 * A family can be in many groups. A category picks one of its family's groups, so its group stays
 * unambiguous and reports/scope matching never double-count.
 */
class ProductFamily extends Model
{
    public static function boot()
    {
        parent::boot();
        static::creating(function ($model) {
            $user = Auth::user();
            $model->created_by_id = $user->id;
            $model->updated_by_id = $user->id;
        });
        static::updating(function ($model) {
            $user = Auth::user();
            $model->updated_by_id = $user->id;
        });
    }

    protected $fillable = [
        'name',
        'code',
        'is_active',
    ];

    public function productGroups()
    {
        return $this->belongsToMany(ProductGroup::class, 'product_group_families', 'product_family_id', 'product_group_id');
    }

    public function productCategories()
    {
        return $this->hasMany(ProductCategory::class, 'product_family_id');
    }
}
