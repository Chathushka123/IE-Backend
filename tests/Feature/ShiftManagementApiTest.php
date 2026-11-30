<?php

namespace Tests\Feature;

use App\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use Tests\TestCase;

/** The Shift Management endpoints: shift master, shift details and date-wise shift mapping. */
class ShiftManagementApiTest extends TestCase
{
    use RefreshDatabase;

    private const MONDAY = '2026-02-02';

    private const TUESDAY = '2026-02-03';

    private const WEDNESDAY = '2026-02-04';

    private const SUNDAY = '2026-02-08';

    private int $factoryA;

    private int $factoryB;

    private int $foreignFactory;

    private int $userId;

    private int $reason;

    private array $headers;

    protected function setUp(): void
    {
        parent::setUp();
        // Past dates are locked, so "today" is pinned to before the dates the tests write.
        $this->travelTo(Carbon::parse('2026-01-15 08:00:00', 'UTC'));

        $this->factoryA = $this->makeFactory('A');
        $this->factoryB = $this->makeFactory('B');
        $this->foreignFactory = $this->makeFactory('X');
        $this->userId = $this->insert('users', [
            'name' => 'Planner',
            'email' => 'planner-'.uniqid().'@example.com',
            'password' => bcrypt('Password1'),
            'is_active' => true,
            'common_user_state' => 0,
        ]);
        foreach ([$this->factoryA, $this->factoryB] as $factoryId) {
            $this->insert('factory_user', ['factory_id' => $factoryId, 'user_id' => $this->userId]);
        }
        $this->reason = DB::table('holiday_reasons')->where('name', 'Public Holiday')->value('id');
        $this->headers = ['X-Factory-Ids' => "{$this->factoryA},{$this->factoryB}"];
        $this->signIn();
    }

    private function signIn(): void
    {
        $this->headers['Authorization'] = 'Bearer '.JWTAuth::fromUser(User::find($this->userId));
    }

    /** Moves the clock; the access token is short-lived, so a new one is issued at the new time. */
    private function nowIs(string $utc): void
    {
        $this->travelTo(Carbon::parse($utc, 'UTC'));
        $this->signIn();
    }

    // Fixtures go through the query builder because the models' boot() hooks need Auth::user().
    private function insert(string $table, array $attributes): int
    {
        return DB::table($table)->insertGetId($attributes + ['created_at' => now(), 'updated_at' => now()]);
    }

    private function makeFactory(string $key): int
    {
        return $this->insert('factories', ['name' => "Plant $key", 'code' => "PL-$key", 'is_active' => true]);
    }

    /** A shift working Monday and Tuesday, 08:00–17:00. */
    private function makeShift(string $code = 'GEN', ?int $factoryId = null, array $overrides = []): int
    {
        $shiftId = $this->insert('shifts', $overrides + [
            'factory_id' => $factoryId ?? $this->factoryA,
            'name' => "Shift $code",
            'code' => $code,
            'is_active' => true,
        ]);
        foreach ([1, 2] as $day) {
            $this->insert('shift_details', [
                'shift_id' => $shiftId, 'day_of_week' => $day,
                'start_time' => '08:00', 'end_time' => '17:00', 'overlap_midnight' => false,
            ]);
        }

        return $shiftId;
    }

    private function holiday(string $date, array $overrides = []): void
    {
        $this->insert('factory_holidays', $overrides + [
            'factory_id' => $this->factoryA, 'holiday_date' => $date,
            'holiday_reason_id' => $this->reason, 'is_working' => false,
        ]);
    }

    private function mapping(int $shiftId, string $date, ?int $factoryId = null): int
    {
        return $this->insert('daily_shift_mappings', [
            'factory_id' => $factoryId ?? $this->factoryA, 'shift_date' => $date, 'shift_id' => $shiftId,
            'start_time' => '06:00', 'end_time' => '14:00', 'overlap_midnight' => false,
        ]);
    }

    private function createShift(array $overrides = [])
    {
        return $this->postJson('/api/v1/shifts', $overrides + [
            'factory_id' => $this->factoryA, 'name' => 'General', 'code' => 'GEN',
        ], $this->headers);
    }

    private function updatedAt(int $shiftId): string
    {
        return Carbon::parse(DB::table('shifts')->where('id', $shiftId)->value('updated_at'), 'UTC')->toJSON();
    }

    private function saveWeek(int $shiftId, array $details)
    {
        return $this->putJson("/api/v1/shifts/$shiftId/details", [
            'updated_at' => $this->updatedAt($shiftId), 'details' => $details,
        ], $this->headers);
    }

    private function day(int $day, string $start = '08:00', string $end = '17:00', bool $overlap = false): array
    {
        return ['day_of_week' => $day, 'start_time' => $start, 'end_time' => $end, 'overlap_midnight' => $overlap];
    }

    private function autoMap(array $shiftIds, array $dates, array $overrides = [])
    {
        return $this->postJson('/api/v1/dailyShiftMappings/autoMap', $overrides + [
            'factory_id' => $this->factoryA, 'shift_ids' => $shiftIds, 'dates' => $dates,
        ], $this->headers);
    }

    private function mapDay(int $shiftId, string $date, array $overrides = [])
    {
        return $this->postJson('/api/v1/dailyShiftMappings', $overrides + [
            'factory_id' => $this->factoryA, 'shift_id' => $shiftId, 'shift_date' => $date,
            'start_time' => '08:00', 'end_time' => '12:00', 'overlap_midnight' => false,
        ], $this->headers);
    }

    private function mappedDates(): array
    {
        return DB::table('daily_shift_mappings')->orderBy('shift_date')->pluck('shift_date')->all();
    }

    // ─── Shift master ────────────────────────────────────────────────────────

    public function test_creates_a_shift_for_a_factory_and_records_who(): void
    {
        $this->createShift()
            ->assertStatus(200)
            ->assertJsonPath('data.code', 'GEN')
            ->assertJsonPath('data.is_active', true)
            ->assertJsonPath('data.details', []);

        $this->assertDatabaseHas('shifts', ['code' => 'GEN', 'created_by_id' => $this->userId]);
    }

    public function test_name_and_code_are_unique_within_a_factory_only(): void
    {
        $this->createShift()->assertStatus(200);

        $this->createShift(['name' => 'Other'])->assertStatus(400);
        $this->createShift(['code' => 'OTH'])->assertStatus(400);
        $this->createShift(['factory_id' => $this->factoryB])->assertStatus(200);
    }

    public static function invalidShifts(): array
    {
        return [
            'no name' => [['name' => '']],
            'no code' => [['code' => '']],
            'long code' => [['code' => str_repeat('A', 21)]],
            'unknown factory' => [['factory_id' => 999999]],
        ];
    }

    /** @dataProvider invalidShifts */
    public function test_rejects_an_invalid_shift(array $overrides): void
    {
        $this->createShift($overrides)->assertStatus(400);

        $this->assertSame(0, DB::table('shifts')->count());
    }

    public function test_cannot_create_or_see_shifts_of_another_users_factory(): void
    {
        $this->createShift(['factory_id' => $this->foreignFactory])->assertStatus(400);
        $foreign = $this->makeShift('FRG', $this->foreignFactory);

        $this->getJson("/api/v1/shifts?factory_id={$this->foreignFactory}", $this->headers)->assertStatus(400);
        $this->deleteJson("/api/v1/shifts/$foreign", [], $this->headers)->assertStatus(404);
    }

    public function test_lists_a_factorys_shifts_with_their_days(): void
    {
        $this->makeShift('GEN');
        $this->makeShift('OTH', $this->factoryB);

        $this->getJson("/api/v1/shifts?factory_id={$this->factoryA}", $this->headers)
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonCount(2, 'data.0.details')
            ->assertJsonPath('data.0.details.0.start_time', '08:00');
    }

    public function test_updates_a_shift_without_moving_it_to_another_factory(): void
    {
        $shift = $this->makeShift();

        $this->putJson("/api/v1/shifts/$shift", [
            'name' => 'Day', 'code' => 'DAY', 'is_active' => false,
            'factory_id' => $this->factoryB, 'updated_at' => $this->updatedAt($shift),
        ], $this->headers)->assertStatus(200)->assertJsonPath('data.factory_id', $this->factoryA);

        $this->assertDatabaseHas('shifts', ['id' => $shift, 'code' => 'DAY', 'is_active' => false]);
    }

    public function test_rejects_a_stale_shift_update(): void
    {
        $shift = $this->makeShift();

        $this->putJson("/api/v1/shifts/$shift", [
            'name' => 'Day', 'code' => 'DAY', 'updated_at' => '2020-01-01T00:00:00Z',
        ], $this->headers)->assertStatus(400);
    }

    public function test_deletes_an_unused_shift_with_its_days(): void
    {
        $shift = $this->makeShift();

        $this->deleteJson("/api/v1/shifts/$shift", [], $this->headers)->assertStatus(200);

        $this->assertSame(0, DB::table('shift_details')->count());
    }

    public function test_keeps_a_shift_that_is_mapped_to_a_date(): void
    {
        $shift = $this->makeShift();
        $this->mapping($shift, self::MONDAY);

        $this->deleteJson("/api/v1/shifts/$shift", [], $this->headers)->assertStatus(400);

        $this->assertDatabaseHas('shifts', ['id' => $shift]);
    }

    // ─── Shift details ───────────────────────────────────────────────────────

    public function test_saving_the_week_adds_changes_and_removes_days(): void
    {
        $shift = $this->makeShift();

        $this->saveWeek($shift, [$this->day(2, '09:00', '18:00'), $this->day(6, '22:00', '06:00', true)])
            ->assertStatus(200)
            ->assertJsonCount(2, 'data.details')
            ->assertJsonPath('data.details.0.start_time', '09:00')
            ->assertJsonPath('data.details.1.overlap_midnight', true);

        $this->assertSame([2, 6], DB::table('shift_details')->orderBy('day_of_week')->pluck('day_of_week')->map('intval')->all());
    }

    public function test_an_empty_week_removes_every_day(): void
    {
        $shift = $this->makeShift();

        $this->saveWeek($shift, [])->assertStatus(200);

        $this->assertSame(0, DB::table('shift_details')->count());
    }

    public static function invalidDays(): array
    {
        return [
            'ends before start without overlap' => [['start_time' => '17:00', 'end_time' => '08:00']],
            'ends after start with overlap' => [['overlap_midnight' => true]],
            'zero length' => [['end_time' => '08:00']],
            'zero length overnight' => [['end_time' => '08:00', 'overlap_midnight' => true]],
            'bad time' => [['start_time' => '8am']],
            'day zero' => [['day_of_week' => 0]],
            'day eight' => [['day_of_week' => 8]],
        ];
    }

    /** @dataProvider invalidDays */
    public function test_rejects_an_invalid_day_and_keeps_the_saved_week(array $overrides): void
    {
        $shift = $this->makeShift();

        $this->saveWeek($shift, [array_merge($this->day(3), $overrides)])->assertStatus(400);

        $this->assertSame(2, DB::table('shift_details')->count());
    }

    public function test_rejects_a_day_listed_twice(): void
    {
        $this->saveWeek($this->makeShift(), [$this->day(3), $this->day(3)])->assertStatus(400);
    }

    // ─── Auto mapping ────────────────────────────────────────────────────────

    public function test_maps_each_date_with_the_times_of_its_weekday(): void
    {
        $shift = $this->makeShift();
        DB::table('shift_details')->where('shift_id', $shift)->where('day_of_week', 2)
            ->update(['start_time' => '22:00', 'end_time' => '06:00', 'overlap_midnight' => true]);

        $this->autoMap([$shift], [self::MONDAY, self::TUESDAY, self::WEDNESDAY])
            ->assertStatus(200)
            ->assertJsonPath('data.created', 2)
            ->assertJsonPath('data.no_detail', 1);

        $this->getJson("/api/v1/dailyShiftMappings?factory_id={$this->factoryA}&year=2026", $this->headers)
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.shift_date', self::MONDAY)
            ->assertJsonPath('data.0.start_time', '08:00')
            ->assertJsonPath('data.1.start_time', '22:00')
            ->assertJsonPath('data.1.overlap_midnight', true);
        $this->assertDatabaseHas('daily_shift_mappings', ['shift_date' => self::MONDAY, 'created_by_id' => $this->userId]);
    }

    public function test_maps_several_shifts_onto_the_same_date(): void
    {
        $this->autoMap([$this->makeShift('A'), $this->makeShift('B')], [self::MONDAY])
            ->assertJsonPath('data.created', 2);
    }

    public function test_never_auto_maps_a_holiday_of_any_kind(): void
    {
        $shift = $this->makeShift();
        $this->holiday(self::MONDAY);
        $this->holiday(self::TUESDAY, ['work_start_time' => '08:00', 'work_end_time' => '12:00']);
        $this->holiday('2026-02-09', ['is_working' => true]);

        $this->autoMap([$shift], [self::MONDAY, self::TUESDAY, '2026-02-09', '2026-02-10'])
            ->assertJsonPath('data.full_holidays', 1)
            ->assertJsonPath('data.manual_holidays', 2)
            ->assertJsonPath('data.created', 1);

        $this->assertSame(['2026-02-10'], $this->mappedDates());
    }

    public function test_ignores_a_holiday_on_the_last_selected_date(): void
    {
        $shift = $this->makeShift();
        $this->holiday(self::TUESDAY.' 00:00:00');

        $this->autoMap([$shift], [self::MONDAY, self::TUESDAY])->assertJsonPath('data.full_holidays', 1);
    }

    public function test_another_factorys_holiday_does_not_apply(): void
    {
        $shift = $this->makeShift();
        $this->holiday(self::MONDAY, ['factory_id' => $this->factoryB]);

        $this->autoMap([$shift], [self::MONDAY])->assertJsonPath('data.created', 1);
    }

    public function test_never_maps_past_dates_but_does_map_today(): void
    {
        $this->nowIs(self::TUESDAY.' 08:00:00');
        $shift = $this->makeShift();

        $this->autoMap([$shift], [self::MONDAY, self::TUESDAY])
            ->assertJsonPath('data.past', 1)
            ->assertJsonPath('data.created', 1);

        $this->assertSame([self::TUESDAY], $this->mappedDates());
    }

    public function test_today_follows_the_requests_timezone(): void
    {
        // 20:00 UTC on Monday is already Tuesday in Colombo.
        $this->nowIs(self::MONDAY.' 20:00:00');
        $this->headers['X-Timezone'] = 'Asia/Colombo';

        $this->autoMap([$this->makeShift()], [self::MONDAY])->assertJsonPath('data.past', 1);
    }

    public function test_keeps_existing_mappings_unless_asked_to_replace_them(): void
    {
        $shift = $this->makeShift();
        $this->mapping($shift, self::MONDAY);

        $this->autoMap([$shift], [self::MONDAY])->assertJsonPath('data.skipped', 1);
        $this->assertDatabaseHas('daily_shift_mappings', ['start_time' => '06:00']);

        $this->autoMap([$shift], [self::MONDAY], ['replace_existing' => true])->assertJsonPath('data.replaced', 1);
        $this->assertSame(1, DB::table('daily_shift_mappings')->count());
        $this->assertDatabaseMissing('daily_shift_mappings', ['start_time' => '06:00']);
    }

    public function test_editing_a_shift_leaves_mapped_dates_alone(): void
    {
        $shift = $this->makeShift();
        $this->autoMap([$shift], [self::MONDAY]);

        $this->saveWeek($shift, [$this->day(1, '10:00', '19:00')])->assertStatus(200);

        $this->getJson("/api/v1/dailyShiftMappings?factory_id={$this->factoryA}&year=2026", $this->headers)
            ->assertJsonPath('data.0.start_time', '08:00');
    }

    public function test_maps_a_whole_year_in_one_request(): void
    {
        $this->nowIs('2025-12-31 08:00:00');
        $shifts = [$this->makeShift('A'), $this->makeShift('B')];
        $dates = [];
        for ($date = Carbon::create(2026, 1, 1); $date->year === 2026; $date->addDay()) {
            $dates[] = $date->toDateString();
        }

        // 2026 has 52 Mondays and 52 Tuesdays.
        $this->autoMap($shifts, $dates)->assertStatus(200)->assertJsonPath('data.created', 208);
    }

    public function test_rejects_inactive_or_other_factorys_shifts(): void
    {
        $inactive = $this->makeShift('OLD', null, ['is_active' => false]);
        $other = $this->makeShift('OTH', $this->factoryB);

        $this->autoMap([$inactive], [self::MONDAY])->assertStatus(400);
        $this->autoMap([$other], [self::MONDAY])->assertStatus(400);

        $this->assertSame([], $this->mappedDates());
    }

    public static function invalidSelections(): array
    {
        return [
            'no dates' => [['dates' => []]],
            'no shifts' => [['shift_ids' => []]],
            'bad date' => [['dates' => ['2026-02-30']]],
            'repeated date' => [['dates' => [self::MONDAY, self::MONDAY]]],
            'too many dates' => [['dates' => array_fill(0, 367, self::MONDAY)]],
        ];
    }

    /** @dataProvider invalidSelections */
    public function test_rejects_an_invalid_selection(array $overrides): void
    {
        $this->autoMap([$this->makeShift()], [self::MONDAY], $overrides)->assertStatus(400);
    }

    // ─── Manual mapping ──────────────────────────────────────────────────────

    public function test_maps_a_part_day_holiday_by_hand_with_its_own_times(): void
    {
        $shift = $this->makeShift();
        $this->holiday(self::SUNDAY, ['work_start_time' => '08:00', 'work_end_time' => '12:00']);

        $this->mapDay($shift, self::SUNDAY)->assertStatus(200)->assertJsonPath('data.end_time', '12:00');
    }

    public function test_a_shift_is_mapped_to_a_date_only_once(): void
    {
        $shift = $this->makeShift();
        $this->mapDay($shift, self::MONDAY)->assertStatus(200);

        $this->mapDay($shift, self::MONDAY)->assertStatus(400);
    }

    public function test_rejects_a_manual_mapping_that_breaks_the_rules(): void
    {
        $shift = $this->makeShift();

        $this->mapDay($shift, '2026-01-14')->assertStatus(400);
        $this->mapDay($shift, self::MONDAY, ['end_time' => '07:00'])->assertStatus(400);
        $this->mapDay($shift, self::MONDAY, ['factory_id' => $this->factoryB])->assertStatus(400);
        $this->mapDay($shift, self::MONDAY, ['factory_id' => $this->foreignFactory])->assertStatus(400);

        $this->assertSame([], $this->mappedDates());
    }

    public function test_changes_the_times_of_a_mapped_date(): void
    {
        $id = $this->mapDay($this->makeShift(), self::MONDAY)->json('data.id');
        $updatedAt = $this->getJson("/api/v1/dailyShiftMappings?factory_id={$this->factoryA}&year=2026", $this->headers)
            ->json('data.0.updated_at');
        $change = ['start_time' => '20:00', 'end_time' => '04:00', 'overlap_midnight' => true];

        $this->putJson("/api/v1/dailyShiftMappings/$id", $change + ['updated_at' => '2020-01-01T00:00:00Z'], $this->headers)
            ->assertStatus(400);
        $this->putJson("/api/v1/dailyShiftMappings/$id", $change + ['updated_at' => $updatedAt], $this->headers)
            ->assertStatus(200)
            ->assertJsonPath('data.start_time', '20:00');
    }

    public function test_past_mappings_cannot_be_changed_or_removed(): void
    {
        $id = $this->mapping($this->makeShift(), '2026-01-05');

        $this->putJson("/api/v1/dailyShiftMappings/$id", [
            'start_time' => '08:00', 'end_time' => '09:00', 'overlap_midnight' => false, 'updated_at' => now()->toJSON(),
        ], $this->headers)->assertStatus(400);
        $this->deleteJson("/api/v1/dailyShiftMappings/$id", [], $this->headers)->assertStatus(400);

        $this->assertSame(['2026-01-05'], $this->mappedDates());
    }

    public function test_removes_a_mapping(): void
    {
        $id = $this->mapping($this->makeShift(), self::MONDAY);

        $this->deleteJson("/api/v1/dailyShiftMappings/$id", [], $this->headers)->assertStatus(200);

        $this->assertSame([], $this->mappedDates());
    }

    public function test_bulk_remove_spares_past_dates_other_shifts_and_other_dates(): void
    {
        $first = $this->makeShift('A');
        $second = $this->makeShift('B');
        foreach (['2026-01-05', self::MONDAY, self::TUESDAY] as $date) {
            $this->mapping($first, $date);
        }
        $this->mapping($second, self::MONDAY);

        $this->postJson('/api/v1/dailyShiftMappings/bulkRemove', [
            'factory_id' => $this->factoryA, 'dates' => ['2026-01-05', self::MONDAY], 'shift_ids' => [$first],
        ], $this->headers)->assertStatus(200)->assertJsonPath('data.removed', 1);

        $this->assertSame(['2026-01-05', self::MONDAY, self::TUESDAY], $this->mappedDates());
    }

    public function test_bulk_remove_without_shifts_clears_the_selected_dates(): void
    {
        $this->mapping($this->makeShift('A'), self::MONDAY);
        $this->mapping($this->makeShift('B'), self::MONDAY);

        $this->postJson('/api/v1/dailyShiftMappings/bulkRemove', [
            'factory_id' => $this->factoryA, 'dates' => [self::MONDAY],
        ], $this->headers)->assertJsonPath('data.removed', 2);
    }

    public function test_the_screen_is_registered(): void
    {
        $screenId = DB::table('screens')->where('screen_code', 'ie/shift-management')->value('id');

        $this->assertNotNull($screenId);
    }

    public function test_requires_a_signed_in_user(): void
    {
        $this->getJson("/api/v1/shifts?factory_id={$this->factoryA}")->assertStatus(401);
        $this->postJson('/api/v1/dailyShiftMappings/autoMap', [])->assertStatus(401);
    }
}
