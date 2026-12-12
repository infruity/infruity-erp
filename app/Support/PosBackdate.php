<?php

namespace App\Support;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** A sale entered after it happened ("transaksi susulan"). */
final class PosBackdate
{
    public const MAX_DAYS = 7;

    /** When the sale took place, from the form's "Y-m-d\TH:i"; null for a sale happening now. */
    public static function parse(?string $value): ?Carbon
    {
        if ($value === null || $value === '') {
            return null;
        }

        $soldAt = Carbon::createFromFormat('Y-m-d\TH:i', $value)->startOfMinute();

        if ($soldAt->isFuture()) {
            throw ValidationException::withMessages(['backdated_at' => 'Waktu transaksi tidak boleh di masa depan.']);
        }
        if ($soldAt->lt(now()->subDays(self::MAX_DAYS)->startOfDay())) {
            throw ValidationException::withMessages(['backdated_at' => 'Transaksi susulan paling lama ' . self::MAX_DAYS . ' hari ke belakang.']);
        }

        return $soldAt;
    }

    /** Every product whose stock a saved sale takes: lines, parcel packaging and contents, juice ingredients. */
    public static function productIds(int $posId): array
    {
        $lines = DB::table('pos_transaction_detail')->where('pos_id', $posId)->whereNull('deleted_at')->get(['product_id', 'parcel_id']);

        return $lines->pluck('product_id')
            ->merge($lines->pluck('parcel_id'))
            ->merge(DB::table('production_parcel_detail')->where('pos_id', $posId)->pluck('product_id'))
            ->merge(DB::table('production_detail')->join('production', 'production.id', '=', 'production_detail.production_id')
                ->where('production.pos_id', $posId)->pluck('production_detail.product_id'))
            ->filter()->unique()->values()->all();
    }

    /**
     * A stock opname counted the shelf after the goods of this sale had already left it, so its correction covers
     * them; taking them out again would count them twice.
     */
    public static function assertNotCounted(Carbon $soldAt, $branchId, array $productIds): void
    {
        $counted = DB::table('stock_opname')
            ->join('products', 'products.id', '=', 'stock_opname.product_id')
            ->where('stock_opname.status', 'selesai')
            ->where('stock_opname.branch_id', $branchId)
            ->whereIn('stock_opname.product_id', $productIds)
            ->where('stock_opname.created_at', '>=', $soldAt)
            ->orderByDesc('stock_opname.created_at')
            ->first(['products.name', 'stock_opname.created_at']);

        if ($counted) {
            throw ValidationException::withMessages(['backdated_at' => "Stok \"{$counted->name}\" sudah diopname pada "
                . Carbon::parse($counted->created_at)->format('d/m/Y H:i')
                . '. Waktu transaksi susulan harus sesudah opname tersebut.']);
        }
    }
}
