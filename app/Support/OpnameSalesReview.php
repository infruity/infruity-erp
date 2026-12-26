<?php

namespace App\Support;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Modules\Transaction\Entities\StockOpname;

/**
 * POS sales recorded after a stock count. Fruit may have left the shelf before the count and been typed in later (the
 * count's difference then already covers the sale), or really sold afterwards (the difference stands). The data cannot
 * tell them apart, so the user answers. A sale answered "before the count" is "late": its quantity is taken off the
 * system stock of the count.
 *
 * Quantities are handled as integer thousandths, so binary float noise never moves a half-cent.
 */
class OpnameSalesReview
{
    /**
     * A decimal column value as exact thousandths. A fourth decimal rounds away from zero, so this matches SQL
     * ROUND(value * 1000) exactly.
     */
    private static function thousandths($value): int
    {
        $text = trim((string) $value);
        $negative = str_starts_with($text, '-');
        [$whole, $fraction] = array_pad(explode('.', ltrim($text, '+-'), 2), 2, '');
        $fraction = str_pad($fraction, 4, '0');
        $amount = (int) $whole * 1000 + (int) substr($fraction, 0, 3);
        if ((int) $fraction[3] >= 5) {
            $amount++;
        }

        return $negative ? -$amount : $amount;
    }

    /** Thousandths rounded to 2 decimals, half away from zero like MySQL ROUND on DECIMAL. */
    private static function toTwoDecimals(int $thousandths): float
    {
        $hundredths = intdiv(abs($thousandths) + 5, 10);

        return ($thousandths < 0 ? -$hundredths : $hundredths) / 100;
    }

    /** As written in messages: 0,15 or -2. */
    public static function quantityText($quantity): string
    {
        return rtrim(rtrim(number_format((float) $quantity, 2, ',', '.'), '0'), ',');
    }

    /** (real - system) rounded to 2 decimals. The list's result filter compares this same value. */
    public static function difference($realStock, $systemStock): float
    {
        return self::toTwoDecimals(self::thousandths($realStock) - self::thousandths($systemStock));
    }

    /**
     * Stock each paid or debt sale recorded after the count took from the counted shelf, in a fixed number of queries
     * for any number of counts. A susulan has an old created_at but was typed in later.
     *
     * @param  iterable<StockOpname>  $counts
     * @return array<int, array<int, int>> count id => [pos id => thousandths]
     */
    public static function salesAfterCounts(iterable $counts): array
    {
        $counts = collect($counts);
        if ($counts->isEmpty()) {
            return [];
        }

        $families = self::families($counts->pluck('product_id')->map(fn ($id) => (int) $id)->unique()->all());
        $rows = self::posRows(
            array_values(array_unique(array_merge(...array_values($families)))),
            $counts->pluck('branch_id')->unique()->values()->all(),
            $counts->min('created_at')->format('Y-m-d H:i:s')
        );

        $result = [];
        foreach ($counts as $count) {
            $family = array_flip($families[(int) $count->product_id]);
            $countedAt = $count->created_at->format('Y-m-d H:i:s');
            $sales = [];
            foreach ($rows as $row) {
                if ((int) $row->branch_id === (int) $count->branch_id && isset($family[(int) $row->product_id])
                    && ($row->created_at > $countedAt || $row->backdated_input_at > $countedAt)) {
                    $sales[(int) $row->pos_id] = ($sales[(int) $row->pos_id] ?? 0) + self::thousandths($row->quantity);
                }
            }
            // Juice made and sold by the same sale takes nothing off the shelf.
            $sales = array_filter($sales);
            ksort($sales);
            $result[$count->id] = $sales;
        }

        return $result;
    }

    /** @return array<int, int> [pos id => thousandths] */
    public static function salesAfterCount(StockOpname $count): array
    {
        return self::salesAfterCounts([$count])[$count->id];
    }

    /** The sales not answered yet at their current quantity. */
    public static function unanswered(StockOpname $count, array $sales): array
    {
        $review = $count->sales_review ?? [];

        return array_filter($sales, fn (int $quantity, int $posId) => ! isset($review[$posId])
            || self::thousandths($review[$posId]['qty']) !== $quantity, ARRAY_FILTER_USE_BOTH);
    }

    /** What the list shows and the answer must send back, so nobody answers for a sale they did not see. */
    public static function summary(array $unanswered): ?array
    {
        if ($unanswered === []) {
            return null;
        }

        return [
            'qty' => self::toTwoDecimals(array_sum($unanswered)),
            'seen' => implode(',', array_map(fn ($posId, $quantity) => "{$posId}:{$quantity}", array_keys($unanswered), $unanswered)),
        ];
    }

    /**
     * Forget answered sales that were cancelled or deleted since, giving a late one's quantity back to the system
     * stock. True when the count's numbers changed. Does not save.
     */
    public static function releaseCancelled(StockOpname $count, array $sales): bool
    {
        return self::apply($count, array_intersect_key($count->sales_review ?? [], $sales));
    }

    /** Record the answer for every unanswered sale. Does not save. */
    public static function answer(StockOpname $count, array $sales, bool $beforeCount): void
    {
        $review = array_intersect_key($count->sales_review ?? [], $sales);
        foreach (self::unanswered($count, $sales) as $posId => $quantity) {
            $review[$posId] = ['qty' => $quantity / 1000, 'late' => $beforeCount];
        }

        self::apply($count, $review);
    }

    /** stock = (stock + what was taken off before) - what is late now. */
    private static function apply(StockOpname $count, array $review): bool
    {
        $change = self::lateQuantity($count->sales_review ?? []) - self::lateQuantity($review);
        $count->sales_review = $review ?: null;
        if ($change === 0) {
            return false;
        }

        $count->stock = self::toTwoDecimals(self::thousandths($count->stock) + $change);
        $count->difference = self::difference($count->real_stock, $count->stock);

        return true;
    }

    private static function lateQuantity(array $review): int
    {
        return array_sum(array_map(
            fn (array $sale) => $sale['late'] ? self::thousandths($sale['qty']) : 0,
            $review
        ));
    }

    /** StockOpname::stockFamily for many products at once. @return array<int, list<int>> product id => family */
    private static function families(array $productIds): array
    {
        $parentOf = DB::table('product_child')->whereIn('product_id', $productIds)->pluck('parent_id', 'product_id')->all();
        $parents = array_values(array_unique(array_map(fn (int $id) => (int) ($parentOf[$id] ?? $id), $productIds)));
        $children = DB::table('product_child')->whereIn('parent_id', $parents)->get(['parent_id', 'product_id'])->groupBy('parent_id');

        $families = [];
        foreach ($productIds as $id) {
            $parent = (int) ($parentOf[$id] ?? $id);
            $families[$id] = array_merge([$parent], ($children[$parent] ?? collect())->map(fn ($row) => (int) $row->product_id)->all());
        }

        return $families;
    }

    /**
     * The POS sources of database/sql/transaction_stock.sql, with the same filters, plus the productions a sale made to
     * order (juice): their ingredients leave the shelf, and their output is what the sale line then takes.
     */
    private static function posRows(array $productIds, array $branchIds, string $since): \Illuminate\Support\Collection
    {
        $source = fn (Builder $query, string $sale, string $product, string $quantity = 'quantity') => $query
            ->join('pos_transaction', 'pos_transaction.id', '=', "{$sale}.pos_id")
            ->whereIn($product, $productIds)
            ->whereIn('pos_transaction.branch_id', $branchIds)
            ->whereIn('pos_transaction.status', ['paid', 'debt'])
            ->whereNull('pos_transaction.deleted_at')
            ->where(fn ($where) => $where->where('pos_transaction.created_at', '>', $since)
                ->orWhere('pos_transaction.backdated_input_at', '>', $since))
            ->select(
                "{$sale}.pos_id", "{$product} as product_id",
                $quantity === 'quantity' ? "{$query->from}.quantity" : DB::raw($quantity),
                'pos_transaction.branch_id', 'pos_transaction.created_at', 'pos_transaction.backdated_input_at'
            );
        $lines = fn (string $product) => $source(
            DB::table('pos_transaction_detail')->whereNull('pos_transaction_detail.deleted_at'),
            'pos_transaction_detail', "pos_transaction_detail.{$product}"
        );
        $posted = fn (Builder $query) => $query->whereIn('production.status', ['posting', 'complete']);

        return $lines('product_id')
            ->unionAll($lines('parcel_id'))
            ->unionAll($source(DB::table('production_parcel_detail'), 'production_parcel_detail', 'production_parcel_detail.product_id'))
            ->unionAll($source(
                $posted(DB::table('production_detail')->join('production', 'production.id', '=', 'production_detail.production_id')),
                'production', 'production_detail.product_id'
            ))
            ->unionAll($source($posted(DB::table('production')), 'production', 'production.product_id', '-production.quantity as quantity'))
            ->get();
    }
}
