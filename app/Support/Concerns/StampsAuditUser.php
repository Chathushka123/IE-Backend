<?php

namespace App\Support\Concerns;

use Illuminate\Support\Facades\Auth;

/** Fills created_by_id / updated_by_id from the signed-in user. */
trait StampsAuditUser
{
    protected static function bootStampsAuditUser()
    {
        static::creating(function ($model) {
            $model->created_by_id = Auth::id();
            $model->updated_by_id = Auth::id();
        });
        static::updating(function ($model) {
            $model->updated_by_id = Auth::id();
        });
    }
}
