<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A grammage an ERP does not give is estimated from the kind of fabric (a lining, an interlining, a knit…): shown as such,
 * replaced by the one a person gives, never the reverse.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('raw_materials', function (Blueprint $table) {
            $table->boolean('grammage_estimated')->default(false)->after('grammage_gsm');
        });
    }

    public function down(): void
    {
        Schema::table('raw_materials', function (Blueprint $table) {
            $table->dropColumn('grammage_estimated');
        });
    }
};
