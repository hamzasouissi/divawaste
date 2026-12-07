<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Upcycling (module "upcycling", off by default): the company makes articles out of its own waste.
 *
 *  - an upcycled article (articles.kind = 'upcycled') says how many kg of each waste type one piece takes
 *    (article_waste_inputs), beside the raw materials it may also need (a zip, a label);
 *  - an upcycling order (production_orders.kind = 'upcycling') uses waste lots: each lot used is closed as 'upcycled'
 *    and stays linked to the order (production_order_waste_lots), with its weight and the value of its material then;
 *  - in-house upcycling is a treatment of its own (treatment channel 'upcycling'), counted as recovery.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('articles', function (Blueprint $table) {
            $table->string('kind', 20)->default('standard')->after('family');
            $table->index(['company_id', 'kind'], 'ix_articles_kind');
        });
        Schema::table('production_orders', function (Blueprint $table) {
            $table->string('kind', 20)->default('production')->after('order_number');
            $table->index(['company_id', 'kind'], 'ix_production_orders_kind');
        });

        Schema::create('article_waste_inputs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies', 'id', 'fk_awi_company')->restrictOnDelete();
            $table->foreignId('article_id')->constrained('articles', 'id', 'fk_awi_article')->cascadeOnDelete();
            $table->foreignId('waste_type_id')->constrained('waste_types', 'id', 'fk_awi_waste_type')->restrictOnDelete();
            $table->decimal('kg_per_piece', 12, 4);
            $table->datetimes();
            $table->unique(['article_id', 'waste_type_id'], 'uq_awi_article_type');
            $table->index('company_id', 'ix_awi_company');
        });

        Schema::create('production_order_waste_lots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies', 'id', 'fk_powl_company')->restrictOnDelete();
            $table->foreignId('production_order_id')->constrained('production_orders', 'id', 'fk_powl_order')->restrictOnDelete();
            // A lot is used once, whole: a part of a lot is split off first.
            $table->foreignId('waste_lot_id')->unique('uq_powl_lot')->constrained('waste_lots', 'id', 'fk_powl_lot')->restrictOnDelete();
            $table->decimal('weight_kg', 12, 3);
            // What the material of the lot was worth when it was used (LotCost), in its currency.
            $table->decimal('material_value', 15, 3)->nullable();
            $table->char('currency_code', 3)->nullable();
            $table->date('used_on');
            $table->foreignId('user_id')->nullable()->constrained('users', 'id', 'fk_powl_user')->nullOnDelete();
            $table->datetimes();
            $table->index(['company_id', 'used_on'], 'ix_powl_company_day');
            $table->index('production_order_id', 'ix_powl_order');
        });

        Schema::table('waste_lots', function (Blueprint $table) {
            $table->enum('closed_reason', ['completed', 'split', 'grouped', 'cancelled', 'upcycled'])->nullable()->change();
        });

        DB::table('treatment_channels')->insertOrIgnore([
            'code' => 'upcycling', 'name' => json_encode(['fr' => 'Surcyclage (upcycling)', 'en' => 'Upcycling'], JSON_UNESCAPED_UNICODE),
            'is_valorization' => true, 'is_landfill' => false, 'hierarchy_rank' => 1, 'sort_order' => 15, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        // A lot already closed as upcycled keeps its reason: the list of reasons only shrinks when none is.
        if (! DB::table('waste_lots')->where('closed_reason', 'upcycled')->exists()) {
            Schema::table('waste_lots', function (Blueprint $table) {
                $table->enum('closed_reason', ['completed', 'split', 'grouped', 'cancelled'])->nullable()->change();
            });
        }
        Schema::dropIfExists('production_order_waste_lots');
        Schema::dropIfExists('article_waste_inputs');
        Schema::table('production_orders', function (Blueprint $table) {
            $table->dropIndex('ix_production_orders_kind');
            $table->dropColumn('kind');
        });
        Schema::table('articles', function (Blueprint $table) {
            $table->dropIndex('ix_articles_kind');
            $table->dropColumn('kind');
        });
        if (! DB::table('pickup_lots')->whereIn('actual_treatment_channel_id', DB::table('treatment_channels')->where('code', 'upcycling')->select('id'))->exists()) {
            DB::table('treatment_channels')->where('code', 'upcycling')->delete();
        }
    }
};
