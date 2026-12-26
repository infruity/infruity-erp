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
        if (Schema::hasTable('hpp_adjustments')) {
            return;
        }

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
        Schema::dropIfExists('hpp_adjustment_items');
        Schema::dropIfExists('hpp_adjustments');
    }
};
