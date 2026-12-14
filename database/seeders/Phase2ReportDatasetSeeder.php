<?php

namespace Database\Seeders;

use App\Http\Repositories\TimeStudyRepository;
use App\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Test data for the Yamazumi, QCO capacity and Skill progress reports. Each report gets its own team and
 * style, so the figures are not mixed with other studies.
 *
 * Every study is saved the way the app saves one, is marked in `review_note`, and is kept out of the skill
 * matrix. Running it again does nothing while marked studies exist.
 *
 * Run:    php artisan db:seed --class="Database\Seeders\Phase2ReportDatasetSeeder"
 * Remove: php artisan tinker --execute="(new Database\Seeders\Phase2ReportDatasetSeeder)->remove();"
 */
class Phase2ReportDatasetSeeder extends Seeder
{
    private const MARK = 'TEST DATA: Phase 2 reports';
    private const FACTORY = 'Axon Sri Lanka';
    private const LAPS = 8;
    /** Lap to lap variation around the intended cycle time; it averages out to nothing. */
    private const JITTER = [0.98, 1.02, 0.99, 1.01, 0.97, 1.03, 1.0, 1.0];

    private int $factoryId;

    public function run(): void
    {
        if (app()->environment('production')) {
            throw new RuntimeException('Test data must not be seeded in production.');
        }
        if (DB::table('time_studies')->where('review_note', self::MARK)->exists()) {
            $this->command?->warn('The Phase 2 test data is already there. Nothing was added.');

            return;
        }

        $this->factoryId = (int) $this->required(DB::table('factories')->where('name', self::FACTORY)->value('id'), 'factory ' . self::FACTORY);
        Auth::setUser($this->required(User::where('name', 'sysadmin')->first(), 'user sysadmin'));

        DB::transaction(function () {
            $this->yamazumi('TEAM 04', 'DM-ST-008');
            $this->capacity('TEAM 02', 'PGDEMO-02');
            $this->skillProgress('TEAM 03', 'DM-ST-005');
        });

        $this->command?->info('Added ' . DB::table('time_studies')->where('review_note', self::MARK)->count() . ' test studies.');
    }

    /** Deletes only the studies this seeder marked; their laps go with them. */
    public function remove(): int
    {
        return DB::table('time_studies')->where('review_note', self::MARK)->delete();
    }

    /**
     * One operator per operation, except: the longest operation is shared by two, two short neighbours are
     * done by one operator, and the last operation is left untimed.
     */
    private function yamazumi(string $team, string $styleCode): void
    {
        [$styleId, $bulletin, $operators] = $this->line($team, $styleCode);
        $timed = array_slice($bulletin, 0, -1);
        $longest = $this->indexOfLongest($timed);
        $pair = $this->shortestNeighbours($timed, $longest);
        // Efficiency per operator, repeating, so that some stations are comfortable and some are not.
        $efficiency = [92, 68, 84, 76, 58, 88, 72, 95, 64, 80];

        $next = 0;
        $assignments = [];
        foreach ($timed as $i => $step) {
            if ($i === $pair + 1) {
                $assignments[] = [$next - 1, $step];
                continue;
            }
            $assignments[] = [$next++, $step];
            if ($i === $longest) {
                $assignments[] = [$next++, $step];
            }
        }

        foreach ($assignments as [$who, $step]) {
            $cycle = $this->cycleMs($step['smv'], $efficiency[$who % count($efficiency)]);
            foreach (['2026-12-09' => 1.02, '2026-12-10' => 0.98] as $date => $factor) {
                $this->study('yamazumi_study', $date, $styleId, $step['operation_id'], $this->operator($operators, $who), (int) round($cycle * $factor));
            }
        }
    }

    /**
     * A changeover day: one operator per operation, two on the longest, one operator covering two short
     * operations, and the last operation not yet timed.
     */
    private function capacity(string $team, string $styleCode): void
    {
        [$styleId, $bulletin, $operators] = $this->line($team, $styleCode);
        $timed = array_slice($bulletin, 0, -1);
        $longest = $this->indexOfLongest($timed);
        $pair = $this->shortestNeighbours($timed, $longest);
        $efficiency = [85, 62, 74, 90, 55, 70, 80, 66];

        $next = 0;
        foreach ($timed as $i => $step) {
            $who = $i === $pair + 1 ? $next - 1 : $next++;
            $this->study('qco_capacity_study', '2026-12-14', $styleId, $step['operation_id'], $this->operator($operators, $who), $this->cycleMs($step['smv'], $efficiency[$who % count($efficiency)]));
            if ($i === $longest) {
                $second = $next++;
                $this->study('qco_capacity_study', '2026-12-14', $styleId, $step['operation_id'], $this->operator($operators, $second), $this->cycleMs($step['smv'], 72));
            }
        }
    }

    /** Operators followed over five study days: improving, reaching the target, slipping, flat and new. */
    private function skillProgress(string $team, string $styleCode): void
    {
        [$styleId, $bulletin, $operators] = $this->line($team, $styleCode);
        $dates = ['2026-12-01', '2026-12-04', '2026-12-08', '2026-12-11', '2026-12-14'];
        // [operator, bulletin step, efficiency on each study day; null = not studied that day]
        $plan = [
            [0, 0, [45, 55, 66, 78, 93]],
            [1, 1, [62, 68, 71, 74, 76]],
            [2, 2, [72, 68, 63, 60, 57]],
            [3, 3, [null, null, null, null, 50]],
            [4, 4, [60, 61, 59, 60, 60]],
            [0, 5, [52, null, 61, null, 70]],
        ];

        foreach ($plan as [$who, $index, $days]) {
            $step = $this->required($bulletin[$index] ?? null, "operation {$index} of {$styleCode}");
            foreach ($days as $day => $efficiency) {
                if ($efficiency !== null) {
                    $this->study('skill_dev_capacity_study', $dates[$day], $styleId, $step['operation_id'], $this->operator($operators, $who), $this->cycleMs($step['smv'], $efficiency));
                }
            }
        }
    }

    /** @return array{int, array<int,array{operation_id:int,smv:float}>, int[]} style id, bulletin, operator ids */
    private function line(string $team, string $styleCode): array
    {
        $teamId = $this->required(DB::table('teams')->where('factory_id', $this->factoryId)->where('name', $team)->value('id'), "team {$team}");
        $styleId = (int) $this->required(DB::table('styles')->where('style_code', $styleCode)->value('id'), "style {$styleCode}");
        $bulletin = DB::table('style_operations as so')->join('operations as o', 'o.id', '=', 'so.operation_id')
            ->where('so.style_id', $styleId)->where('so.is_active', true)->orderBy('so.sequence_no')
            ->selectRaw('so.operation_id, COALESCE(so.smv, o.smv) as smv')->get()
            ->map(fn ($r) => ['operation_id' => (int) $r->operation_id, 'smv' => (float) $r->smv])->all();
        $operators = DB::table('employees')->where('team_id', $teamId)->where('employee_status', 'Active')->orderBy('id')->pluck('id')->all();
        $this->required(count($bulletin) >= 6 ? true : null, "a bulletin of at least six operations on {$styleCode}");

        return [$styleId, $bulletin, $operators];
    }

    private function operator(array $operators, int $index): int
    {
        return (int) $this->required($operators[$index] ?? null, 'enough operators in the team');
    }

    private function indexOfLongest(array $steps): int
    {
        $smv = array_column($steps, 'smv');

        return array_search(max($smv), $smv, true);
    }

    /** Index of the first of the two neighbouring operations with the least work, avoiding the shared one. */
    private function shortestNeighbours(array $steps, int $avoid): int
    {
        $best = null;
        for ($i = 0; $i < count($steps) - 1; $i++) {
            if ($i === $avoid || $i + 1 === $avoid) {
                continue;
            }
            if ($best === null || $steps[$i]['smv'] + $steps[$i + 1]['smv'] < $steps[$best]['smv'] + $steps[$best + 1]['smv']) {
                $best = $i;
            }
        }

        return $best;
    }

    private function cycleMs(float $smv, int $efficiency): int
    {
        return (int) round($smv * 60000 / ($efficiency / 100));
    }

    private function study(string $type, string $date, int $styleId, int $operationId, int $employeeId, int $cycleMs): void
    {
        $laps = [];
        for ($n = 0; $n < self::LAPS; $n++) {
            $ms = (int) round($cycleMs * self::JITTER[$n]);
            $laps[] = ['lap_no' => $n + 1, 'duration_ms' => $ms, 'down_time_ms' => 0, 'net_ms' => $ms, 'is_excluded' => false];
        }

        $study = TimeStudyRepository::createRec([
            'factory_id' => $this->factoryId, 'study_date' => $date, 'time_study_type' => $type, 'style_id' => $styleId,
            'operation_id' => $operationId, 'employee_id' => $employeeId, 'laps' => $laps,
            'total_down_time_ms' => 0, 'total_hold_ms' => 0, 'total_cycle_ms' => array_sum(array_column($laps, 'duration_ms')),
        ]);

        // Test studies must not move anyone's skill level.
        DB::table('time_studies')->where('id', $study->id)->update(['review_note' => self::MARK, 'counts_in_matrix' => false]);
    }

    private function required(mixed $value, string $what): mixed
    {
        if ($value === null) {
            throw new RuntimeException("Cannot seed the test data: {$what} was not found.");
        }

        return $value;
    }
}
