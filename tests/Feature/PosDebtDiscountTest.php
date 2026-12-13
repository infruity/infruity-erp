<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\QaFixtures;
use Tests\TestCase;

/**
 * Owner decision 2026-12-13: Diskon Nota stays editable on a "Belum Bayar" note as long as no money came in, so a
 * cashier who saved the note before typing the discount does not have to delete it and type it again.
 * Run: php vendor/bin/phpunit -c phpunit.mysql.xml --filter PosDebtDiscountTest
 */
class PosDebtDiscountTest extends TestCase
{
    use QaFixtures;

    private int $branch;
    private int $fruit;
    private int $cash;

    protected function setUp(): void
    {
        parent::setUp();
        $this->requireMysqlTestDatabase();
        $this->rememberCommittedBaseline();
        $this->branch = $this->makeBranch('DISKON');
        $this->fruit = $this->makeProduct('Apel', 40000);
        $this->giveStock($this->fruit, $this->branch, 20);
        $this->cash = $this->paymentMethodId('Cash');
        $this->actAsRole($this->makeUser($this->superAdminRoleId()), 1);
    }

    protected function tearDown(): void
    {
        $this->cleanCommittedRows();
        parent::tearDown();
    }

    public function test_an_unpaid_debt_can_be_discounted_to_zero_and_then_closed(): void
    {
        $pos = $this->unpaidDebt();

        $this->discount($pos, 100, 'percent')->assertOk()->assertJson(['total' => 0]);
        $this->pay($pos, 0)->assertOk();

        $row = $this->row($pos);
        $this->assertSame('paid', $row->status);
        $this->assertEquals(0, $row->total);
    }

    public function test_a_partial_discount_keeps_the_debt_and_leaves_shipping_alone(): void
    {
        $pos = $this->unpaidDebt();

        $this->postJson("/pos/payment/{$pos}/totals", ['discount' => 5000, 'discount_type' => 'amount', 'ongkir' => 99000])
            ->assertOk()->assertJson(['total' => 35000]);

        $row = $this->row($pos);
        $this->assertSame('debt', $row->status);
        $this->assertEquals(35000, $row->total);
        $this->assertEquals(0, $row->ongkir);
    }

    public function test_the_discount_is_locked_once_money_came_in(): void
    {
        $pos = $this->unpaidDebt();
        $this->pay($pos, 10000)->assertOk();

        $this->discount($pos, 100, 'percent')->assertStatus(422);

        $this->assertEquals(40000, $this->row($pos)->total);
    }

    public function test_the_discount_is_locked_once_a_voucher_was_used(): void
    {
        $pos = $this->unpaidDebt();
        DB::table('pos_transaction')->where('id', $pos)->update(['voucher' => 5000]);

        $this->discount($pos, 100, 'percent')->assertStatus(422);
    }

    /** An imported or hand-fixed note whose total is not its lines must not be silently recalculated. */
    public function test_a_debt_whose_total_does_not_match_its_lines_is_left_alone(): void
    {
        $pos = $this->unpaidDebt();
        DB::table('pos_transaction')->where('id', $pos)->update(['total' => 55000]);

        $this->discount($pos, 10, 'percent')->assertStatus(422);

        $this->assertEquals(55000, $this->row($pos)->total);
    }

    public function test_the_payment_page_offers_the_discount_box_only_while_no_money_came_in(): void
    {
        $pos = $this->unpaidDebt();

        $this->get(route('pos.payment', $pos))->assertOk()->assertSee('x-model="discountInput"', false)
            ->assertDontSee('x-model="ongkirInput"', false);

        $this->pay($pos, 10000)->assertOk();

        $this->get(route('pos.payment', $pos))->assertOk()->assertDontSee('x-model="discountInput"', false);
    }

    private function unpaidDebt(): int
    {
        $pos = (int) $this->postJson('/pos/save-transaction', [
            'customer_id' => null, 'date' => date('Y-m-d'), 'invoice_number' => 'INVQA' . Str::upper(Str::random(8)),
            'items' => [['id' => $this->fruit, 'price' => 40000, 'qty' => 1, 'discount' => 0, 'total_input' => 40000]],
            'subtotal' => 40000, 'total' => 40000, 'discount' => 0, 'ongkir' => 0, 'discount_ongkir' => 0,
            'status' => 'draft', 'branch_id' => $this->branch,
        ])->assertOk()->json('transaksi_id');
        $this->pay($pos, 0)->assertOk();
        $this->assertSame('debt', $this->row($pos)->status);

        return $pos;
    }

    private function discount(int $pos, int $value, string $type)
    {
        return $this->postJson("/pos/payment/{$pos}/totals", ['discount' => $value, 'discount_type' => $type, 'ongkir' => 0]);
    }

    private function pay(int $pos, int $amount)
    {
        return $this->postJson('/pos/savePayment', [
            'idempotency_key' => (string) Str::uuid(), 'date' => date('Y-m-d'), 'transaction_id' => $pos,
            'payments' => [['payment_id' => $this->cash, 'amount' => number_format($amount, 0, ',', '.')]],
            'total_payment' => $amount,
        ]);
    }

    private function row(int $pos): object
    {
        return DB::table('pos_transaction')->find($pos);
    }
}
