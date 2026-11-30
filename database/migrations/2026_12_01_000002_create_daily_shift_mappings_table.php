<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// One row per shift working on one calendar date.
// ADR: the times are copied from shift_details rather than joined at read time. A mapped day is a
// record of what was scheduled: editing a shift later must not rewrite past days, and a partial
// holiday needs times of its own.
// ADR: factory_id repeats the shift's factory (which never changes) for factory scoping and for the
// "this factory's year" index.
return new class extends Migration
{
    public function up()
    {
        Schema::create('daily_shift_mappings', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('factory_id');
            $table->date('shift_date');
            $table->unsignedBigInteger('shift_id');
            $table->time('start_time');
            $table->time('end_time');
            $table->boolean('overlap_midnight')->default(false);
            $table->unsignedBigInteger('created_by_id')->nullable();
            $table->unsignedBigInteger('updated_by_id')->nullable();
            $table->dateTime('created_at')->useCurrent();
            $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();

            $table->unique(['shift_id', 'shift_date'], 'uniq_daily_shift_mappings_shift_date');
            $table->index(['factory_id', 'shift_date'], 'idx_daily_shift_mappings_factory_date');
            $table->foreign('factory_id', 'fk_daily_shift_mappings_factory')->references('id')->on('factories');
            $table->foreign('shift_id', 'fk_daily_shift_mappings_shift')->references('id')->on('shifts');
            $table->foreign('created_by_id', 'fk_daily_shift_mappings_created_by')->references('id')->on('users');
            $table->foreign('updated_by_id', 'fk_daily_shift_mappings_updated_by')->references('id')->on('users');
        });
    }

    public function down()
    {
        Schema::dropIfExists('daily_shift_mappings');
    }
};
