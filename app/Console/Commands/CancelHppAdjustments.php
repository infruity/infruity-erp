<?php

namespace App\Console\Commands;

use App\Support\HppCancellation;
use Illuminate\Console\Command;

/** The way back to the normal HPP (see App\Support\HppCancellation). Without --jalankan it only shows what it would do. */
class CancelHppAdjustments extends Command
{
    protected $signature = 'hpp:batalkan-penyesuaian
        {--kode= : Batalkan satu penyesuaian dengan kode ini}
        {--semua : Batalkan semua penyesuaian yang sudah diterapkan, terbaru dulu}
        {--jalankan : Benar-benar menulis; tanpa ini hanya simulasi}';

    protected $description = 'Batalkan penyesuaian HPP dan kembalikan HPP ke perhitungan normal';

    public function handle(HppCancellation $cancellation): int
    {
        $code = $this->option('kode');
        if (($code !== null) === (bool) $this->option('semua')) {
            $this->error('Pilih salah satu: --kode=KODE atau --semua.');

            return self::FAILURE;
        }

        try {
            $targets = $cancellation->targets($code);
        } catch (\DomainException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        if ($targets->isEmpty()) {
            $this->info('Tidak ada penyesuaian yang perlu dibatalkan.');

            return self::SUCCESS;
        }

        $write = (bool) $this->option('jalankan');
        if (! $write) {
            $this->warn('SIMULASI: tidak ada yang ditulis. Tambahkan --jalankan untuk menerapkan.');
        }
        foreach ($cancellation->run($targets, $write) as $report) {
            $this->report($report);
        }
        $this->info($write ? 'Selesai.' : 'SIMULASI selesai.');

        return self::SUCCESS;
    }

    private function report(array $report): void
    {
        $this->newLine();
        $this->line("{$report['code']} (diterapkan {$report['posted_at']}, berlaku sejak {$report['from']}): "
            . implode(', ', $report['products']));
        foreach ($report['stock'] as $stock) {
            $this->line("  HPP {$stock['product']}: {$this->number($stock['old_hpp'])} -> {$this->number($stock['new_hpp'])}");
        }

        foreach ($report['restored'] as $row) {
            $changes = [];
            foreach ($row['to'] as $column => $value) {
                $changes[] = "{$column} {$this->number($row['from'][$column])} -> {$this->number($value)}";
            }
            $this->line("  {$row['label']}: " . implode(', ', $changes));
        }
        foreach ($report['restated'] as $row) {
            $subtotal = $row['old_subtotal_hpp'] === null ? ''
                : ", subtotal_hpp {$this->number($row['old_subtotal_hpp'])} -> {$this->number($row['new_subtotal_hpp'])}";
            $this->line("  {$row['table_name']} #{$row['row_id']} (sesudah diterapkan): hpp {$this->number($row['old_hpp'])}"
                . " -> {$this->number($row['new_hpp'])}{$subtotal}");
        }

        $counts = array_count_values(array_merge(
            array_map(fn (array $row) => strtok($row['label'], ' '), $report['restored']),
            array_column($report['restated'], 'table_name')
        ));
        $this->line('  Baris nota: ' . ($counts['pos_transaction_detail'] ?? 0)
            . ', produksi: ' . ($counts['production'] ?? 0)
            . ', baris barang buang: ' . ($counts['sortir_transaction_detail'] ?? 0));
        $this->line("  Selisih HPP nota: Rp {$this->number($report['sales'])}");
        $this->line("  Selisih nilai barang buang: Rp {$this->number($report['waste'])}");
        foreach ($report['kept'] as $kept) {
            $this->warn("  TIDAK DIUBAH {$kept}");
        }
    }

    private function number(mixed $value): string
    {
        return $value === null ? 'kosong' : rtrim(rtrim(number_format((float) $value, 3, ',', '.'), '0'), ',');
    }
}
