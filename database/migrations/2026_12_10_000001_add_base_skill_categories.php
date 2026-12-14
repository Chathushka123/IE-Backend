<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// ADR: one category per base skill, so a nullable FK on base_skills rather than a pivot table.
// Nullable because skills that existed before this migration have no category yet.
// The four categories are fixed reference data (no management screen), hence seeded here.
return new class extends Migration
{
    private const CATEGORIES = [
        'Physical and motor skills',
        'Cognitive and practical aptitudes',
        'Attitude and behavioural traits',
        'Technical competency',
    ];

    public function up(): void
    {
        Schema::create('base_skill_categories', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->dateTime('created_at')->useCurrent();
            $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();

            $table->unique('name', 'uniq_base_skill_categories_name');
        });

        DB::table('base_skill_categories')->insert(
            array_map(fn (string $name) => ['name' => $name], self::CATEGORIES)
        );

        Schema::table('base_skills', function (Blueprint $table) {
            $table->unsignedBigInteger('base_skill_category_id')->nullable()->after('code');
            $table->foreign('base_skill_category_id', 'fk_base_skills_category')
                ->references('id')->on('base_skill_categories');
        });
    }

    public function down(): void
    {
        Schema::table('base_skills', function (Blueprint $table) {
            $table->dropForeign('fk_base_skills_category');
            $table->dropColumn('base_skill_category_id');
        });

        Schema::dropIfExists('base_skill_categories');
    }
};
