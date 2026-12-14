<?php

namespace Tests\Support;

use Illuminate\Support\Facades\DB;

/** Inserts a team, with the department and section it requires, without the models' audit hooks. */
class Teams
{
    public static function inFactory(int $factoryId): int
    {
        $code = strtoupper(substr(md5(uniqid('', true)), 0, 8));
        $row = fn (string $table, array $attributes) => DB::table($table)->insertGetId(
            $attributes + ['is_active' => true, 'created_at' => now(), 'updated_at' => now()]
        );
        $departmentId = $row('departments', ['name' => 'Dept '.$code, 'code' => 'D'.$code]);
        $sectionId = $row('sections', ['name' => 'Section '.$code, 'code' => 'S'.$code, 'department_id' => $departmentId]);

        return $row('teams', [
            'name' => 'Team '.$code,
            'code' => 'T'.$code,
            'factory_id' => $factoryId,
            'section_id' => $sectionId,
            'department_id' => $departmentId,
        ]);
    }
}
