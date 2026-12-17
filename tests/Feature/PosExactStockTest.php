<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\QaFixtures;
use Tests\TestCase;

/**
 * Quantities are added up as floats, and 1.08 + 1.24 is 2.3200000000000003: a sale of exactly the stock left was refused
 * with "Stok tersedia: 2.32, dibutuhkan: 2.32" (nota 722, 2026-12-17). It must be saved and paid; 0.01 more must not.
 * Run: php vendor/bin/phpunit -c phpunit.mysql.xml --filter PosExactStockTest
 */
class PosExactStockTest extends TestCase
{
    use QaFixtures;

    private int $branch;
    private int $fruit;

    protected function setUp(): void
    {
        parent::setUp();
        $this->requireMysqlTestDatabase();
        $this->rememberCommittedBaseline();
        $this->branch = $this->makeBranch('PAS');
        $this->fruit = $this->makeProduct('Delima', 65000);
        $this->giveStock($this->fruit, $this->branch, 2.32);
        $this->actAsRole($this->makeUser($this->superAdminRoleId()), 1);
    }

    protected function tearDown(): void
    {
        $this->cleanCommittedRows();
        parent::tearDown();
    }

    public function test_a_sale_of_exactly_the_stock_left_is_saved_and_paid(): void
    {
        $pos = (int) $this->save(1.08)->assertOk()->json('transaksi_id');

        $this->postJson('/pos/savePayment', [
            'idempotency_key' => (string) Str::uuid(), 'date' => date('Y-m-d'), 'transaction_id' => $pos,
            'payments' => [['payment_id' => $this->paymentMethodId('Cash'), 'amount' => '470.000']], 'total_payment' => 470000,
        ])->assertOk();

        $this->assertSame('paid', DB::table('pos_transaction')->where('id', $pos)->value('status'));
    }

    public function test_a_sale_of_more_than_the_stock_left_is_still_refused(): void
    {
        Exceptions::fake();

        $response = $this->save(1.09);

        $this->assertNotSame(200, $response->status());
        $this->assertStringContainsString('tidak mencukupi', (string) $response->json('message'));
    }

    /** One line of loose fruit, plus two parcels holding 0.62 kg of the same fruit each. */
    private function save(float $looseKg): TestResponse
    {
        return $this->postJson('/pos/save-transaction', [
            'customer_id' => null, 'date' => date('Y-m-d'), 'invoice_number' => 'INVQA' . Str::upper(Str::random(8)),
            'items' => [
                ['id' => $this->fruit, 'price' => 65000, 'qty' => $looseKg, 'discount' => 0, 'total_input' => 70000],
                ['id' => 'parcela', 'price' => 200000, 'qty' => 2, 'discount' => 0, 'total_input' => 0],
            ],
            'parcel' => [['id' => 'parcela', 'qty' => 2, 'budget' => 200000, 'fee' => 0,
                'data' => [['product' => $this->fruit, 'qty' => 0.62, 'price' => 200000]]]],
            'subtotal' => 470000, 'total' => 470000, 'discount' => 0, 'ongkir' => 0, 'discount_ongkir' => 0,
            'status' => 'draft', 'branch_id' => $this->branch,
        ]);
    }
}
