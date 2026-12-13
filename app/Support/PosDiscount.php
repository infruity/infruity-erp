<?php

namespace App\Support;

use Modules\Pos\Entities\Payment;

/**
 * Diskon Nota and Diskon Ongkir of a POS sale: a number plus the unit the cashier picked ('percent' or 'amount').
 * A row without a unit was saved before the choice existed and keeps the old reading: 100 or less is a percentage,
 * above that it is rupiah.
 */
class PosDiscount
{
    public const PERCENT = 'percent';

    public const AMOUNT = 'amount';

    public static function isPercent(float|int|string|null $value, ?string $type): bool
    {
        $value = (float) $value;

        return $value > 0 && ($type === self::PERCENT || (! $type && $value <= 100));
    }

    /**
     * A "Belum Bayar" note that no money or voucher has touched may still get its Diskon Nota (owner's decision,
     * 2026-12-13). Draft-like sales are editable anyway and are not this method's business.
     */
    public static function isUntouchedDebt(object $pos): bool
    {
        return $pos->status === 'debt'
            && (float) $pos->paid <= 0
            && (float) $pos->voucher <= 0
            && (float) Payment::where('pos_id', $pos->id)->sum('total') - (float) Payment::where('pos_id', $pos->id)->sum('return') <= 0;
    }

    /** The discount in rupiah, taken from $base. */
    public static function amount(float|int|string|null $value, ?string $type, float|int|string|null $base): float
    {
        return self::isPercent($value, $type) ? (float) $base * (float) $value / 100 : (float) $value;
    }

    /** The unit a stored discount is read with, to preselect the Rp / % buttons. */
    public static function typeOf(float|int|string|null $value, ?string $type): string
    {
        return $type ?: (self::isPercent($value, null) ? self::PERCENT : self::AMOUNT);
    }

    /**
     * Revenue of a sale, for queries on pos_transaction: the stored total without the shipping inside it, that is the
     * shipping cost after its own discount. Shipping is not revenue (owner's decision, 2026-11-27). The procedures in
     * database/sql/function.sql carry the same expression.
     */
    public static function revenueSql(string $table = 'pos_transaction'): string
    {
        $shipping = "COALESCE({$table}.ongkir, 0) - (" . self::sql("{$table}.ongkir_discount", "{$table}.ongkir_discount_type", "{$table}.ongkir") . ')';
        $revenue = "COALESCE({$table}.total, 0) - (CASE WHEN {$shipping} > 0 THEN {$shipping} ELSE 0 END)";

        return "CASE WHEN {$revenue} > 0 THEN {$revenue} ELSE 0 END";
    }

    /** The same rule as amount(), for report queries. The arguments are column names written in code. */
    public static function sql(string $value, string $type, string $base): string
    {
        return "CASE WHEN COALESCE({$value}, 0) > 0 AND ({$type} = 'percent' OR ({$type} IS NULL AND {$value} <= 100))"
            . " THEN COALESCE({$base}, 0) * {$value} / 100 ELSE COALESCE({$value}, 0) END";
    }
}
