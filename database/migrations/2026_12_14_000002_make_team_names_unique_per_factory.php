<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Team codes were already unique per factory; names now follow the same rule.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('teams', function (Blueprint $table) {
            $table->unique(['factory_id', 'name'], 'uniq_teams_factory_name');
            $table->dropUnique('uniq_teams_name');
        });
    }

    /** Fails once two factories share a team name: rename one of them before rolling back. */
    public function down(): void
    {
        Schema::table('teams', function (Blueprint $table) {
            $table->unique('name', 'uniq_teams_name');
            $table->dropUnique('uniq_teams_factory_name');
        });
    }
};
