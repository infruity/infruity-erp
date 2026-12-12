<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Filled only for a sale entered after it happened ("susulan"): created_at then holds when the sale took place,
     * and this column when it was really typed in. NULL for every other sale.
     */
    public function up(): void
    {
        Schema::table('pos_transaction', function (Blueprint $table) {
            $table->timestamp('backdated_input_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('pos_transaction', function (Blueprint $table) {
            $table->dropColumn('backdated_input_at');
        });
    }
};
