<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Efficiencies a customer calculated before using this system are stored as ordinary time_studies rows
// (source = imported) so the skill matrix, gap analysis and skill depth read them without a second source.
// They carry no laps or cycle times. See App\Support\TimeStudy\ImportedBaseline for when they count.
// import_key is set only on imported rows and its unique index guarantees one value per
// employee + operation + date, even when two uploads run at once (NULLs never collide in MySQL).
// Existing rows get source = recorded from the column default.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('time_study_import_batches', function (Blueprint $table) {
            $table->id();
            $table->string('file_name')->nullable();
            $table->enum('time_study_type', ['interview_training', 'production_floor']);
            // Factories whose rows this upload wrote; a user must hold all of them to see or undo it.
            $table->json('factory_ids');
            $table->unsignedInteger('total_rows')->default(0);
            $table->unsignedInteger('created_count')->default(0);
            $table->unsignedInteger('updated_count')->default(0);
            $table->unsignedInteger('unchanged_count')->default(0);
            $table->unsignedInteger('failed_count')->default(0);
            $table->json('failed_rows')->nullable();
            $table->unsignedBigInteger('imported_by_id');
            $table->dateTime('reverted_at')->nullable();
            $table->unsignedBigInteger('reverted_by_id')->nullable();
            $table->dateTime('created_at')->useCurrent();
            $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();

            $table->foreign('imported_by_id', 'fk_ts_import_batches_imported_by')->references('id')->on('users');
            $table->foreign('reverted_by_id', 'fk_ts_import_batches_reverted_by')->references('id')->on('users');
        });

        Schema::table('time_studies', function (Blueprint $table) {
            $table->enum('source', ['recorded', 'imported'])->default('recorded')->after('study_date');
            $table->unsignedBigInteger('import_batch_id')->nullable()->after('source');
            $table->string('import_key', 64)->nullable()->after('import_batch_id');

            $table->unique('import_key', 'uq_time_studies_import_key');
            $table->index('source', 'idx_time_studies_source');
            $table->index('import_batch_id', 'idx_time_studies_import_batch');
            $table->foreign('import_batch_id', 'fk_time_studies_import_batch')
                ->references('id')->on('time_study_import_batches');
        });
    }

    public function down(): void
    {
        Schema::table('time_studies', function (Blueprint $table) {
            $table->dropForeign('fk_time_studies_import_batch');
            $table->dropIndex('idx_time_studies_import_batch');
            $table->dropIndex('idx_time_studies_source');
            $table->dropUnique('uq_time_studies_import_key');
            $table->dropColumn(['source', 'import_batch_id', 'import_key']);
        });

        Schema::dropIfExists('time_study_import_batches');
    }
};
