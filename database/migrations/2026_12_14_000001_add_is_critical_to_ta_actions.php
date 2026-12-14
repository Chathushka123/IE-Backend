<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// ADR: "critical" is stored on each style action (not read through from the master) so it can be
// filtered and exported like any column and survives the master row being deleted. Unlike the rest
// of a style's plan it does follow later master changes, until someone sets it on the style itself
// (is_critical_overridden).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ta_template_actions', function (Blueprint $table) {
            $table->boolean('is_critical')->default(false)->after('process_time');
        });

        Schema::table('style_ta_actions', function (Blueprint $table) {
            $table->boolean('is_critical')->default(false)->after('process_time');
            $table->boolean('is_critical_overridden')->default(false)->after('is_critical');
        });
    }

    public function down(): void
    {
        Schema::table('style_ta_actions', function (Blueprint $table) {
            $table->dropColumn(['is_critical', 'is_critical_overridden']);
        });

        Schema::table('ta_template_actions', function (Blueprint $table) {
            $table->dropColumn('is_critical');
        });
    }
};
