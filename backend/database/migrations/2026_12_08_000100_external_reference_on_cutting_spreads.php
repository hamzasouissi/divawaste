<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A spread imported from an ERP keeps the ERP's reference of it: read again, the same spread is updated, not doubled.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cutting_spreads', function (Blueprint $table) {
            $table->string('external_reference', 80)->nullable()->after('notes');
            $table->unique(['company_id', 'external_reference'], 'uq_cutting_spreads_external_reference');
        });
    }

    public function down(): void
    {
        Schema::table('cutting_spreads', function (Blueprint $table) {
            $table->dropUnique('uq_cutting_spreads_external_reference');
            $table->dropColumn('external_reference');
        });
    }
};
