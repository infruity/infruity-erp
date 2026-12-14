<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\Support\QaFixtures;
use Tests\TestCase;

/**
 * The cashier sells variants, never their parent (owner, 2026-12-14): a product with variants has no price of its own.
 * Purchasing and the other users of /ajax/listProduct still list the parent.
 * Run: php vendor/bin/phpunit -c phpunit.mysql.xml --filter PosSellableProductListTest
 */
class PosSellableProductListTest extends TestCase
{
    use QaFixtures;

    private int $branch;
    private int $parent;
    private int $variant;
    private int $single;
    private string $parentName;

    protected function setUp(): void
    {
        parent::setUp();
        $this->requireMysqlTestDatabase();
        $this->rememberCommittedBaseline();
        $this->branch = $this->makeBranch('JUAL');
        $this->parent = $this->makeProduct('Induk', 17000);
        $this->variant = $this->makeProduct('Grade', 30000);
        $this->single = $this->makeProduct('Tunggal', 12000);
        DB::table('products')->where('id', $this->variant)->update(['parent_id' => $this->parent, 'is_variant' => 1]);
        DB::table('product_child')->insert(['product_id' => $this->variant, 'parent_id' => $this->parent]);
        foreach ([$this->parent => 17000, $this->variant => 30000, $this->single => 12000] as $id => $price) {
            DB::table('product_branch')->updateOrInsert(['product_id' => $id, 'branch_id' => $this->branch], ['price' => $price]);
        }
        $this->parentName = DB::table('products')->where('id', $this->parent)->value('name');
        $this->actAsRole($this->makeUser($this->superAdminRoleId(), [], [$this->branch]), 1);
    }

    protected function tearDown(): void
    {
        $this->cleanCommittedRows();
        parent::tearDown();
    }

    public function test_the_cashier_list_leaves_out_a_product_that_has_variants(): void
    {
        $ids = $this->listed(['term' => '', 'sellable' => 1]);

        $this->assertNotContains($this->parent, $ids);
        $this->assertContains($this->variant, $ids);
        $this->assertContains($this->single, $ids);
    }

    public function test_a_variant_is_found_by_the_name_of_its_parent(): void
    {
        $this->assertSame([$this->variant], $this->listed(['term' => $this->parentName, 'sellable' => 1]));
    }

    public function test_other_screens_still_list_the_parent(): void
    {
        $this->assertSame([$this->parent], $this->listed(['term' => $this->parentName]));
    }

    private function listed(array $query): array
    {
        return $this->getJson('/ajax/listProduct?' . http_build_query($query + ['branch' => $this->branch]))
            ->assertOk()->collect()->pluck('id')->map(fn ($id) => (int) $id)->all();
    }
}
