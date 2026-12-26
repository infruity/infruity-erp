<?php

namespace App\Support;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Modules\Transaction\Entities\HppAdjustment;

/**
 * Takes posted HPP adjustments back, newest first. The adjustment becomes "cancelled", so the ledger (which only reads
 * posted ones) is normal again by itself. The stored values follow: rows the posting rewrote get their exact old value
 * back from hpp_adjustment_restatements, and what was settled or made afterwards gets what the ledger now gives
 * (HppRestatement::forCancel). Submitted stock opnames stay as they are.
 */
class HppCancellation
{
    /** table => column => [audit column of the old value, audit column of the posted value] */
    private const RESTORABLE = [
        'pos_transaction_detail' => ['hpp' => ['old_hpp', 'new_hpp'], 'subtotal_hpp' => ['old_subtotal_hpp', 'new_subtotal_hpp']],
        'production' => ['hpp_per_unit' => ['old_hpp', 'new_hpp']],
        'sortir_transaction_detail' => ['price' => ['old_hpp', 'new_hpp'], 'subtotal' => ['old_subtotal_hpp', 'new_subtotal_hpp']],
        'sortir_transaction' => ['total' => ['old_subtotal_hpp', 'new_subtotal_hpp']],
    ];

    /**
     * The posted adjustments to cancel, newest first. With a code: that one only, refused while a newer posted one
     * shares a product or a restated row with it.
     *
     * @return Collection<int, HppAdjustment>
     *
     * @throws \DomainException
     */
    public function targets(?string $code): Collection
    {
        $posted = HppAdjustment::with('items.product:id,name')->where('status', 'posted')
            ->orderByDesc('created_at')->orderByDesc('id')->get();
        if ($code === null) {
            return $posted;
        }

        $target = HppAdjustment::where('code', $code)->first();
        if (! $target) {
            throw new \DomainException("Penyesuaian {$code} tidak ditemukan.");
        }
        if ($target->status === 'draft') {
            throw new \DomainException("{$code} masih draft, belum pernah diterapkan.");
        }
        $index = $posted->search(fn (HppAdjustment $row) => $row->id === $target->id);
        if ($index === false) {
            return $posted->take(0); // already cancelled
        }

        $blockers = $posted->take($index)->filter(fn (HppAdjustment $newer) => $this->overlap($newer, $posted[$index]));
        if ($blockers->isNotEmpty()) {
            throw new \DomainException("{$code} tidak bisa dibatalkan sendiri: batalkan dulu yang lebih baru, "
                . $blockers->pluck('code')->implode(', ') . '.');
        }

        return $posted->slice($index, 1)->values();
    }

    /**
     * Cancels the targets. With $write false everything runs in a transaction that is rolled back, so the report is
     * exactly what a real run would do.
     *
     * @return list<array<string, mixed>> one report per adjustment
     */
    public function run(Collection $targets, bool $write): array
    {
        return StockLock::during(DB::table('branch')->pluck('id')->all(), function () use ($targets, $write) {
            if ($write) {
                return $targets->map(fn (HppAdjustment $row) => DB::transaction(fn () => $this->cancel($row->id)))
                    ->filter()->values()->all();
            }

            DB::beginTransaction();
            try {
                return $targets->map(fn (HppAdjustment $row) => $this->cancel($row->id))->filter()->values()->all();
            } finally {
                DB::rollBack();
            }
        });
    }

    private function overlap(HppAdjustment $newer, HppAdjustment $older): bool
    {
        if ($newer->items->pluck('product_id')->intersect($older->items->pluck('product_id'))->isNotEmpty()) {
            return true;
        }

        // For example one juice made of two adjusted fruits.
        return DB::table('hpp_adjustment_restatements as a')
            ->join('hpp_adjustment_restatements as b', fn ($join) => $join->on('a.table_name', '=', 'b.table_name')->on('a.row_id', '=', 'b.row_id'))
            ->where('a.hpp_adjustment_id', $newer->id)->where('b.hpp_adjustment_id', $older->id)->exists();
    }

    private function cancel(int $id): ?array
    {
        $adjustment = HppAdjustment::with('items.product:id,name')->lockForUpdate()->findOrFail($id);
        if ($adjustment->status !== 'posted') {
            return null; // cancelled meanwhile
        }

        $ledgers = $adjustment->items->pluck('product_id')->map(fn ($product) => (int) $product)->all();
        $audit = DB::table('hpp_adjustment_restatements')->where('hpp_adjustment_id', $id)->where('on_cancel', false)
            ->orderBy('id')->get();
        $stock = InventorySnapshot::latestHpp($ledgers);
        // Reads the ledger while this adjustment still counts.
        $restatement = HppRestatement::forCancel(
            $ledgers,
            $adjustment->effective_from ?? $adjustment->created_at,
            $adjustment->created_at,
            $audit->map(fn ($row) => "{$row->table_name}:{$row->row_id}")->all()
        );

        $adjustment->forceFill(['status' => 'cancelled', 'cancelled_at' => now()])->save();
        $report = [
            'code' => $adjustment->code,
            'posted_at' => $adjustment->created_at->toDateTimeString(),
            'from' => $adjustment->effective_from?->toDateTimeString(),
            'products' => $adjustment->items->map(fn ($item) => $item->product?->name ?? "#{$item->product_id}")->all(),
            'sales' => 0.0, 'waste' => 0.0, 'restored' => [], 'kept' => [], 'restated' => [], 'stock' => [],
        ];
        foreach ($audit as $row) {
            $this->restore($row, $report);
        }

        $applied = $restatement->apply($id);
        $report['restated'] = $applied['changes'];
        $report['sales'] = round($report['sales'] + $applied['sales'], 6);

        $after = InventorySnapshot::latestHpp($ledgers);
        foreach ($adjustment->items as $item) {
            $old = $stock[$item->product_id] ?? null;
            $new = $after[$item->product_id] ?? null;
            $report['stock'][] = [
                'product' => $item->product?->name ?? "#{$item->product_id}",
                'old_hpp' => (float) ($old->hpp_berjalan ?? 0), 'new_hpp' => (float) ($new->hpp_berjalan ?? 0),
            ];
        }

        return $report;
    }

    /** Puts the old value of one audited row back, unless the row is gone or was changed since the posting. */
    private function restore(object $audit, array &$report): void
    {
        $columns = self::RESTORABLE[$audit->table_name];
        $row = DB::table($audit->table_name)->where('id', $audit->row_id)->first();
        $label = "{$audit->table_name} #{$audit->row_id}";
        if (! $row) {
            $report['kept'][] = "{$label}: baris sudah dihapus atau ditulis ulang";

            return;
        }

        $same = fn ($a, $b) => ($a === null || $b === null) ? $a === $b : abs((float) $a - (float) $b) < 0.0000005;
        $old = [];
        foreach ($columns as $column => [$oldColumn, $postedColumn]) {
            if (! $same($row->{$column}, $audit->{$postedColumn})) {
                $report['kept'][] = "{$label}: {$column} sekarang " . ($row->{$column} ?? 'kosong')
                    . ', saat diterapkan ' . $audit->{$postedColumn} . ', sebelumnya ' . ($audit->{$oldColumn} ?? 'kosong');

                return;
            }
            $old[$column] = $audit->{$oldColumn};
        }

        // The query builder leaves updated_at alone.
        DB::table($audit->table_name)->where('id', $audit->row_id)->update($old);
        $report['restored'][] = ['label' => $label, 'from' => array_intersect_key((array) $row, $old), 'to' => $old];

        if ($audit->table_name === 'pos_transaction_detail') {
            $report['sales'] += (float) $old['subtotal_hpp'] - (float) $row->subtotal_hpp;
        }
        if ($audit->table_name === 'sortir_transaction_detail' && $this->isFinishedWaste((int) $row->sortir_id)) {
            $report['waste'] += (float) $old['subtotal'] - (float) $row->subtotal;
        }
    }

    private function isFinishedWaste(int $sortirId): bool
    {
        return DB::table('sortir_transaction')->where('id', $sortirId)->whereIn('status', ['paid', 'debt'])->exists();
    }
}
