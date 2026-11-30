<?php

namespace App;

use App\Support\Concerns\ScopedToFactory;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

/**
 * A holiday of one factory on one date. Full-day unless a working period is set.
 */
class FactoryHoliday extends Model
{
    use ScopedToFactory;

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
        'factory_id',
        'holiday_date',
        'holiday_reason_id',
        'remark',
        'work_start_time',
        'work_end_time',
        'is_working',
    ];

    protected $casts = [
        // A calendar date, not an instant: serialise without a time so no timezone can shift it.
        'holiday_date' => 'date:Y-m-d',
        'is_working' => 'boolean',
    ];

    public function factory()
    {
        return $this->belongsTo(Factory::class);
    }

    public function holidayReason()
    {
        return $this->belongsTo(HolidayReason::class);
    }

    protected function workStartTime(): Attribute
    {
        return $this->hourAndMinute();
    }

    protected function workEndTime(): Attribute
    {
        return $this->hourAndMinute();
    }

    /** TIME columns read back as "08:00:00"; the API speaks "08:00". */
    private function hourAndMinute(): Attribute
    {
        return Attribute::make(get: fn ($value) => $value === null ? null : substr($value, 0, 5));
    }
}
