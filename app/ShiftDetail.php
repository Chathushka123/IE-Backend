<?php

namespace App;

use App\Support\Concerns\HasShiftTimes;
use App\Support\Concerns\StampsAuditUser;
use Illuminate\Database\Eloquent\Model;

/** A shift's working times on one day of the week. Always reached through its (factory-scoped) shift. */
class ShiftDetail extends Model
{
    use HasShiftTimes;
    use StampsAuditUser;

    protected $fillable = [
        'shift_id',
        'day_of_week',
        'start_time',
        'end_time',
        'overlap_midnight',
    ];

    protected $casts = [
        'shift_id' => 'integer',
        'day_of_week' => 'integer',
        'overlap_midnight' => 'boolean',
    ];

    public function shift()
    {
        return $this->belongsTo(Shift::class);
    }
}
