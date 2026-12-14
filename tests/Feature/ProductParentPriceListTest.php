<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\Support\QaFixtures;
use Tests\TestCase;

/**
 * The Produk list shows what the Kasir charges for the parent of a variant product. It used to show only the variants'
 * price range, so a parent price (Naga Merah Rp17.000, 2026-12-14) was sold but could not be found in the list.
 * Run: php vendor/bin/phpunit -c phpunit.mysql.xml --filter ProductParentPriceListTest
 */
class ProductParentPriceListTest extends TestCase
{
    use QaFixtures;

    private int $branch;
    private int $parent;

    protected function setUp(): void
    {
        parent::setUp();
        $this->requireMysqlTestDatabase();
        $this->rememberCommittedBaseline();
        $this->branch = $this->makeBranch('INDUK');
        $this->parent = $this->makeProduct('Naga', 17000);
        $child = $this->makeProduct('Frozen', 30000);
        DB::table('products')->where('id', $child)->update(['parent_id' => $this->parent, 'is_variant' => 1]);
        DB::table('product_child')->insert(['product_id' => $child, 'parent_id' => $this->parent]);
        foreach ([$this->parent => 17000, $child => 30000] as $id => $price) {
            DB::table('product_branch')->updateOrInsert(['product_id' => $id, 'branch_id' => $this->branch], ['price' => $price]);
        }
        $this->actAsRole($this->makeUser($this->superAdminRoleId(), [], [$this->branch]), 1);
    }

    protected function tearDown(): void
    {
        $this->cleanCommittedRows();
        parent::tearDown();
    }

    public function test_the_parent_row_shows_its_own_branch_price_and_can_be_edited(): void
    {
        $row = $this->row();

        foreach (['name', 'price'] as $column) {
            $this->assertStringContainsString('data-id="' . $this->parent . '" data-value="17000"', $row[$column], $column);
            $this->assertStringContainsString('Rp 17.000', $row[$column], $column);
            $this->assertStringNotContainsString('Rp 17.000 – 30.000', $row[$column], $column);
            $this->assertStringContainsString('Rp 30.000', $row[$column], "{$column}: the variant keeps its own price");
        }
        $this->assertStringContainsString('&quot;price&quot;:&quot;Rp 17.000 \/ ', $row['name'], 'the detail dialog');
    }

    private function row(): array
    {
        $name = DB::table('products')->where('id', $this->parent)->value('name');
        $rows = $this->getJson('/products/data?' . http_build_query([
            'draw' => 1, 'start' => 0, 'length' => 10, 'branch_filter' => $this->branch,
            'search' => ['value' => $name],
        ]))->assertOk()->json('data');
        $this->assertCount(1, $rows);

        return $rows[0];
    }
}
