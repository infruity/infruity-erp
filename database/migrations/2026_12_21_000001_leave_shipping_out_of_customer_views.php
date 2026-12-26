<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/**
 * Shipping is not revenue (owner's decision, 2026-11-27). The Laporan Pelanggan (CRM) and Laporan Transaksi pages still
 * read the stored total, shipping included. Re-creates their two views from database/sql/views.sql and report.sql,
 * which must be uploaded first. No table or row is changed.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        $views = [
            'vw_customer_report' => ['views.sql', '/DROP VIEW IF EXISTS vw_customer_report;\s*CREATE OR REPLACE VIEW vw_customer_report AS.*?;/s'],
            'vw_customer_transaction' => ['report.sql', '/DROP VIEW IF EXISTS vw_customer_transaction;\s*CREATE VIEW vw_customer_transaction AS.*?;/s'],
        ];

        $statements = [];
        foreach ($views as $name => [$file, $pattern]) {
            if (! preg_match($pattern, File::get(database_path("sql/{$file}")), $match)
                || ! str_contains($match[0], 'ongkir_discount_type')) {
                // An older file would silently put the previous definition back.
                throw new RuntimeException("The new {$name} is not in database/sql/{$file}. Upload that file first.");
            }
            $statements[] = $match[0];
        }

        foreach ($statements as $statement) {
            // The DROP and the CREATE are two statements.
            foreach (array_filter(array_map('trim', explode(';', $statement))) as $single) {
                DB::unprepared($single);
            }
        }
    }

    public function down(): void
    {
        // Going back means uploading the previous views.sql and report.sql and re-creating the two views from them.
    }
};
