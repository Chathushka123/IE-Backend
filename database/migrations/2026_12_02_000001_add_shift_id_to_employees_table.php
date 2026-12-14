<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// An employee's current shift (optional). Like team_id this is the present assignment only; changes are
// kept in employee_field_changes (the employee journey).
// ADR: a plain nullable column, not a dated assignment table. If employees start rotating between shifts
// on a schedule, this is the part to replace.
// ADR: the foreign key restricts deletion, so a shift with employees cannot be removed by accident.
return new class extends Migration
{
    public function up()
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->unsignedBigInteger('shift_id')->nullable()->after('base_team_id');
            $table->foreign('shift_id', 'fk_employees_shift')->references('id')->on('shifts');
        });
    }

    public function down()
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->dropForeign('fk_employees_shift');
            $table->dropColumn('shift_id');
        });
    }
};
