<?php

namespace Tests\Feature;

use App\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use Tests\TestCase;

/** The Holiday Calendar endpoints: marking, editing, weekday bulk actions, factory copy and reasons. */
class FactoryHolidayApiTest extends TestCase
{
    use RefreshDatabase;

    private int $factoryA;

    private int $factoryB;

    private int $foreignFactory;

    private int $userId;

    private int $weeklyOff;

    private int $publicHoliday;

    private array $headers;

    protected function setUp(): void
    {
        parent::setUp();
        // Past dates are locked, so "today" is pinned to before the dates the tests write.
        $this->travelTo(Carbon::parse('2026-01-01 08:00:00', 'UTC'));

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
        // Seeded by the migration.
        $this->weeklyOff = DB::table('holiday_reasons')->where('name', 'Weekly Off')->value('id');
        $this->publicHoliday = DB::table('holiday_reasons')->where('name', 'Public Holiday')->value('id');
        $this->headers = [
            'Authorization' => 'Bearer '.JWTAuth::fromUser(User::find($this->userId)),
            'X-Factory-Ids' => "{$this->factoryA},{$this->factoryB}",
        ];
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

    private function mark(array $overrides = [])
    {
        return $this->postJson('/api/v1/factoryHolidays', $overrides + [
            'factory_id' => $this->factoryA,
            'holiday_date' => '2026-02-04',
            'holiday_reason_id' => $this->publicHoliday,
        ], $this->headers);
    }

    private function listHolidays(array $factoryIds, int $year = 2026)
    {
        return $this->getJson('/api/v1/factoryHolidays?'.http_build_query(['year' => $year, 'factory_ids' => $factoryIds]), $this->headers);
    }

    private function holidayCount(int $factoryId): int
    {
        return DB::table('factory_holidays')->where('factory_id', $factoryId)->count();
    }

    private function bulk(string $action, array $payload)
    {
        return $this->postJson("/api/v1/factoryHolidays/$action", $payload + [
            'factory_id' => $this->factoryA,
            'year' => 2026,
        ], $this->headers);
    }

    private function copyToB(array $payload = [])
    {
        return $this->postJson('/api/v1/factoryHolidays/copy', $payload + [
            'source_factory_id' => $this->factoryA,
            'target_factory_ids' => [$this->factoryB],
            'year' => 2026,
        ], $this->headers);
    }

    public function test_marks_a_full_day_holiday_by_default(): void
    {
        $this->mark(['remark' => 'Independence Day'])
            ->assertStatus(200)
            ->assertJsonPath('data.holiday_date', '2026-02-04')
            ->assertJsonPath('data.work_start_time', null)
            ->assertJsonPath('data.work_end_time', null)
            ->assertJsonPath('data.is_working', false)
            ->assertJsonPath('data.remark', 'Independence Day')
            ->assertJsonPath('data.holiday_reason.name', 'Public Holiday');
    }

    public function test_stores_a_working_period_for_a_partial_holiday(): void
    {
        $this->mark(['work_start_time' => '08:00', 'work_end_time' => '12:30'])
            ->assertStatus(200)
            ->assertJsonPath('data.work_start_time', '08:00')
            ->assertJsonPath('data.work_end_time', '12:30');
    }

    public static function invalidDetails(): array
    {
        return [
            'no reason' => [['holiday_reason_id' => null]],
            'unknown reason' => [['holiday_reason_id' => 999999]],
            'start without end' => [['work_start_time' => '08:00']],
            'end without start' => [['work_end_time' => '12:00']],
            'end before start' => [['work_start_time' => '12:00', 'work_end_time' => '08:00']],
            'zero length' => [['work_start_time' => '08:00', 'work_end_time' => '08:00']],
            'bad time' => [['work_start_time' => '8am', 'work_end_time' => '12:00']],
            'bad date' => [['holiday_date' => '2026-02-30']],
            'long remark' => [['remark' => str_repeat('a', 501)]],
        ];
    }

    /** @dataProvider invalidDetails */
    public function test_rejects_invalid_details(array $overrides): void
    {
        $this->mark($overrides)->assertStatus(400);

        $this->assertSame(0, $this->holidayCount($this->factoryA));
    }

    public function test_rejects_an_inactive_reason_for_a_new_holiday(): void
    {
        DB::table('holiday_reasons')->where('id', $this->publicHoliday)->update(['is_active' => false]);

        $this->mark()->assertStatus(400)->assertJsonPath('message', '{"err":["Select an active holiday reason."]}');
    }

    public function test_a_date_can_be_marked_only_once_per_factory(): void
    {
        $this->mark()->assertStatus(200);

        $this->mark()->assertStatus(400);
        $this->mark(['factory_id' => $this->factoryB])->assertStatus(200);
    }

    public function test_marks_the_holiday_as_worked_and_changes_its_hours(): void
    {
        $holiday = $this->mark()->json('data');

        $this->putJson("/api/v1/factoryHolidays/{$holiday['id']}", [
            'holiday_reason_id' => $this->weeklyOff,
            'work_start_time' => '09:00',
            'work_end_time' => '13:00',
            'is_working' => true,
            'updated_at' => $holiday['updated_at'],
        ], $this->headers)
            ->assertStatus(200)
            ->assertJsonPath('data.is_working', true)
            ->assertJsonPath('data.work_start_time', '09:00')
            ->assertJsonPath('data.holiday_reason.name', 'Weekly Off');
    }

    public function test_an_update_without_hours_makes_it_a_full_day_again(): void
    {
        $holiday = $this->mark(['work_start_time' => '08:00', 'work_end_time' => '12:00'])->json('data');

        $this->putJson("/api/v1/factoryHolidays/{$holiday['id']}", [
            'holiday_reason_id' => $this->publicHoliday,
            'is_working' => false,
            'updated_at' => $holiday['updated_at'],
        ], $this->headers)->assertStatus(200)->assertJsonPath('data.work_start_time', null);
    }

    public function test_an_inactive_reason_already_on_a_holiday_can_be_kept(): void
    {
        $holiday = $this->mark()->json('data');
        DB::table('holiday_reasons')->where('id', $this->publicHoliday)->update(['is_active' => false]);

        $this->putJson("/api/v1/factoryHolidays/{$holiday['id']}", [
            'holiday_reason_id' => $this->publicHoliday,
            'is_working' => true,
            'updated_at' => $holiday['updated_at'],
        ], $this->headers)->assertStatus(200);
    }

    public function test_rejects_a_stale_update(): void
    {
        $holiday = $this->mark()->json('data');

        $this->putJson("/api/v1/factoryHolidays/{$holiday['id']}", [
            'holiday_reason_id' => $this->publicHoliday,
            'is_working' => true,
            'updated_at' => '2020-01-01T00:00:00.000000Z',
        ], $this->headers)->assertStatus(400);

        $this->assertDatabaseHas('factory_holidays', ['id' => $holiday['id'], 'is_working' => false]);
    }

    public function test_unmarks_a_holiday(): void
    {
        $id = $this->mark()->json('data.id');

        $this->deleteJson("/api/v1/factoryHolidays/$id", [], $this->headers)->assertStatus(200);

        $this->assertSame(0, $this->holidayCount($this->factoryA));
    }

    public function test_cannot_read_or_write_a_factory_outside_the_callers_scope(): void
    {
        $this->mark(['factory_id' => $this->foreignFactory])->assertStatus(400);
        $this->listHolidays([$this->foreignFactory])->assertStatus(400);
        $this->bulk('bulkMark', ['factory_id' => $this->foreignFactory, 'weekdays' => [7], 'holiday_reason_id' => $this->weeklyOff])->assertStatus(400);
        $this->mark();
        $this->copyToB(['target_factory_ids' => [$this->foreignFactory]])->assertStatus(400);

        $this->assertSame(0, $this->holidayCount($this->foreignFactory));
    }

    public function test_another_factorys_holiday_cannot_be_deleted(): void
    {
        $id = $this->insert('factory_holidays', [
            'factory_id' => $this->foreignFactory,
            'holiday_date' => '2026-02-04',
            'holiday_reason_id' => $this->publicHoliday,
        ]);

        $this->deleteJson("/api/v1/factoryHolidays/$id", [], $this->headers)->assertStatus(404);

        $this->assertSame(1, $this->holidayCount($this->foreignFactory));
    }

    public function test_lists_only_the_requested_factory_and_year_in_date_order(): void
    {
        $this->mark(['holiday_date' => '2026-12-31']);
        $this->mark(['holiday_date' => '2026-01-01']);
        $this->mark(['holiday_date' => '2027-01-01']);
        $this->mark(['factory_id' => $this->factoryB]);

        $this->listHolidays([$this->factoryA])
            ->assertStatus(200)
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.holiday_date', '2026-01-01')
            ->assertJsonPath('data.1.holiday_date', '2026-12-31');
    }

    public function test_marks_every_selected_weekday_of_the_year(): void
    {
        // 2026 has 52 Saturdays and 52 Sundays.
        $this->bulk('bulkMark', ['weekdays' => [6, 7], 'holiday_reason_id' => $this->weeklyOff])
            ->assertStatus(200)
            ->assertJsonPath('data', ['created' => 104, 'replaced' => 0, 'skipped' => 0]);

        $this->assertDatabaseHas('factory_holidays', ['holiday_date' => '2026-01-03', 'created_by_id' => $this->userId]);
        $this->assertDatabaseMissing('factory_holidays', ['holiday_date' => '2026-01-05']);
    }

    public function test_bulk_mark_keeps_existing_holidays_unless_asked_to_replace(): void
    {
        $id = $this->mark(['holiday_date' => '2026-01-04'])->json('data.id');

        $this->bulk('bulkMark', ['weekdays' => [7], 'holiday_reason_id' => $this->weeklyOff])
            ->assertJsonPath('data', ['created' => 51, 'replaced' => 0, 'skipped' => 1]);
        $this->assertDatabaseHas('factory_holidays', ['id' => $id, 'holiday_reason_id' => $this->publicHoliday]);

        $this->bulk('bulkMark', [
            'weekdays' => [7],
            'holiday_reason_id' => $this->weeklyOff,
            'work_start_time' => '08:00',
            'work_end_time' => '12:00',
            'replace_existing' => true,
        ])->assertJsonPath('data', ['created' => 0, 'replaced' => 52, 'skipped' => 0]);
        $this->assertDatabaseHas('factory_holidays', ['id' => $id, 'holiday_reason_id' => $this->weeklyOff, 'work_end_time' => '12:00:00']);
        $this->assertSame(52, $this->holidayCount($this->factoryA));
    }

    public function test_bulk_mark_needs_a_reason_and_a_valid_weekday(): void
    {
        $this->bulk('bulkMark', ['weekdays' => [7]])->assertStatus(400);
        $this->bulk('bulkMark', ['weekdays' => [8], 'holiday_reason_id' => $this->weeklyOff])->assertStatus(400);
        $this->bulk('bulkMark', ['weekdays' => [], 'holiday_reason_id' => $this->weeklyOff])->assertStatus(400);
    }

    public function test_removes_the_selected_weekdays_for_that_factory_and_year_only(): void
    {
        $this->mark(['holiday_date' => '2026-01-04']); // Sunday
        $this->mark(['holiday_date' => '2026-01-05']); // Monday
        $this->mark(['holiday_date' => '2027-01-03']); // Sunday, other year
        $this->mark(['holiday_date' => '2026-01-04', 'factory_id' => $this->factoryB]);

        $this->bulk('bulkRemove', ['weekdays' => [7]])->assertStatus(200)->assertJsonPath('data.removed', 1);

        $this->assertSame(2, $this->holidayCount($this->factoryA));
        $this->assertSame(1, $this->holidayCount($this->factoryB));
    }

    public function test_bulk_remove_can_be_limited_to_one_reason(): void
    {
        $this->mark(['holiday_date' => '2026-01-04', 'holiday_reason_id' => $this->publicHoliday]);
        $this->mark(['holiday_date' => '2026-01-11', 'holiday_reason_id' => $this->weeklyOff]);

        $this->bulk('bulkRemove', ['weekdays' => [7], 'holiday_reason_id' => $this->weeklyOff])->assertJsonPath('data.removed', 1);

        $this->assertDatabaseHas('factory_holidays', ['holiday_date' => '2026-01-04']);
    }

    public function test_copies_a_years_holidays_to_another_factory_without_the_working_mark(): void
    {
        $this->mark(['work_start_time' => '08:00', 'work_end_time' => '12:00', 'remark' => 'Half']);
        DB::table('factory_holidays')->update(['is_working' => true]);

        $this->copyToB()->assertStatus(200)->assertJsonPath('data', ['created' => 1, 'replaced' => 0, 'skipped' => 0]);

        $this->assertDatabaseHas('factory_holidays', [
            'factory_id' => $this->factoryB,
            'holiday_date' => '2026-02-04',
            'work_start_time' => '08:00:00',
            'remark' => 'Half',
            'is_working' => false,
        ]);
    }

    public function test_copy_can_include_the_working_mark(): void
    {
        $this->mark();
        DB::table('factory_holidays')->update(['is_working' => true]);

        $this->copyToB(['copy_working_mark' => true])->assertStatus(200);

        $this->assertDatabaseHas('factory_holidays', ['factory_id' => $this->factoryB, 'is_working' => true]);
    }

    public function test_copy_skips_or_replaces_dates_the_target_already_has(): void
    {
        $this->mark();
        $this->mark(['factory_id' => $this->factoryB, 'holiday_reason_id' => $this->weeklyOff]);

        $this->copyToB()->assertJsonPath('data', ['created' => 0, 'replaced' => 0, 'skipped' => 1]);
        $this->assertDatabaseHas('factory_holidays', ['factory_id' => $this->factoryB, 'holiday_reason_id' => $this->weeklyOff]);

        $this->copyToB(['replace_existing' => true])->assertJsonPath('data', ['created' => 0, 'replaced' => 1, 'skipped' => 0]);
        $this->assertDatabaseHas('factory_holidays', ['factory_id' => $this->factoryB, 'holiday_reason_id' => $this->publicHoliday]);
    }

    public function test_copy_rejects_the_source_as_a_target_and_an_empty_source(): void
    {
        $this->copyToB()->assertStatus(400);

        $this->mark();
        $this->copyToB(['target_factory_ids' => [$this->factoryA]])->assertStatus(400);
    }

    private function masterDetails(array $body)
    {
        return $this->postJson('/api/v1/masterDetails', ['HolidayReason' => $body], $this->headers);
    }

    public function test_reasons_are_unique(): void
    {
        $this->masterDetails(['CRE' => [['name' => 'Poya Day', 'is_active' => true]]])->assertStatus(200);
        $this->masterDetails(['CRE' => [['name' => 'Poya Day', 'is_active' => true]]])->assertStatus(400);
    }

    public function test_a_reason_in_use_cannot_be_deleted_but_an_unused_one_can(): void
    {
        $this->mark();

        $this->masterDetails(['DEL' => [$this->publicHoliday]])->assertStatus(400);
        $this->masterDetails(['DEL' => [$this->weeklyOff]])->assertStatus(200);

        $this->assertDatabaseHas('holiday_reasons', ['id' => $this->publicHoliday]);
        $this->assertDatabaseMissing('holiday_reasons', ['id' => $this->weeklyOff]);
    }

    /** Moves "today" on and returns fresh auth, since the original token has expired by then. */
    private function onDate(string $dateTime, array $headers = []): void
    {
        $this->travelTo(Carbon::parse($dateTime, 'UTC'));
        $this->headers = $headers + [
            'Authorization' => 'Bearer '.JWTAuth::fromUser(User::find($this->userId)),
        ] + $this->headers;
    }

    private const LOCKED = '{"err":["Past dates are locked. Holidays can only be changed from today onwards."]}';

    public function test_a_past_date_cannot_be_marked_but_today_can(): void
    {
        $this->onDate('2026-03-10 08:00:00');

        $this->mark(['holiday_date' => '2026-03-09'])->assertStatus(400)->assertJsonPath('message', self::LOCKED);
        $this->mark(['holiday_date' => '2026-03-10'])->assertStatus(200);

        $this->assertSame(1, $this->holidayCount($this->factoryA));
    }

    public function test_a_past_holiday_cannot_be_edited_or_unmarked(): void
    {
        $holiday = $this->mark(['holiday_date' => '2026-02-04'])->json('data');
        $this->onDate('2026-02-05 08:00:00');

        $this->putJson("/api/v1/factoryHolidays/{$holiday['id']}", [
            'holiday_reason_id' => $this->publicHoliday,
            'is_working' => true,
            'updated_at' => $holiday['updated_at'],
        ], $this->headers)->assertStatus(400)->assertJsonPath('message', self::LOCKED);
        $this->deleteJson("/api/v1/factoryHolidays/{$holiday['id']}", [], $this->headers)->assertStatus(400);

        $this->assertDatabaseHas('factory_holidays', ['id' => $holiday['id'], 'is_working' => false]);
    }

    public function test_today_is_the_date_in_the_users_timezone(): void
    {
        // 20:00 UTC on 9 March is already 10 March in Colombo.
        $this->onDate('2026-03-09 20:00:00', ['X-Timezone' => 'Asia/Colombo']);

        $this->mark(['holiday_date' => '2026-03-09'])->assertStatus(400);
        $this->mark(['holiday_date' => '2026-03-10'])->assertStatus(200);
    }

    public function test_weekday_marking_and_removing_leave_past_dates_alone(): void
    {
        $this->mark(['holiday_date' => '2026-01-04']); // a Sunday that will be in the past
        $this->onDate('2026-12-01 08:00:00');

        // Sundays left in 2026: 6, 13, 20 and 27 December.
        $this->bulk('bulkMark', ['weekdays' => [7], 'holiday_reason_id' => $this->weeklyOff, 'replace_existing' => true])
            ->assertJsonPath('data', ['created' => 4, 'replaced' => 0, 'skipped' => 0]);
        $this->bulk('bulkRemove', ['weekdays' => [7]])->assertJsonPath('data.removed', 4);

        $this->assertSame(1, $this->holidayCount($this->factoryA));
        $this->assertDatabaseHas('factory_holidays', ['holiday_date' => '2026-01-04', 'holiday_reason_id' => $this->publicHoliday]);
    }

    public function test_copy_takes_only_upcoming_holidays_and_never_rewrites_the_past(): void
    {
        $this->mark(['holiday_date' => '2026-02-04']);
        $this->mark(['holiday_date' => '2026-05-01']);
        $this->mark(['holiday_date' => '2026-02-04', 'factory_id' => $this->factoryB, 'holiday_reason_id' => $this->weeklyOff]);
        $this->onDate('2026-03-10 08:00:00');

        $this->copyToB(['replace_existing' => true])->assertJsonPath('data', ['created' => 1, 'replaced' => 0, 'skipped' => 0]);

        $this->assertDatabaseHas('factory_holidays', [
            'factory_id' => $this->factoryB,
            'holiday_date' => '2026-02-04',
            'holiday_reason_id' => $this->weeklyOff,
        ]);
    }

    public function test_copy_refuses_when_only_past_holidays_exist(): void
    {
        $this->mark(['holiday_date' => '2026-02-04']);
        $this->onDate('2026-03-10 08:00:00');

        $this->copyToB()->assertStatus(400);

        $this->assertSame(0, $this->holidayCount($this->factoryB));
    }

    public function test_the_screen_is_registered_for_the_menu(): void
    {
        $this->assertDatabaseHas('screens', ['screen_name' => 'Holiday Calendar', 'screen_code' => 'ie/holiday-calendar']);
    }
}
