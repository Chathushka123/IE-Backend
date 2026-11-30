<?php

namespace App;

use Illuminate\Database\Eloquent\Model;

/** One upload of pre-calculated efficiencies. Written only by ImportedEfficiencyImportRepository. */
class TimeStudyImportBatch extends Model
{
    protected $fillable = [
        'file_name',
        'time_study_type',
        'factory_ids',
        'total_rows',
        'created_count',
        'updated_count',
        'unchanged_count',
        'failed_count',
        'failed_rows',
        'imported_by_id',
        'reverted_at',
        'reverted_by_id',
    ];

    protected $casts = [
        'factory_ids' => 'array',
        'failed_rows' => 'array',
        'reverted_at' => 'datetime',
    ];

    // Column-restricted wherever loaded: never serialize password/token fields.
    public function importedBy()
    {
        return $this->belongsTo(User::class, 'imported_by_id');
    }

    public function revertedBy()
    {
        return $this->belongsTo(User::class, 'reverted_by_id');
    }
}
