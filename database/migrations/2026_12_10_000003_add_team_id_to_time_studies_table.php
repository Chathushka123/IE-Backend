<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// The team a study was done in, kept on the study because operators move between teams.
// Nullable and not backfilled: an operator's current team says nothing about where they were when
// an older study was recorded.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('time_studies', function (Blueprint $table) {
            $table->unsignedBigInteger('team_id')->nullable()->after('employee_id');
            $table->index('team_id', 'idx_time_studies_team');
            $table->foreign('team_id', 'fk_time_studies_team')->references('id')->on('teams');
        });
    }

    public function down(): void
    {
        Schema::table('time_studies', function (Blueprint $table) {
            $table->dropForeign('fk_time_studies_team');
            $table->dropIndex('idx_time_studies_team');
            $table->dropColumn('team_id');
        });
    }
};
