<?php

namespace App;

use App\Support\Concerns\ScopedToFactory;
use App\Support\Concerns\StampsAuditUser;
use Illuminate\Database\Eloquent\Model;

/** A named shift of one factory (e.g. "General", "Night"). */
class Shift extends Model
{
    use ScopedToFactory;
    use StampsAuditUser;

    protected $fillable = [
        'factory_id',
        'name',
        'code',
        'is_active',
    ];

    protected $casts = [
        'factory_id' => 'integer',
        'is_active' => 'boolean',
    ];

    public function factory()
    {
        return $this->belongsTo(Factory::class);
    }

    public function details()
    {
        return $this->hasMany(ShiftDetail::class)->orderBy('day_of_week');
    }

    public function employees()
    {
        return $this->hasMany(Employee::class);
    }

    public function dailyMappings()
    {
        return $this->hasMany(DailyShiftMapping::class);
    }
}
