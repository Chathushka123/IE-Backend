<?php

namespace Tests\Feature;

use App\Support\FactoryContext;
use App\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use Tests\TestCase;

class TimeStudyLineTimingApiTest extends TestCase
{
    use RefreshDatabase;

    public function testTheLineTimingsEndpointRequiresAuthentication()
    {
        $this->getJson('/api/v1/timeStudies/lineTimings')->assertStatus(401);
    }

    public function testTheSkillProgressEndpointRequiresAuthentication()
    {
        $this->getJson('/api/v1/timeStudies/skillProgress')->assertStatus(401);
    }

    public function testItSaysWhatIsWrongWhenNoStyleIsChosen()
    {
        FactoryContext::reset();
        $factory = DB::table('factories')->insertGetId(['name' => 'Plant '.uniqid(), 'code' => 'PL'.strtoupper(substr(uniqid(), -6)), 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $user = DB::table('users')->insertGetId(['name' => 'Line Tester', 'email' => 'line-'.uniqid().'@example.com', 'password' => bcrypt('Password1'), 'is_active' => true, 'common_user_state' => 0, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('factory_user')->insert(['factory_id' => $factory, 'user_id' => $user, 'created_at' => now(), 'updated_at' => now()]);
        $headers = ['Authorization' => 'Bearer '.JWTAuth::fromUser(User::find($user)), 'X-Factory-Ids' => (string) $factory];

        $response = $this->getJson('/api/v1/timeStudies/lineTimings', $headers)
            ->assertStatus(400)
            ->assertJsonPath('status', 'error');

        $this->assertStringContainsString('Choose exactly one style', $response->json('message'));
    }
}
