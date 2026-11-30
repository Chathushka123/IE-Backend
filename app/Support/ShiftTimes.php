<?php

namespace App\Support;

use App\Exceptions\GeneralException;

/** The rule tying a shift's start and end to its "overlaps midnight" flag. */
class ShiftTimes
{
    /**
     * A same-day shift ends after it starts; an overnight one ends, on the next day, earlier on the
     * clock than it started. Equal times are neither, so both reject them.
     *
     * @param  string  $start  "H:i", which compares correctly as text
     * @param  string  $label  what the message is about, e.g. "Monday"
     */
    public static function assertConsistent(string $start, string $end, bool $overlapsMidnight, string $label): void
    {
        if ($overlapsMidnight && $end >= $start) {
            throw new GeneralException("$label: a shift that overlaps midnight must end earlier on the clock than it starts.");
        }
        if (! $overlapsMidnight && $end <= $start) {
            throw new GeneralException("$label: the shift must end after it starts. If it ends the next day, turn on \"Overlaps midnight\".");
        }
    }
}
