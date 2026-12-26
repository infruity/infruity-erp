<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** The user's answer per POS sale recorded after a count: {"<pos_id>": {"qty": 0.15, "late": true}}. */
    public function up(): void
    {
        if (! Schema::hasColumn('stock_opname', 'sales_review')) {
            Schema::table('stock_opname', function (Blueprint $table) {
                $table->json('sales_review')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('stock_opname', 'sales_review')) {
            Schema::table('stock_opname', function (Blueprint $table) {
                $table->dropColumn('sales_review');
            });
        }
    }
};
