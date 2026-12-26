<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Rebuilds product_hpp so that posted HPP adjustments revalue the stock. */
return new class extends Migration
{
    public function up(): void
    {
        $sql = file_get_contents(database_path('sql/product_hpp.sql'));

        foreach (array_filter(array_map('trim', explode(';', $sql))) as $statement) {
            DB::unprepared($statement);
        }
    }

    public function down(): void
    {
        // To undo, restore the previous database/sql/product_hpp.sql from git and run it.
    }
};
