<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Default skills of a base operation. They are copied into operation_skill when an operation is
// created, so operation_skill stays the only table the rest of the system reads.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('base_operation_skill', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('base_operation_id');
            $table->unsignedBigInteger('base_skill_id');
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('created_by_id')->nullable();
            $table->unsignedBigInteger('updated_by_id')->nullable();
            $table->dateTime('created_at')->useCurrent();
            $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();

            $table->unique(['base_operation_id', 'base_skill_id'], 'uniq_base_operation_skill');
            // The mappings belong to the base operation, so they go when it does.
            $table->foreign('base_operation_id', 'fk_base_operation_skill_operation')
                ->references('id')->on('base_operations')->cascadeOnDelete();
            $table->foreign('base_skill_id', 'fk_base_operation_skill_skill')->references('id')->on('base_skills');
            $table->foreign('created_by_id', 'fk_base_operation_skill_created_by')->references('id')->on('users');
            $table->foreign('updated_by_id', 'fk_base_operation_skill_updated_by')->references('id')->on('users');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('base_operation_skill');
    }
};
