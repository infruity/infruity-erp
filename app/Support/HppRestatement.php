<?php

namespace App\Support;

use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Modules\Master\Entities\ProductChild;

/**
 * Corrects the cost stored on what a backdated HPP adjustment reaches: the notes sold since its effective_from, the
 * made-to-order juice made for them and the waste (sortir) lines. Only hpp, subtotal_hpp, production.hpp_per_unit and
 * the waste price, subtotal and total are written; points, quantities, discounts and updated_at stay, and every old
 * value is kept in hpp_adjustment_restatements. Productions without a sale keep their frozen cost (ProductionCost).
 *
 * The values come from the ledger itself: read once before the adjustment is saved (or cancelled) and again after it,
 * inside the same transaction and under the stock lock of every branch.
 *
 * forCancel() is the way back, for what was settled or made after the posting and so has no old value to restore.
 */
class HppRestatement
{
    private const EPSILON = 0.000001;

    /** @var array<int, int> variant id => ledger (parent) id */
    private array $parentOf;

    private Collection $lines;

    private Collection $parcelRows;

    private Collection $productions;

    private Collection $details;

    /** @var array<string, float> "ledger:type:document" => unit value before posting */
    private array $before;

    /** @var list<array<string, mixed>> */
    private array $audit = [];

    private Collection $waste;

    /** @var Collection<int, string> sale id => created_at */
    private Collection $soldAt;

    private CarbonInterface $from;

    /** Set when cancelling: only rows settled or made from this moment are restated. */
    private ?CarbonInterface $postedAt = null;

    /** @var array<string, true> "table:id" rows restored from the audit, left alone here */
    private array $restored = [];

    /**
     * Reads the sales of the window and their ledger values. Call before the adjustment is saved.
     *
     * @param  array<int, float>  $newHpp  ledger id => new HPP
     */
    public function __construct(private array $newHpp, CarbonInterface $from, ?CarbonInterface $postedAt = null, array $restored = [])
    {
        $this->from = $from;
        $this->postedAt = $postedAt;
        $this->restored = array_fill_keys($restored, true);
        $this->parentOf = ProductChild::pluck('parent_id', 'product_id')->map(fn ($id) => (int) $id)->all();
        $this->load($from);
        $this->before = $this->unitValues($this->affectedLedgers());
    }

    /**
     * For cancelling an adjustment. Call while it is still posted, mark it cancelled and restore its audited rows,
     * then apply().
     *
     * @param  list<int>  $ledgerIds  the products of the adjustment
     * @param  list<string>  $restored  "table:id" of the rows the audit takes care of
     */
    public static function forCancel(array $ledgerIds, CarbonInterface $from, CarbonInterface $postedAt, array $restored): self
    {
        return new self(array_fill_keys($ledgerIds, 0.0), $from, $postedAt, $restored);
    }

    /**
     * Call after the adjustment is saved.
     *
     * @return array{sales: float, waste: float, changes: list<array<string, mixed>>} change of the COGS booked on the
     *         notes, change of the value of finished waste, and the rows written
     */
    public function apply(int $adjustmentId): array
    {
        $changedPos = $this->restateProductions();
        $after = $this->unitValues($this->affectedLedgers());
        $sales = $this->restateLines($after, $changedPos);
        $waste = $this->postedAt ? 0.0 : $this->restateWaste(); // a new sortir never takes its price from an adjustment

        foreach (array_chunk($this->audit, 500) as $rows) {
            DB::table('hpp_adjustment_restatements')->insert(array_map(
                fn (array $row) => ['hpp_adjustment_id' => $adjustmentId, 'on_cancel' => $this->postedAt !== null] + $row,
                $rows
            ));
        }
        ProductHpp::syncCatalog($this->affectedLedgers());

        return ['sales' => $sales, 'waste' => $waste, 'changes' => $this->audit];
    }

    /**
     * Waste lines of these products and their variants dated in the window, unfinished documents included: their
     * saved price is what gets finished.
     */
    public static function wasteLines(array $ledgerIds, CarbonInterface $from): Builder
    {
        $variants = ProductChild::whereIn('parent_id', $ledgerIds)->pluck('product_id')->all();

        return DB::table('sortir_transaction_detail as d')
            ->join('sortir_transaction as s', 's.id', '=', 'd.sortir_id')
            ->whereIn('d.product_id', array_merge($ledgerIds, $variants))
            ->where('d.created_at', '>=', $from)
            ->where('s.status', '!=', 'canceled');
    }

    /** Prices the waste lines at the new HPP. Returns the change of the finished ones. */
    private function restateWaste(): float
    {
        $difference = 0.0;
        $sortirs = [];
        foreach ($this->waste as $line) {
            $price = round($this->newHpp[$this->ledgerOf($line->product_id)], 2);
            $subtotal = max(0.0, round((float) $line->quantity * $price - (float) $line->discount, 2));
            if (abs($price - (float) $line->price) < 0.005 && abs($subtotal - (float) $line->subtotal) < 0.005) {
                continue;
            }
            DB::table('sortir_transaction_detail')->where('id', $line->id)->update(['price' => $price, 'subtotal' => $subtotal]);
            $this->audit[] = [
                'table_name' => 'sortir_transaction_detail', 'row_id' => $line->id,
                'old_hpp' => $line->price, 'new_hpp' => $price,
                'old_subtotal_hpp' => $line->subtotal, 'new_subtotal_hpp' => $subtotal,
            ];
            $sortirs[$line->sortir_id] = true;
            if (in_array($line->status, ['paid', 'debt'], true)) {
                $difference += $subtotal - (float) $line->subtotal;
            }
        }

        foreach (array_keys($sortirs) as $id) {
            $old = DB::table('sortir_transaction')->where('id', $id)->value('total');
            $total = round((float) DB::table('sortir_transaction_detail')->where('sortir_id', $id)->sum('subtotal'), 2);
            DB::table('sortir_transaction')->where('id', $id)->update(['total' => $total]);
            $this->audit[] = [
                'table_name' => 'sortir_transaction', 'row_id' => $id,
                'old_hpp' => null, 'new_hpp' => null,
                'old_subtotal_hpp' => $old, 'new_subtotal_hpp' => $total,
            ];
        }

        return round($difference, 6);
    }

    private function skips(string $table, int $id): bool
    {
        return isset($this->restored["{$table}:{$id}"]);
    }

    private function after(?string $time): bool
    {
        return $time !== null && $time >= $this->postedAt->toDateTimeString();
    }

    private function ledgerOf(int|string|null $productId): int
    {
        return (int) ($this->parentOf[(int) $productId] ?? $productId);
    }

    /** The adjusted ledgers and those of juice made from them for a sale. */
    private function affectedLedgers(): array
    {
        $juices = $this->productions
            ->filter(fn ($production) => ($this->details[$production->id] ?? collect())
                ->contains(fn ($detail) => isset($this->newHpp[$this->ledgerOf($detail->product_id)])))
            ->map(fn ($production) => $this->ledgerOf($production->product_id));

        return array_values(array_unique(array_merge(array_keys($this->newHpp), $juices->all())));
    }

    /** Sales since $from that took stock of an adjusted product, directly, in a parcel or in a juice made for them. */
    private function load(CarbonInterface $from): void
    {
        $sales = fn () => DB::table('pos_transaction as sale')
            ->whereIn('sale.status', ['paid', 'debt'])
            ->whereNull('sale.deleted_at')
            ->where('sale.created_at', '>=', $from);

        $family = $this->family(array_keys($this->newHpp));
        $posIds = $sales()->join('pos_transaction_detail as d', 'd.pos_id', '=', 'sale.id')
            ->whereNull('d.deleted_at')
            ->where(fn ($query) => $query->whereIn('d.product_id', $family)->orWhereIn('d.parcel_id', $family))
            ->pluck('sale.id')
            ->merge($sales()->join('production_parcel_detail as d', 'd.pos_id', '=', 'sale.id')
                ->whereIn('d.product_id', $family)->pluck('sale.id'))
            ->merge($sales()->join('production as p', 'p.pos_id', '=', 'sale.id')
                ->join('production_detail as d', 'd.production_id', '=', 'p.id')
                ->whereIn('d.product_id', $family)->pluck('sale.id'))
            ->unique()->values();

        $this->productions = $this->productionsOf($posIds);
        if ($this->postedAt) {
            // Made in the Produksi menu after the posting: their cost froze under the adjustment too.
            $this->productions = $this->productions->merge(DB::table('production')->whereNull('pos_id')
                ->whereIn('status', ['posting', 'complete'])->where('quantity', '>', 0)
                ->where('created_at', '>=', $this->postedAt)
                ->whereIn('id', DB::table('production_detail')->whereIn('product_id', $family)->select('production_id'))
                ->get(['id', 'pos_id', 'product_id', 'quantity', 'hpp_per_unit', 'created_at']));
        }
        $this->waste = self::wasteLines(array_keys($this->newHpp), $from)
            ->get(['d.id', 'd.sortir_id', 'd.product_id', 'd.quantity', 'd.price', 'd.discount', 'd.subtotal', 's.status']);
        $this->details = DB::table('production_detail')->whereIn('production_id', $this->productions->pluck('id'))
            ->get(['production_id', 'product_id', 'quantity'])->groupBy('production_id');

        // A juice whose cost changes moves its own HPP, so other sales of it in the window change too.
        $juices = $this->family(array_diff($this->affectedLedgers(), array_keys($this->newHpp)));
        if ($juices !== []) {
            $posIds = $posIds->merge($sales()->join('pos_transaction_detail as d', 'd.pos_id', '=', 'sale.id')
                ->whereNull('d.deleted_at')->whereIn('d.product_id', $juices)->pluck('sale.id'))
                ->unique()->values();
        }

        $this->lines = DB::table('pos_transaction_detail')->whereIn('pos_id', $posIds)->whereNull('deleted_at')
            ->get(['id', 'pos_id', 'product_id', 'parcel_id', 'quantity', 'type', 'hpp', 'subtotal_hpp', 'created_at']);
        $this->soldAt = DB::table('pos_transaction')->whereIn('id', $posIds)->pluck('created_at', 'id');
        $this->parcelRows = DB::table('production_parcel_detail')->whereIn('pos_id', $posIds)
            ->get(['pos_id', 'pos_detail_id', 'production_id', 'product_id', 'quantity'])->groupBy('pos_id');
    }

    private function productionsOf(Collection $posIds): Collection
    {
        return DB::table('production')->whereIn('pos_id', $posIds)->whereIn('status', ['posting', 'complete'])
            ->where('quantity', '>', 0)
            ->get(['id', 'pos_id', 'product_id', 'quantity', 'hpp_per_unit', 'created_at']);
    }

    /** @return list<int> the ledger products and their variants */
    private function family(array $ledgerIds): array
    {
        $variants = array_keys(array_intersect($this->parentOf, $ledgerIds));

        return array_values(array_merge($ledgerIds, $variants));
    }

    private function unitValues(array $ledgerIds): array
    {
        $values = [];
        $rows = LedgerSql::hpp($ledgerIds)->toBase()
            ->whereIn('trx_type', ['penjualan', 'bahan_produksi', 'produksi'])
            ->get(['product_id', 'trx_type', 'trx_id', 'harga_satuan']);
        foreach ($rows as $row) {
            $values[$row->product_id . ':' . $row->trx_type . ':' . $row->trx_id] = (float) $row->harga_satuan;
        }

        return $values;
    }

    /** Adds the change of the adjusted ingredients to the cost of juice made for a sale. Returns those sales. */
    private function restateProductions(): array
    {
        $after = $this->unitValues(array_keys($this->newHpp));
        $changed = [];
        foreach ($this->productions as $production) {
            if ($this->postedAt && ($this->skips('production', $production->id) || ! $this->after($production->created_at))) {
                continue;
            }
            $delta = 0.0;
            foreach ($this->details[$production->id] ?? [] as $detail) {
                $key = $this->ledgerOf($detail->product_id) . ':bahan_produksi:' . $production->id;
                if (isset($after[$key], $this->before[$key])) {
                    $delta += (float) $detail->quantity * ($after[$key] - $this->before[$key]);
                }
            }
            if (abs($delta) < self::EPSILON) {
                continue;
            }

            // Runs from before hpp_per_unit existed are valued by the ledger's fallback.
            $old = $production->hpp_per_unit !== null ? (float) $production->hpp_per_unit
                : ($this->before[$this->ledgerOf($production->product_id) . ':produksi:' . $production->id] ?? 0.0);
            $new = round(max(0.0, $old + $delta / (float) $production->quantity), 3);
            DB::table('production')->where('id', $production->id)->update(['hpp_per_unit' => $new]);
            $this->audit[] = [
                'table_name' => 'production', 'row_id' => $production->id,
                'old_hpp' => $production->hpp_per_unit, 'new_hpp' => $new,
                'old_subtotal_hpp' => null, 'new_subtotal_hpp' => null,
            ];
            $changed[$production->pos_id][$this->ledgerOf($production->product_id)] = true;
        }

        return $changed;
    }

    private function restateLines(array $after, array $changedPos): float
    {
        $difference = 0.0;
        foreach ($this->lines as $line) {
            // A line also counts when it was written again (note edited) after the posting.
            if ($this->postedAt && ($this->skips('pos_transaction_detail', $line->id)
                || ! ($this->after($this->soldAt[$line->pos_id] ?? null) || $this->after($line->created_at)))) {
                continue;
            }
            $hpp = $line->type === 'parcel'
                ? $this->parcelHpp($line, $after)
                : $this->lineHpp($line, $after, $changedPos);
            if ($hpp === null) {
                continue;
            }

            $unit = round($hpp, 2);
            $subtotal = round($hpp * (float) $line->quantity, 3);
            if (abs($unit - (float) $line->hpp) < 0.005 && abs($subtotal - (float) $line->subtotal_hpp) < 0.0005) {
                continue;
            }

            // The query builder leaves updated_at alone: the list shows "edited" from it.
            DB::table('pos_transaction_detail')->where('id', $line->id)->update(['hpp' => $unit, 'subtotal_hpp' => $subtotal]);
            $this->audit[] = [
                'table_name' => 'pos_transaction_detail', 'row_id' => $line->id,
                'old_hpp' => $line->hpp, 'new_hpp' => $unit,
                'old_subtotal_hpp' => $line->subtotal_hpp, 'new_subtotal_hpp' => $subtotal,
            ];
            $difference += $subtotal - (float) $line->subtotal_hpp;
        }

        return round($difference, 6);
    }

    /** A product or juice line: what the ledger now books per unit of it, or null when it does not change. */
    private function lineHpp(object $line, array $after, array $changedPos): ?float
    {
        $ledger = $this->ledgerOf($line->product_id);
        $key = $ledger . ':penjualan:' . $line->pos_id;
        // Cancelling restates only what the ledger moved, so the adjusted products take the same test as the rest.
        if ($this->postedAt === null && isset($this->newHpp[$ledger])) {
            return $after[$key] ?? $this->newHpp[$ledger];
        }
        if (! isset($after[$key])) {
            return null;
        }
        $moved = abs($after[$key] - ($this->before[$key] ?? $after[$key])) >= self::EPSILON;

        return $moved || isset($changedPos[$line->pos_id][$ledger]) ? $after[$key] : null;
    }

    /**
     * One parcel set keeps its cost except for the adjusted ingredients and packaging. Rows are matched to the line
     * the way PosSettlement::parcelHpp priced them.
     */
    private function parcelHpp(object $line, array $after): ?float
    {
        $all = $this->parcelRows[$line->pos_id] ?? collect();
        $rows = $all->where('pos_detail_id', $line->id);
        $sets = (float) $line->quantity;
        if ($rows->isEmpty()) {
            $rows = $all->where('production_id', $line->product_id)->whereNull('pos_detail_id');
            $sets = (float) $this->lines->where('pos_id', $line->pos_id)->where('type', 'parcel')
                ->where('product_id', $line->product_id)->sum('quantity');
        }

        $change = function (int|string|null $productId) use ($line, $after): float {
            $key = $this->ledgerOf($productId) . ':penjualan:' . $line->pos_id;

            return isset($after[$key], $this->before[$key]) ? $after[$key] - $this->before[$key] : 0.0;
        };
        $delta = $sets > 0 ? $rows->sum(fn ($row) => (float) $row->quantity * $change($row->product_id)) / $sets : 0.0;
        $delta += $line->parcel_id ? $change($line->parcel_id) : 0.0;

        return abs($delta) < self::EPSILON ? null : max(0.0, (float) $line->hpp + $delta);
    }
}
