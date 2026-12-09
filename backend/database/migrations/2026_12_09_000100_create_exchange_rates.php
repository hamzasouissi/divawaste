<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Exchange rates of a company: an amount in another currency (a purchase in dinars, a sale in euros) is converted into
 * the company's at the rate of its date instead of being left out. `1 base = rate quote` from `valid_from` until the
 * next rate of the same pair; typed in the settings or sent by an ERP.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('exchange_rates', function (Blueprint $table) {
            $table->id();
            $table->publicUlid();
            $table->foreignId('company_id')->constrained('companies', 'id', 'fk_xr_company')->restrictOnDelete();
            $table->char('base_currency_code', 3);
            $table->char('quote_currency_code', 3);
            $table->decimal('rate', 18, 8);
            $table->date('valid_from');
            // Typed in DivaWaste (manual) or sent by an ERP (import).
            $table->string('source', 20)->default('manual');
            $table->string('import_source', 40)->nullable();
            $table->datetimes();
            $table->foreign('base_currency_code', 'fk_xr_base')->references('code')->on('currencies')->restrictOnDelete();
            $table->foreign('quote_currency_code', 'fk_xr_quote')->references('code')->on('currencies')->restrictOnDelete();
            $table->unique(['company_id', 'base_currency_code', 'quote_currency_code', 'valid_from'], 'uq_xr_pair_day');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('exchange_rates');
    }
};
