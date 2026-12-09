<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Working "à façon", the client sends the fabric and most trims: they cost the company nothing, and an order is not
 * kept from its gain because their price is unknown. A material the company buys has a reference price (its last
 * purchase, from an ERP or typed), used as an estimate when no received lot of it is priced.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('raw_materials', function (Blueprint $table) {
            $table->boolean('supplied_by_client')->default(false)->after('unit_weight_kg');
            $table->decimal('reference_price', 15, 6)->nullable()->after('supplied_by_client');
            $table->char('reference_price_currency', 3)->nullable()->after('reference_price');
            $table->date('reference_price_on')->nullable()->after('reference_price_currency');
            // Where it comes from: invoice, order, supplier (an ERP), entered (a person).
            $table->string('reference_price_source', 20)->nullable()->after('reference_price_on');
            $table->foreign('reference_price_currency', 'fk_rm_reference_currency')->references('code')->on('currencies')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('raw_materials', function (Blueprint $table) {
            $table->dropForeign('fk_rm_reference_currency');
            $table->dropColumn(['supplied_by_client', 'reference_price', 'reference_price_currency', 'reference_price_on', 'reference_price_source']);
        });
    }
};
