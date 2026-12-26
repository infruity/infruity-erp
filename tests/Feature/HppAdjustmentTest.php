<?php

namespace Tests\Feature;

use App\Support\InventorySnapshot;
use Illuminate\Support\Facades\DB;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Support\QaFixtures;
use Tests\TestCase;

/** Penyesuaian HPP. Run: php vendor/bin/phpunit -c phpunit.mysql.xml */
class HppAdjustmentTest extends TestCase
{
    use DatabaseTransactions;
    use QaFixtures;

    private int $productId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->requireMysqlTestDatabase();

        $this->productId = $this->makeProduct('Apel', 15000);
        $this->giveStock($this->productId, $this->makeBranch('HPP'), 10);
        $this->actAsRole($this->makeUser($this->superAdminRoleId()), 1);
    }

    private function submit(float $newHpp, ?int $productId = null)
    {
        return $this->postJson('/hpp-adjustment', [
            'items' => [['product_id' => $productId ?? $this->productId, 'new_hpp' => $newHpp]],
        ]);
    }

    private function latest(): object
    {
        return InventorySnapshot::latestHpp([$this->productId])[$this->productId];
    }

    public function test_an_adjustment_changes_the_hpp_but_not_the_stock(): void
    {
        $before = $this->latest();
        $newHpp = (float) $before->hpp_berjalan + 500;

        $this->submit($newHpp)->assertCreated();

        $this->assertDatabaseHas('hpp_adjustments', ['total_difference' => 5000, 'status' => 'posted', 'reason' => '']);
        $after = $this->latest();
        $this->assertSame('penyesuaian_hpp', $after->trx_type);
        $this->assertEqualsWithDelta($newHpp, (float) $after->hpp_berjalan, 0.001);
        $this->assertEqualsWithDelta(10, (float) $after->qty_berjalan, 0.001);
        $this->assertEqualsWithDelta(10 * $newHpp, (float) $after->total_aset_berjalan, 0.001);
        $this->assertEqualsWithDelta(5000, (float) $after->nilai_masuk, 0.001);
        // The whole-view read used by the reports agrees with the filtered one.
        $view = DB::table('product_hpp')->where('product_id', $this->productId)->orderByDesc('seq')->first();
        $this->assertEqualsWithDelta($newHpp, (float) $view->hpp_berjalan, 0.001);
    }

    public function test_lowering_the_hpp_books_the_difference_as_value_out_and_can_be_repeated(): void
    {
        $before = (float) $this->latest()->hpp_berjalan;

        $this->submit($before - 1000)->assertCreated();
        $this->assertEqualsWithDelta(10000, (float) $this->latest()->nilai_keluar, 0.001);

        $this->submit($before - 1000)->assertStatus(422);
        $this->submit($before)->assertCreated();
        $this->assertEqualsWithDelta($before, (float) $this->latest()->hpp_berjalan, 0.001);
    }

    public function test_a_draft_does_not_change_the_hpp(): void
    {
        $before = (float) $this->latest()->hpp_berjalan;

        $this->postJson('/hpp-adjustment', ['draft' => true, 'items' => [['product_id' => $this->productId, 'new_hpp' => $before + 500]]])
            ->assertCreated();

        $this->assertDatabaseHas('hpp_adjustments', ['status' => 'draft', 'total_difference' => 5000]);
        $this->assertEqualsWithDelta($before, (float) $this->latest()->hpp_berjalan, 0.001);
    }

    public function test_a_draft_can_be_reopened_and_applied_from_now(): void
    {
        $before = (float) $this->latest()->hpp_berjalan;
        $items = [['product_id' => $this->productId, 'new_hpp' => $before + 500]];
        $id = $this->postJson('/hpp-adjustment', ['draft' => true, 'items' => $items])->assertCreated()->json('data.id');
        DB::table('hpp_adjustments')->where('id', $id)->update(['created_at' => now()->subMonth()]);

        $form = $this->get("/hpp-adjustment/{$id}/edit")->assertOk();
        $this->assertSame($this->productId, $form->viewData('items')[0]['product_id']);

        $this->putJson("/hpp-adjustment/{$id}", ['items' => $items])->assertOk();

        $this->assertEqualsWithDelta($before + 500, (float) $this->latest()->hpp_berjalan, 0.001);
        $this->assertTrue(now()->subMinute()->lt($this->latest()->created_at));
        $this->assertSame(1, DB::table('hpp_adjustment_items')->where('hpp_adjustment_id', $id)->count());
        // Once applied it is closed.
        $this->get("/hpp-adjustment/{$id}/edit")->assertNotFound();
        $this->putJson("/hpp-adjustment/{$id}", ['items' => $items])->assertStatus(422);
    }

    public function test_only_a_draft_can_be_deleted(): void
    {
        $items = [['product_id' => $this->productId, 'new_hpp' => (float) $this->latest()->hpp_berjalan + 500]];
        $draft = $this->postJson('/hpp-adjustment', ['draft' => true, 'items' => $items])->json('data.id');

        $this->deleteJson("/hpp-adjustment/{$draft}")->assertOk();
        $this->assertDatabaseMissing('hpp_adjustments', ['id' => $draft]);
        $this->assertDatabaseMissing('hpp_adjustment_items', ['hpp_adjustment_id' => $draft]);

        $posted = $this->postJson('/hpp-adjustment', ['items' => $items])->json('data.id');
        $this->deleteJson("/hpp-adjustment/{$posted}")->assertStatus(422);
        $this->assertDatabaseHas('hpp_adjustments', ['id' => $posted]);
    }

    public function test_a_product_without_stock_is_refused(): void
    {
        $this->submit(1000, $this->makeProduct('Kosong', 5000))->assertStatus(422);
    }

    public function test_the_page_opens(): void
    {
        $this->submit(1)->assertCreated();
        $this->get('/hpp-adjustment')->assertOk()->assertSee('Penyesuaian HPP');
        $this->get('/hpp-adjustment/create')->assertOk()->assertSee('Daftar Produk')->assertDontSee('hpp-reason');
    }

    public function test_the_form_lists_products_with_their_saldo_and_hpp(): void
    {
        $products = collect($this->get('/hpp-adjustment/create')->assertOk()->viewData('products'))->keyBy('id');
        $ledger = InventorySnapshot::latestHpp([$this->productId])[$this->productId];

        $this->assertSame(10.0, $products[$this->productId]['qty']);
        $this->assertSame((float) $ledger->hpp_berjalan, $products[$this->productId]['hpp']);
        $this->assertNotSame('', $products[$this->productId]['unit']);
    }

    public function test_the_menu_sits_in_the_inventaris_group_after_stok_opname(): void
    {
        $html = $this->get('/hpp-adjustment')->assertOk()->getContent();

        $group = strpos($html, '>Inventaris<');
        $opname = strpos($html, route('stock-opname.index'), (int) $group);
        $hpp = strpos($html, 'href="'.route('hpp-adjustment.index').'"', (int) $group);
        $next = strpos($html, '>Penjualan<', (int) $group) ?: strpos($html, '>Pesanan<', (int) $group) ?: PHP_INT_MAX;

        $this->assertNotFalse($group);
        $this->assertNotFalse($hpp);
        $this->assertGreaterThan($opname, $hpp);
        $this->assertLessThan($next, $hpp);
    }
}
