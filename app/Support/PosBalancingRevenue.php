<?php

namespace App\Support;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** What POS balancing adds to (or takes from) revenue, dated by the sale it corrects. */
class PosBalancingRevenue
{
    /** @return Collection<string, string> sale date => amount */
    public static function byDate(array $branchIds, ?int $branchId, string $from, string $to): Collection
    {
        return DB::table('pos_balancing as balancing')
            ->join('pos_transaction as sale', 'sale.id', '=', 'balancing.pos_id')
            ->whereNull('sale.deleted_at')
            ->whereIn('sale.status', ['paid', 'debt'])
            ->whereIn('sale.branch_id', $branchIds)
            ->when($branchId !== null, fn ($query) => $query->where('sale.branch_id', $branchId))
            ->whereBetween('sale.date', [$from, $to])
            ->groupBy('sale.date')
            ->select('sale.date', DB::raw('SUM(balancing.amount) AS amount'))
            ->pluck('amount', 'date');
    }

    /**
     * Balancing of the paid or owed sales dated in the period, for reports that leave it out (the line-based profit
     * report shows it only as a note). The caller scopes the branch on `sale.branch_id` the way its report does.
     */
    public static function salesInPeriod(string $from, string $to): Builder
    {
        return DB::table('pos_balancing as balancing')
            ->join('pos_transaction as sale', 'sale.id', '=', 'balancing.pos_id')
            ->whereNull('sale.deleted_at')
            ->whereIn('sale.status', ['paid', 'debt'])
            ->whereBetween('sale.date', [$from, $to]);
    }
}
