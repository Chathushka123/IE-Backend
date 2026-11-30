<?php

namespace App;

use App\Support\Concerns\HasShiftTimes;
use App\Support\Concerns\ScopedToFactory;
use App\Support\Concerns\StampsAuditUser;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;

/** One shift working on one calendar date, with the times scheduled for that date. */
class DailyShiftMapping extends Model
{
    use HasShiftTimes;
    use ScopedToFactory;
    use StampsAuditUser;

    protected $fillable = [
        'factory_id',
        'shift_date',
        'shift_id',
        'start_time',
        'end_time',
        'overlap_midnight',
    ];

    protected $casts = [
        'factory_id' => 'integer',
        'shift_id' => 'integer',
        // A calendar date, not an instant: serialise without a time so no timezone can shift it.
        'shift_date' => 'date:Y-m-d',
        'overlap_midnight' => 'boolean',
    ];

    /** Stored as a bare date on every driver, so date comparisons behave the same everywhere. */
    public function setShiftDateAttribute($value)
    {
        $this->attributes['shift_date'] = Carbon::parse($value)->toDateString();
    }

    public function shift()
    {
        return $this->belongsTo(Shift::class);
    }
}
