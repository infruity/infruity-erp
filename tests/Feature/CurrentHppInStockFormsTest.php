<?php

namespace Tests\Feature;

use App\Support\ProductHpp;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\QaFixtures;
use Tests\TestCase;

/**
 * Barang buang and stok opname offer the moving HPP of the ledger, which follows an HPP adjustment, and not the plain
 * average of every stock row (product_stock.avg_hpp). Run: php vendor/bin/phpunit -c phpunit.mysql.xml
 */
class CurrentHppInStockFormsTest extends TestCase
{
    use DatabaseTransactions;
    use QaFixtures;

    private int $productId;

    private int $branchId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->requireMysqlTestDatabase();

        $this->branchId = $this->makeBranch('Buang');
        $this->productId = $this->makeProduct('Melon');
        $this->purchase(10, 10000, now()->subDays(3));
        $this->purchase(20, 7001, now()->subDays(2));
        $user = $this->makeUser($this->superAdminRoleId(), ['email' => 'master@infruity.com'], [$this->branchId]);
        $this->actAsRole($user, 1);
    }

    private function purchase(float $quantity, float $price, \DateTimeInterface $at): void
    {
        $id = DB::table('wholesale')->insertGetId([
            'uuid' => (string) Str::uuid(), 'branch_id' => $this->branchId, 'order_number' => 'QA-' . Str::random(8),
            'supplier_id' => 1, 'order_date' => $at->format('Y-m-d'), 'status' => 'posting', 'created_at' => $at,
        ]);
        DB::table('wholesale_product')->insert([
            'wholesale_id' => $id, 'category_id' => 1, 'product_id' => $this->productId, 'quantity' => $quantity, 'price' => $price,
        ]);
    }

    private function wasteHpp(): float
    {
        $rows = $this->getJson(route('sortir.products', ['branch_id' => $this->branchId, 'term' => 'Melon']))->assertOk()->json();

        return (float) collect($rows)->firstWhere('id', $this->productId)['hpp'];
    }

    private function opnameHpp(): float
    {
        $rows = $this->getJson(route('ajax.stock-available', ['branch_id' => $this->branchId, 'search' => 'Melon']))->assertOk()->json();

        return (float) collect($rows)->firstWhere('id', $this->productId)['hpp'];
    }

    public function test_the_forms_offer_the_moving_hpp_in_two_decimals(): void
    {
        // (10 x 10.000 + 20 x 7.001) / 30 = 8.000,6667; the plain average is 8.500,5.
        $this->assertSame(8000.67, $this->wasteHpp());
        $this->assertSame(8000.67, $this->opnameHpp());
    }

    public function test_the_forms_follow_an_hpp_adjustment(): void
    {
        $this->postJson('/hpp-adjustment', ['items' => [['product_id' => $this->productId, 'new_hpp' => 12000]]])->assertCreated();

        $this->assertSame(12000.0, $this->wasteHpp());
        $this->assertSame(12000.0, $this->opnameHpp());
    }

    public function test_a_new_count_starts_with_the_moving_hpp(): void
    {
        $this->postJson(route('stock-opname.store'), [
            'product_id' => $this->productId, 'branch_id' => $this->branchId,
            'date' => now()->format('Y-m-d'), 'real_stock' => 28,
        ])->assertSuccessful();

        $this->assertSame(8001, (int) DB::table('stock_opname')->where('product_id', $this->productId)->value('avg_price'));
        $this->assertEqualsWithDelta(8000.6667, ProductHpp::ledger([$this->productId])[$this->productId], 0.001);
    }
}
