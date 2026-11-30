<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Registers the "Imported Efficiencies" screen (screen_name matches the caption in resources/navigator.php,
// "/" . screen_code matches its path). Only the Admin role gets access; the API enforces the same rule
// (see App\Http\Middleware\EnsureAdmin), so granting the screen to another role does not open the data.
return new class extends Migration
{
    private string $screenName = 'Imported Efficiencies';

    private string $screenCode = 'ts/imported-efficiencies';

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
