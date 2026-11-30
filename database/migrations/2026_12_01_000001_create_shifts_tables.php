<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Shift master (per factory) and each shift's working times per day of the week.
return new class extends Migration
{
    public function up()
    {
        Schema::create('shifts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('factory_id');
            $table->string('name', 100);
            $table->string('code', 20);
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('created_by_id')->nullable();
            $table->unsignedBigInteger('updated_by_id')->nullable();
            $table->dateTime('created_at')->useCurrent();
            $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();

            $table->unique(['factory_id', 'code'], 'uniq_shifts_factory_code');
            $table->unique(['factory_id', 'name'], 'uniq_shifts_factory_name');
            $table->foreign('factory_id', 'fk_shifts_factory')->references('id')->on('factories');
            $table->foreign('created_by_id', 'fk_shifts_created_by')->references('id')->on('users');
            $table->foreign('updated_by_id', 'fk_shifts_updated_by')->references('id')->on('users');
        });

        Schema::create('shift_details', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('shift_id');
            // ISO-8601: 1 = Monday … 7 = Sunday. A day without a row is a day the shift does not run.
            $table->unsignedTinyInteger('day_of_week');
            $table->time('start_time');
            $table->time('end_time');
            // The shift ends on the day after the one it starts on.
            $table->boolean('overlap_midnight')->default(false);
            $table->unsignedBigInteger('created_by_id')->nullable();
            $table->unsignedBigInteger('updated_by_id')->nullable();
            $table->dateTime('created_at')->useCurrent();
            $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();

            $table->unique(['shift_id', 'day_of_week'], 'uniq_shift_details_shift_day');
            $table->foreign('shift_id', 'fk_shift_details_shift')->references('id')->on('shifts')->onDelete('cascade');
            $table->foreign('created_by_id', 'fk_shift_details_created_by')->references('id')->on('users');
            $table->foreign('updated_by_id', 'fk_shift_details_updated_by')->references('id')->on('users');
        });
    }

    public function down()
    {
        Schema::dropIfExists('shift_details');
        Schema::dropIfExists('shifts');
    }
};
