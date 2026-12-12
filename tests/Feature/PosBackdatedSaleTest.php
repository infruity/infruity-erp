<?php

namespace Tests\Feature;

use App\Support\InventorySnapshot;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\QaFixtures;
use Tests\TestCase;

/**
 * Transaksi susulan: a sale typed in after it happened keeps its own time in the nota and the stock ledger, while the
 * money is recorded on the day it is typed in.
 * Run: php vendor/bin/phpunit -c phpunit.mysql.xml
 */
class PosBackdatedSaleTest extends TestCase
{
    use QaFixtures;

    private int $branch;
    private int $fruit;
    private int $cash;

    protected function setUp(): void
    {
        parent::setUp();
        $this->requireMysqlTestDatabase();
        // saveTransaction disconnects the database, so DatabaseTransactions cannot isolate these tests.
        $this->rememberCommittedBaseline();

        // The opening stock is older than any susulan.
        Carbon::setTestNow(Carbon::today()->subDays(10)->setTime(8, 0));
        $this->branch = $this->makeBranch('SUSULAN');
        $this->fruit = $this->makeProduct('Apel', 40000);
        $this->giveStock($this->fruit, $this->branch, 10, 10000);
        $this->cash = $this->paymentMethodId('Cash');
        $this->actAsRole($this->makeUser($this->superAdminRoleId()), 1);
        // Noon, so that "a few hours ago" is still today.
        Carbon::setTestNow(Carbon::parse(date('Y-m-d') . ' 12:00:00'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        $this->cleanCommittedRows();
        parent::tearDown();
    }

    private function save(?Carbon $soldAt)
    {
        return $this->postJson('/pos/save-transaction', [
            'customer_id' => null, 'date' => date('Y-m-d'), 'backdated_at' => $soldAt?->format('Y-m-d\TH:i'),
            'invoice_number' => 'INVQA' . Str::upper(Str::random(8)),
            'items' => [['id' => $this->fruit, 'price' => 40000, 'qty' => 2, 'discount' => 0, 'total_input' => 80000]],
            'subtotal' => 80000, 'total' => 80000, 'discount' => 0, 'ongkir' => 0, 'discount_ongkir' => 0,
            'status' => 'draft', 'branch_id' => $this->branch,
        ]);
    }

    private function pay(int $pos)
    {
        return $this->postJson('/pos/savePayment', [
            'idempotency_key' => (string) Str::uuid(), 'date' => date('Y-m-d'), 'transaction_id' => $pos,
            'payments' => [['payment_id' => $this->cash, 'amount' => '80.000']], 'total_payment' => 80000,
        ]);
    }

    private function opname(Carbon $at): void
    {
        DB::table('stock_opname')->insert([
            'code' => 'SO-QA-' . Str::upper(Str::random(8)), 'date' => $at->toDateString(), 'branch_id' => $this->branch,
            'status' => 'selesai', 'product_id' => $this->fruit, 'stock' => 10, 'real_stock' => 10, 'difference' => 0,
            'avg_price' => 10000, 'created_by' => 1, 'created_at' => $at, 'updated_at' => $at,
        ]);
    }

    private function sale(int $id): object
    {
        return DB::table('pos_transaction')->where('id', $id)->first();
    }

    public function test_a_backdated_sale_keeps_its_time_after_payment_and_the_money_is_dated_today(): void
    {
        $soldAt = now()->subDays(2)->setTime(15, 30);
        $id = (int) $this->save($soldAt)->assertOk()->json('transaksi_id');
        $this->pay($id)->assertOk()->assertJson(['success' => true]);

        $sale = $this->sale($id);
        $this->assertSame($soldAt->format('Y-m-d H:i:00'), $sale->created_at);
        $this->assertSame($soldAt->toDateString(), substr($sale->date, 0, 10));
        $this->assertNotNull($sale->backdated_input_at);
        $this->assertSame(date('Y-m-d'), substr(DB::table('pos_payment')->where('pos_id', $id)->value('date'), 0, 10));
        $this->assertSame(8.0, InventorySnapshot::stockAvailable([$this->fruit], $this->branch)[$this->fruit]);
    }

    public function test_a_sale_without_a_chosen_time_happens_when_it_is_paid(): void
    {
        $id = (int) $this->save(null)->assertOk()->json('transaksi_id');
        Carbon::setTestNow(now()->addHour());
        $this->pay($id)->assertOk();

        $sale = $this->sale($id);
        $this->assertSame(now()->format('Y-m-d H:i:s'), $sale->created_at);
        $this->assertNull($sale->backdated_input_at);
    }

    public function test_the_time_must_be_within_the_last_seven_days_and_not_in_the_future(): void
    {
        $this->save(now()->subDays(8))->assertStatus(422)->assertJsonValidationErrors('backdated_at');
        $this->save(now()->addMinutes(5))->assertStatus(422)->assertJsonValidationErrors('backdated_at');
        $this->save(now()->subDays(7)->startOfDay())->assertOk();
    }

    public function test_a_time_before_the_last_stock_opname_is_refused(): void
    {
        $this->opname(now()->subDay());

        $this->save(now()->subDays(2))->assertStatus(422)->assertJson(['success' => false]);
        $this->save(now()->subHours(2))->assertOk();
    }

    public function test_an_opname_finished_before_payment_blocks_the_backdated_sale(): void
    {
        $id = (int) $this->save(now()->subDays(2))->assertOk()->json('transaksi_id');
        $this->opname(now()->subMinute());

        $this->pay($id)->assertStatus(422)->assertJsonValidationErrors('backdated_at');
        $this->assertSame('draft', $this->sale($id)->status);
    }
}
