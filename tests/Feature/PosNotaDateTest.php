<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\QaFixtures;
use Tests\TestCase;

/**
 * Which day a Pending note counts on (owner's decision, 2026-12-30): the day it is paid, unless the cashier picked another
 * date in Tanggal Transaksi. Before, it kept the day it was saved while the money and the stock were booked today.
 * Run: php vendor/bin/phpunit -c phpunit.mysql.xml --filter PosNotaDateTest
 */
class PosNotaDateTest extends TestCase
{
    use QaFixtures;

    private int $branch;
    private int $fruit;

    protected function setUp(): void
    {
        parent::setUp();
        $this->requireMysqlTestDatabase();
        $this->rememberCommittedBaseline();
        $this->branch = $this->makeBranch('TGL');
        $this->fruit = $this->makeProduct('Salak', 20000);
        $this->giveStock($this->fruit, $this->branch, 10);
        $this->actAsRole($this->makeUser($this->superAdminRoleId()), 1);
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        $this->cleanCommittedRows();
        parent::tearDown();
    }

    public function test_an_older_pending_note_counts_on_the_day_it_is_paid(): void
    {
        $pos = $this->savedDaysAgo(2);

        $this->pay($pos);

        $this->assertSame(now()->toDateString(), $this->dateOf($pos));
    }

    public function test_an_older_pending_note_paid_on_delivery_counts_on_that_day(): void
    {
        $pos = $this->savedDaysAgo(2);

        $this->putJson("/delivery-order/set-selesai/{$pos}", ['nominal' => '20000'])->assertOk()->assertJson(['success' => true]);

        $this->assertSame('paid', DB::table('pos_transaction')->where('id', $pos)->value('status'));
        $this->assertSame(now()->toDateString(), $this->dateOf($pos));
    }

    public function test_a_date_the_cashier_picked_is_kept_when_paid(): void
    {
        $picked = now()->subDays(3)->toDateString();
        $pos = $this->save($picked);

        $this->pay($pos);

        $this->assertSame($picked, $this->dateOf($pos));
    }

    public function test_processing_an_order_fills_in_the_date_it_is_for(): void
    {
        $tomorrow = now()->addDay()->toDateString();

        $this->get('/order-book/' . $this->orderFor($tomorrow) . '/order')->assertOk()
            ->assertSee('name="date" value="' . $tomorrow . '"', false);
    }

    public function test_processing_a_late_order_does_not_backdate_it(): void
    {
        $this->get('/order-book/' . $this->orderFor(now()->subDay()->toDateString()) . '/order')->assertOk()
            ->assertSee('name="date" value="' . now()->toDateString() . '"', false);
    }

    private function orderFor(string $date): int
    {
        DB::table('user_branch')->insert(['user_id' => auth()->id(), 'branch_id' => $this->branch]);

        return DB::table('order_book')->insertGetId([
            'invoice_number' => 'ORD' . random_int(100000, 999999),
            'branch_id' => $this->branch,
            'date' => $date,
            'status' => 'process',
            'created_by' => auth()->id(),
            'created_at' => now(),
        ]);
    }

    public function test_the_reopened_form_shows_today_for_an_untouched_date(): void
    {
        $pos = $this->savedDaysAgo(2);

        $this->get("/pos/{$pos}/edit")->assertOk()
            ->assertSee('name="date" value="' . now()->toDateString() . '" data-follows-today', false);
    }

    public function test_the_reopened_form_shows_the_picked_date(): void
    {
        $picked = now()->subDays(3)->toDateString();
        $pos = $this->save($picked);

        $this->get("/pos/{$pos}/edit")->assertOk()
            ->assertSee('name="date" value="' . $picked . '"', false)
            ->assertDontSee('data-follows-today>', false);
    }

    /** A Pending note saved that many days ago with the form's default date. */
    private function savedDaysAgo(int $days): int
    {
        $this->travelTo(now()->subDays($days));
        $pos = $this->save(now()->toDateString());
        $this->travelBack();

        return $pos;
    }

    private function save(string $date): int
    {
        return (int) $this->postJson('/pos/save-transaction', [
            'customer_id' => null, 'date' => $date, 'invoice_number' => 'INVQA' . Str::upper(Str::random(8)),
            'items' => [['id' => $this->fruit, 'price' => 20000, 'qty' => 1, 'discount' => 0, 'total_input' => 20000]],
            'subtotal' => 20000, 'total' => 20000, 'discount' => 0, 'ongkir' => 0, 'discount_ongkir' => 0,
            'status' => 'draft', 'branch_id' => $this->branch,
        ])->assertOk()->json('transaksi_id');
    }

    private function pay(int $pos): void
    {
        $this->postJson('/pos/savePayment', [
            'idempotency_key' => (string) Str::uuid(), 'date' => now()->toDateString(), 'transaction_id' => $pos,
            'payments' => [['payment_id' => $this->paymentMethodId('Cash'), 'amount' => '20.000']], 'total_payment' => 20000,
        ])->assertOk();
    }

    private function dateOf(int $pos): string
    {
        return substr((string) DB::table('pos_transaction')->where('id', $pos)->value('date'), 0, 10);
    }
}
