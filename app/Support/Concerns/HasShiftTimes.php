<?php

namespace App\Support\Concerns;

use Illuminate\Database\Eloquent\Casts\Attribute;

/** For models with start_time / end_time TIME columns, which read back as "08:00:00"; the API speaks "08:00". */
trait HasShiftTimes
{
    protected function startTime(): Attribute
    {
        return Attribute::make(get: fn ($value) => $value === null ? null : substr($value, 0, 5));
    }

    protected function endTime(): Attribute
    {
        return Attribute::make(get: fn ($value) => $value === null ? null : substr($value, 0, 5));
    }
}
