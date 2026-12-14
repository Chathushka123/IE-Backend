<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// ADR: supersedes the strict-tree decision of 2026_11_11. A family can now be in many groups, so a
// category records which (group, family) pair it sits under. It still has exactly one group, so
// reports and template matching never double-count, and the composite FK stops a group being
// removed from a family while categories are filed under that pair.
return new class extends Migration
{
    public function up()
    {
        Schema::create('product_group_families', function (Blueprint $table) {
            $table->unsignedBigInteger('product_group_id');
            $table->unsignedBigInteger('product_family_id');
            $table->dateTime('created_at')->useCurrent();
            $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();

            $table->primary(['product_group_id', 'product_family_id'], 'pk_product_group_families');
            $table->index('product_family_id', 'idx_product_group_families_family');
            $table->foreign('product_group_id', 'fk_product_group_families_group')->references('id')->on('product_groups');
            $table->foreign('product_family_id', 'fk_product_group_families_family')->references('id')->on('product_families')->cascadeOnDelete();
        });

        DB::statement(
            'INSERT INTO product_group_families (product_group_id, product_family_id)
             SELECT product_group_id, id FROM product_families'
        );

        Schema::table('product_categories', function (Blueprint $table) {
            $table->unsignedBigInteger('product_group_id')->nullable()->after('code');
        });

        // updated_at is kept so open edit forms are not treated as stale.
        DB::statement(
            'UPDATE product_categories pc
             JOIN product_families pf ON pf.id = pc.product_family_id
             SET pc.product_group_id = pf.product_group_id, pc.updated_at = pc.updated_at'
        );

        DB::statement('ALTER TABLE product_categories MODIFY product_group_id BIGINT UNSIGNED NOT NULL');

        Schema::table('product_categories', function (Blueprint $table) {
            $table->foreign(['product_group_id', 'product_family_id'], 'fk_product_categories_group_family')
                ->references(['product_group_id', 'product_family_id'])->on('product_group_families');
        });

        Schema::table('product_families', function (Blueprint $table) {
            $table->dropForeign('fk_product_families_product_group');
            $table->dropColumn('product_group_id');
        });
    }

    /** Lossy: a family in several groups keeps only the one with the lowest id. */
    public function down()
    {
        Schema::table('product_families', function (Blueprint $table) {
            $table->unsignedBigInteger('product_group_id')->nullable()->after('code');
        });

        DB::statement(
            'UPDATE product_families pf
             SET pf.product_group_id = (SELECT MIN(pgf.product_group_id) FROM product_group_families pgf WHERE pgf.product_family_id = pf.id),
                 pf.updated_at = pf.updated_at'
        );

        DB::statement('ALTER TABLE product_families MODIFY product_group_id BIGINT UNSIGNED NOT NULL');

        Schema::table('product_families', function (Blueprint $table) {
            $table->foreign('product_group_id', 'fk_product_families_product_group')->references('id')->on('product_groups');
        });

        Schema::table('product_categories', function (Blueprint $table) {
            $table->dropForeign('fk_product_categories_group_family');
            // MySQL keeps the FK's index; left behind, re-running up() fails on the duplicate name.
            $table->dropIndex('fk_product_categories_group_family');
            $table->dropColumn('product_group_id');
        });

        Schema::dropIfExists('product_group_families');
    }
};
