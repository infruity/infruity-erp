<?php

namespace Tests\Unit;

use App\Support\BlankPaymentAmount;
use PHPUnit\Framework\TestCase;

class BlankPaymentAmountTest extends TestCase
{
    public function test_an_emptied_amount_box_is_read_as_rp0(): void
    {
        foreach ([null, '', '  '] as $blank) {
            $rows = BlankPaymentAmount::asZero([['payment_id' => 1, 'amount' => $blank], ['payment_id' => 2, 'amount' => '5.000']]);

            $this->assertSame('0', $rows[0]['amount']);
            $this->assertSame('5.000', $rows[1]['amount']);
        }
    }

    public function test_a_row_without_an_amount_and_a_non_list_stay_as_they_are(): void
    {
        $this->assertSame([['payment_id' => 1]], BlankPaymentAmount::asZero([['payment_id' => 1]]));
        $this->assertNull(BlankPaymentAmount::asZero(null));
        $this->assertSame('x', BlankPaymentAmount::asZero('x'));
        $this->assertSame([0], BlankPaymentAmount::asZero([0]));
    }
}
