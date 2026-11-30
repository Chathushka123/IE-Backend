<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Registers the "Holiday Calendar" screen (screen_name matches the caption in resources/navigator.php,
// "/" . screen_code matches its path). The Admin role gets write access; other roles start ungranted
// and are set in the Permissions screen.
return new class extends Migration
{
    private string $screenName = 'Holiday Calendar';

    private string $screenCode = 'ie/holiday-calendar';

    public function up()
    {
        $now = now();
        $screenId = DB::table('screens')->insertGetId([
            'screen_name' => $this->screenName,
            'screen_code' => $this->screenCode,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('permissions')->insert(
            DB::table('roles')->get(['id', 'role_code'])->map(fn ($role) => [
                'role_id' => $role->id,
                'screen_id' => $screenId,
                'factory_id' => null,
                'grant' => $role->role_code === 'Admin' ? 'w' : null,
                'created_at' => $now,
                'updated_at' => $now,
            ])->all()
        );
    }

    public function down()
    {
        $screenId = DB::table('screens')->where('screen_code', $this->screenCode)->value('id');
        DB::table('permissions')->where('screen_id', $screenId)->delete();
        DB::table('screens')->where('id', $screenId)->delete();
    }
};
