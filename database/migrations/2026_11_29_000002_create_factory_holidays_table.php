<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// One row per factory per holiday date.
// ADR: no day-type column. A holiday with no working period is a full-day holiday; with one, the
// factory works only between those times. Deriving it means the two can never contradict each other.
// ADR: hard delete (as elsewhere in this app) — unmarking a date leaves it an ordinary working day.
return new class extends Migration
{
    public function up()
    {
        Schema::create('factory_holidays', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('factory_id');
            $table->date('holiday_date');
            $table->unsignedBigInteger('holiday_reason_id');
            $table->string('remark', 500)->nullable();
            $table->time('work_start_time')->nullable();
            $table->time('work_end_time')->nullable();
            // Still a holiday (e.g. paid at a special rate), but the factory is working.
            $table->boolean('is_working')->default(false);
            $table->unsignedBigInteger('created_by_id')->nullable();
            $table->unsignedBigInteger('updated_by_id')->nullable();
            $table->dateTime('created_at')->useCurrent();
            $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();

            // Also the lookup index for "this factory's holidays in a year".
            $table->unique(['factory_id', 'holiday_date'], 'uniq_factory_holidays_factory_date');
            $table->foreign('factory_id', 'fk_factory_holidays_factory')->references('id')->on('factories');
            $table->foreign('holiday_reason_id', 'fk_factory_holidays_reason')->references('id')->on('holiday_reasons');
            $table->foreign('created_by_id', 'fk_factory_holidays_created_by')->references('id')->on('users');
            $table->foreign('updated_by_id', 'fk_factory_holidays_updated_by')->references('id')->on('users');
        });
    }

    public function down()
    {
        Schema::dropIfExists('factory_holidays');
    }
};
