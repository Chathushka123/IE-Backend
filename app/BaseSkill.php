<?php

namespace App;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

class BaseSkill extends Model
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
        'base_skill_category_id',
        'is_active',
    ];

    public function category()
    {
        return $this->belongsTo(BaseSkillCategory::class, 'base_skill_category_id');
    }

    public function operations()
    {
        return $this->belongsToMany(Operation::class, 'operation_skill', 'base_skill_id', 'operation_id');
    }
}
