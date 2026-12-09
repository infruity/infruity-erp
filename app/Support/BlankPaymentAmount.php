<?php

namespace App\Support;

/**
 * The payment page sends an emptied amount box as "", which Laravel turns into null before validation, and "required"
 * then refuses it ("payments.0.amount wajib diisi"). A cashier who clears the box means Rp0: the sale stays "Belum Bayar".
 */
class BlankPaymentAmount
{
    /** Rows that carry an `amount` key left empty get "0"; a row without the key stays invalid. */
    public static function asZero(mixed $payments): mixed
    {
        if (! is_array($payments)) {
            return $payments;
        }

        return array_map(function ($row) {
            if (is_array($row) && array_key_exists('amount', $row) && ($row['amount'] === null || trim((string) $row['amount']) === '')) {
                $row['amount'] = '0';
            }

            return $row;
        }, $payments);
    }
}
