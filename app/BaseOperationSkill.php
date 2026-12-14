<?php

namespace App;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

class BaseOperationSkill extends Model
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

    protected $table = 'base_operation_skill';

    protected $fillable = [
        'base_operation_id',
        'base_skill_id',
        'is_active',
    ];

    public function baseOperation()
    {
        return $this->belongsTo(BaseOperation::class, 'base_operation_id');
    }

    public function baseSkill()
    {
        return $this->belongsTo(BaseSkill::class, 'base_skill_id');
    }
}
