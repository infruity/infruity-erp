<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Str;
use Modules\Master\Entities\Product;
use Tests\Support\QaFixtures;
use Tests\TestCase;

/**
 * The phone parcel form has no packaging picker and saves the default packaging ("Belum dikemas"). It stands for
 * "no packaging", so it has no stock of its own and must not stop a parcel from being saved or paid.
 * Run: php vendor/bin/phpunit -c phpunit.mysql.xml --filter PosDefaultPackagingTest
 */
class PosDefaultPackagingTest extends TestCase
{
    use QaFixtures;

    private int $branch;
    private int $apple;
    private int $unpacked;

    protected function setUp(): void
    {
        parent::setUp();
        $this->requireMysqlTestDatabase();
        $this->rememberCommittedBaseline();
        $this->branch = $this->makeBranch('KEMAS');
        $this->apple = $this->makeProduct('Apel');
        $this->giveStock($this->apple, $this->branch, 20);
        $this->unpacked = $this->makePackaging('Belum dikemas', true);
        $this->actAsRole($this->makeUser($this->superAdminRoleId()), 1);
    }

    protected function tearDown(): void
    {
        $this->cleanCommittedRows();
        parent::tearDown();
    }

    private function makePackaging(string $label, bool $default): int
    {
        $id = $this->makeProduct($label, 0);
        DB::table('products')->where('id', $id)->update(['tipe' => 'kemasan', 'is_default' => $default ? 1 : 0]);

        return $id;
    }

    private function runMigration(): void
    {
        (require database_path('migrations/2026_12_03_000001_make_default_packaging_stockless.php'))->up();
    }

    private function saveParcel(int $packaging)
    {
        $name = (string) DB::table('products')->where('id', $packaging)->value('name');

        return $this->postJson('/pos/save-transaction', [
            'customer_id' => null, 'date' => date('Y-m-d'), 'invoice_number' => 'INVQA' . Str::upper(Str::random(8)),
            'items' => [['id' => 'parcela', 'price' => 150000, 'qty' => 1, 'discount' => 0, 'total_input' => 0]],
            'parcel' => [['id' => 'parcela', 'qty' => 1, 'budget' => 150000, 'fee' => 0,
                'kemasan' => $name, 'kemasanId' => $packaging, 'kemasanPrice' => 0,
                'data' => [['product' => $this->apple, 'qty' => 2, 'price' => 150000]]]],
            'subtotal' => 150000, 'total' => 150000, 'discount' => 0, 'ongkir' => 0, 'discount_ongkir' => 0,
            'status' => 'draft', 'branch_id' => $this->branch,
        ]);
    }

    public function test_parcel_with_the_default_packaging_is_saved_and_paid_without_packaging_stock(): void
    {
        $this->runMigration();

        $pos = (int) $this->saveParcel($this->unpacked)->assertOk()->json('transaksi_id');

        $this->postJson('/pos/savePayment', [
            'idempotency_key' => (string) Str::uuid(), 'date' => date('Y-m-d'), 'transaction_id' => $pos,
            'payments' => [['payment_id' => $this->paymentMethodId('Cash'), 'amount' => '150.000']], 'total_payment' => 150000,
        ])->assertOk();

        $this->assertSame('paid', DB::table('pos_transaction')->where('id', $pos)->value('status'));
        // Only the fruit costs something: 2 x Rp10.000.
        $this->assertSame(20000.0, (float) DB::table('pos_transaction_detail')->where('pos_id', $pos)->whereNull('deleted_at')->value('subtotal_hpp'));
    }

    /** "Belum dikemas" means no packaging: the till shows "Parcel 150K", so the saved name and the nota must too. */
    public function test_a_parcel_is_not_named_after_the_default_packaging(): void
    {
        $this->runMigration();

        $this->assertSame('Parcel 150K', $this->savedParcelName($this->unpacked));
    }

    public function test_a_parcel_keeps_the_name_of_a_real_packaging(): void
    {
        $basket = $this->makePackaging('Keranjang QA', false);
        $this->giveStock($basket, $this->branch, 5);

        $name = DB::table('products')->where('id', $basket)->value('name');

        $this->assertSame("Parcel {$name}-150K", $this->savedParcelName($basket));
    }

    private function savedParcelName(int $packaging): string
    {
        $pos = (int) $this->saveParcel($packaging)->assertOk()->json('transaksi_id');

        return (string) DB::table('pos_transaction_detail as d')->join('products as p', 'p.id', '=', 'd.product_id')
            ->where('d.pos_id', $pos)->whereNull('d.deleted_at')->value('p.description');
    }

    public function test_a_real_packaging_still_needs_stock(): void
    {
        $this->runMigration();
        $basket = $this->makePackaging('Keranjang', false);
        Exceptions::fake();

        $response = $this->saveParcel($basket);

        // The refusal also reaches the log, so it can be traced on the server.
        Exceptions::assertReported(fn (\Exception $e) => str_contains($e->getMessage(), 'tidak mencukupi'));

        $this->assertNotSame(200, $response->status());
        $this->assertStringContainsString('tidak mencukupi', (string) $response->json('message'));
        $this->assertFalse((bool) DB::table('products')->where('id', $basket)->value('is_service'));
    }

    public function test_changing_the_category_of_the_default_packaging_keeps_it_stockless(): void
    {
        $this->runMigration();
        $category = DB::table('products_category')->insertGetId(['name' => 'QA Kemasan ' . Str::random(5), 'created_at' => now(), 'updated_at' => now()]);

        $product = Product::findOrFail($this->unpacked);
        $product->category_id = $category;
        $product->save();

        $this->assertTrue((bool) DB::table('products')->where('id', $this->unpacked)->value('is_service'));
    }
}
