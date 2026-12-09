<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * A sale line's money is the stored subtotal (net of the line discount), never price x quantity: the cashier may type the
 * total and the quantity worked out from it is kept to two decimals (Rp 24.000 at Rp 45.000/kg is 0,53 kg, and
 * 0,53 x 45.000 = 23.850). Quantity stays two decimals by decision of 2026-12-09; only the money must not follow it.
 */
final class SaleLineAmountTest extends TestCase
{
    /** @return array<string, array{0: string}> */
    public static function saleLineViews(): array
    {
        return [
            'nota' => ['Modules/Pos/Resources/views/pos/receipt.blade.php'],
            'nota cetak' => ['Modules/Pos/Resources/views/pos/print2.blade.php'],
            'laporan' => ['Modules/Report/Http/Controllers/ReportController.php'],
        ];
    }

    /** @dataProvider saleLineViews */
    #[\PHPUnit\Framework\Attributes\DataProvider('saleLineViews')]
    public function test_no_sale_line_money_is_worked_out_from_price_times_quantity(string $path): void
    {
        $source = file_get_contents(base_path($path));

        foreach (['$item->price * $item->quantity', '$detail->price * $detail->quantity', '$harga_satuan * $detail->quantity'] as $pattern) {
            $this->assertStringNotContainsString($pattern, $source, "$path: $pattern");
        }
    }
}
