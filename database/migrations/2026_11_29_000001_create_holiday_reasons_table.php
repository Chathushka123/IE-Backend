<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Master list behind the mandatory "reason" dropdown of the Holiday Calendar.
return new class extends Migration
{
    private const DEFAULTS = ['Company Holiday', 'Festival Holiday', 'Public Holiday', 'Religious Holiday', 'Weekly Off'];

    public function up()
    {
        Schema::create('holiday_reasons', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('created_by_id')->nullable();
            $table->unsignedBigInteger('updated_by_id')->nullable();
            $table->dateTime('created_at')->useCurrent();
            $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();

            $table->unique('name', 'uniq_holiday_reasons_name');
            $table->foreign('created_by_id', 'fk_holiday_reasons_created_by')->references('id')->on('users');
            $table->foreign('updated_by_id', 'fk_holiday_reasons_updated_by')->references('id')->on('users');
        });

        $now = now();
        DB::table('holiday_reasons')->insert(array_map(fn ($name) => [
            'name' => $name,
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ], self::DEFAULTS));
    }

    public function down()
    {
        Schema::dropIfExists('holiday_reasons');
    }
};
