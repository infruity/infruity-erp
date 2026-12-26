<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Dated early on purpose: product_hpp.sql reads these tables, so a fresh install needs them first. */
return new class extends Migration
{
    public function up(): void
    {
        // Databases that ran this under its old name already have the tables.
        if (! Schema::hasTable('hpp_adjustments')) {
            $this->createTables();
        }

        if (! Schema::hasColumn('hpp_adjustments', 'effective_from')) {
            Schema::table('hpp_adjustments', function (Blueprint $table) {
                // The HPP applies from here up to the posting moment (created_at); null while a draft.
                $table->dateTime('effective_from')->nullable();
                // Change of the COGS already booked on the sales in that window.
                $table->decimal('sales_difference', 24, 6)->default(0);
                // Change of the value booked on the waste (sortir) of that window, finished documents only.
                $table->decimal('waste_difference', 24, 6)->default(0);
                $table->dateTime('cancelled_at')->nullable(); // hpp:batalkan-penyesuaian
            });
        }

        // What posting rewrote on sales, made-to-order production and waste; hpp:batalkan-penyesuaian restores from it.
        if (! Schema::hasTable('hpp_adjustment_restatements')) {
            Schema::create('hpp_adjustment_restatements', function (Blueprint $table) {
                $table->id();
                $table->foreignId('hpp_adjustment_id')->constrained()->cascadeOnDelete();
                // pos_transaction_detail (hpp), production (hpp_per_unit), sortir_transaction_detail (price) or
                // sortir_transaction (total, in the subtotal columns)
                $table->string('table_name', 40);
                $table->unsignedBigInteger('row_id');
                $table->decimal('old_hpp', 20, 6)->nullable();
                $table->decimal('new_hpp', 20, 6)->nullable();
                $table->decimal('old_subtotal_hpp', 24, 6)->nullable();
                $table->decimal('new_subtotal_hpp', 24, 6)->nullable();
                $table->boolean('on_cancel')->default(false); // written while cancelling: history only
                $table->index(['table_name', 'row_id']);
            });
        }
    }

    private function createTables(): void
    {
        Schema::create('hpp_adjustments', function (Blueprint $table) {
            $table->id();
            $table->string('code', 30)->unique();
            $table->string('reason', 1000);
            $table->decimal('total_difference', 24, 6);
            $table->string('status', 20)->default('draft')->index();
            $table->unsignedBigInteger('created_by');
            $table->timestamps();
        });

        Schema::create('hpp_adjustment_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('hpp_adjustment_id')->constrained()->cascadeOnDelete();
            // The ledger (parent) product: variants share its HPP. No foreign key, like the other stock documents.
            $table->unsignedBigInteger('product_id')->index();
            // Figures at the moment the draft was made.
            $table->decimal('qty', 20, 6);
            $table->decimal('old_hpp', 20, 6);
            $table->decimal('new_hpp', 20, 6);
            $table->decimal('difference', 24, 6);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hpp_adjustment_restatements');
        Schema::dropIfExists('hpp_adjustment_items');
        Schema::dropIfExists('hpp_adjustments');
    }
};
