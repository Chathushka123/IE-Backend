<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Time study types become a list the application owns (App\Support\TimeStudy\StudyTypes), so the three
 * enum columns become strings. "Production Floor" is now a category; what was recorded under it was a
 * time study. "interview_training" rows are kept as they are (a retired type).
 *
 * ADR: raw ALTER because doctrine/dbal is not installed. ADR: a validated string over a longer enum, so
 * the next new type needs no schema change; the trade-off is that the database no longer rejects a typo.
 *
 * Rolling back is lossy: every type is folded into the two old values.
 */
return new class extends Migration
{
    private const TABLES = ['time_studies' => 'NOT NULL', 'time_study_plans' => 'NULL', 'time_study_import_batches' => 'NOT NULL'];

    private const OLD_ENUM = "ENUM('interview_training','production_floor')";

    private const TRAINING_TYPES = ['tc_interview', 'tc_operation', 'tc_transfer'];

    private const FLOOR_TYPES = ['time_study', 'production_study', 'yamazumi_study', 'qco_capacity_study', 'skill_dev_capacity_study'];

    /** Template condition ids added with this change, mapped back to the old category id. */
    private const OLD_CONDITION_IDS = [3 => 2, 4 => 1, 5 => 1, 6 => 1, 7 => 2, 8 => 2, 9 => 2, 10 => 2, 11 => 2];

    public function up(): void
    {
        foreach (self::TABLES as $table => $nullability) {
            DB::statement("ALTER TABLE `{$table}` MODIFY `time_study_type` VARCHAR(40) {$nullability}");
            $this->rename($table, ['production_floor'], 'time_study');
        }
        $this->renameInSavedMatrixFilters(['production_floor' => 'time_study']);
    }

    public function down(): void
    {
        foreach (self::TABLES as $table => $nullability) {
            $this->rename($table, self::TRAINING_TYPES, 'interview_training');
            $this->rename($table, self::FLOOR_TYPES, 'production_floor');
            DB::statement("ALTER TABLE `{$table}` MODIFY `time_study_type` " . self::OLD_ENUM . " {$nullability}");
        }
        $this->renameInSavedMatrixFilters(
            array_fill_keys(self::TRAINING_TYPES, 'interview_training') + array_fill_keys(self::FLOOR_TYPES, 'production_floor')
        );
        $this->restoreTemplateConditions();
    }

    /** `updated_at` is left alone: this is not an edit anyone made (imported values use it to detect one). */
    private function rename(string $table, array $from, string $to): void
    {
        DB::table($table)->whereIn('time_study_type', $from)
            ->update(['time_study_type' => $to, 'updated_at' => DB::raw('`updated_at`')]);
    }

    /** A saved skill matrix is drilled into by replaying its filters, so they must name the types its studies now have. */
    private function renameInSavedMatrixFilters(array $map): void
    {
        foreach (DB::table('skill_matrix_calculation_runs')->whereNotNull('filters')->get(['id', 'filters']) as $run) {
            $filters = json_decode($run->filters, true);
            if (empty($filters['time_study_types'])) {
                continue;
            }
            $filters['time_study_types'] = array_values(array_unique(array_map(
                fn ($type) => $map[$type] ?? $type,
                (array) $filters['time_study_types']
            )));
            DB::table('skill_matrix_calculation_runs')->where('id', $run->id)->update(['filters' => json_encode($filters)]);
        }
    }

    /** The older code knows only ids 1 and 2; dropping the others instead would widen those templates to everything. */
    private function restoreTemplateConditions(): void
    {
        $rows = DB::table('time_study_template_conditions')
            ->where('field', 'study_type')->whereIn('ref_id', array_keys(self::OLD_CONDITION_IDS))->get();

        foreach ($rows as $row) {
            $oldId = self::OLD_CONDITION_IDS[$row->ref_id];
            $duplicate = DB::table('time_study_template_conditions')
                ->where('time_study_template_version_id', $row->time_study_template_version_id)
                ->where('field', 'study_type')->where('ref_id', $oldId)->exists();
            $query = DB::table('time_study_template_conditions')->where('id', $row->id);
            $duplicate ? $query->delete() : $query->update(['ref_id' => $oldId]);
        }
    }
};
