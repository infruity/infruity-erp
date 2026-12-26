<?php

namespace Tests\Feature;

use App\Support\ErpMobileAction;
use App\Support\InventorySnapshot;
use App\Support\LedgerSql;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Support\HppAdjustmentFixtures;
use Tests\TestCase;

/**
 * Penyesuaian HPP: posted on the 8th it applies from 00:00 on the 1st, and the notes sold since then get the new cost.
 * Sales are made through the real POS endpoints. Run: php vendor/bin/phpunit -c phpunit.mysql.xml
 */
class HppAdjustmentTest extends TestCase
{
    use HppAdjustmentFixtures;

    // ---------------------------------------------------------------- the window

    public function test_posted_on_the_8th_it_applies_from_00_00_on_the_1st_and_the_notes_follow(): void
    {
        $before = $this->sale('2026-10-31 23:59:59');
        $first = $this->sale('2026-11-01 00:00:00');
        $last = $this->sale('2026-11-07 15:00:00', 3);
        $stamps = $this->noteStamps($last);

        $this->submit(12000)->assertCreated();

        $this->assertDatabaseHas('hpp_adjustments', ['effective_from' => '2026-11-01 00:00:00', 'status' => 'posted', 'created_at' => self::POSTED]);
        $this->assertEquals(10000, $this->line($before)->hpp);
        $this->assertEquals(20000, $this->ledgerCogs($this->productId, $before));
        $this->assertEquals(12000, $this->line($first)->hpp);
        $this->assertEquals(24000, $this->line($first)->subtotal_hpp);
        $this->assertEquals(36000, $this->line($last)->subtotal_hpp);
        $this->assertNotesEqualLedger([$first, $last], [$this->productId]);
        $this->assertEquals(12000, $this->latest()->hpp_berjalan);
        $this->assertEquals(12000, DB::table('products')->where('id', $this->productId)->value('hpp'));
        // 3 left in stock x 2.000, and 5 sold in the window x 2.000.
        $this->assertDatabaseHas('hpp_adjustments', ['total_difference' => 6000, 'sales_difference' => 10000]);
        $this->assertSame($stamps, $this->noteStamps($last), 'points, price, quantity and updated_at stay');
    }

    public function test_a_purchase_inside_the_window_does_not_move_the_hpp_and_one_afterwards_averages(): void
    {
        $this->buy('2026-11-03 09:00:00', 10, 20000);
        $note = $this->sale('2026-11-04 09:00:00');

        $this->submit(12000)->assertCreated();

        $this->assertEquals(12000, $this->line($note)->hpp);
        $this->assertEquals(12000, $this->latest()->hpp_berjalan);
        $this->assertNotesEqualLedger([$note], [$this->productId]);

        $this->buy('2026-11-09 09:00:00', 18, 24000); // 18 left at 12.000 + 18 at 24.000
        $this->assertEquals(18000, $this->latest()->hpp_berjalan);
    }

    public function test_the_newest_adjustment_wins_from_its_own_window_and_the_older_part_stays(): void
    {
        $early = $this->sale('2026-11-02 09:00:00');
        $middle = $this->sale('2026-11-06 09:00:00');
        $this->submit(12000)->assertCreated();

        $this->buy('2026-11-10 09:00:00', 5, 30000);
        $late = $this->sale('2026-11-11 09:00:00');
        $this->at('2026-11-12 12:00:00'); // applies from 2026-11-05
        $this->submit(9000)->assertCreated();

        $this->assertEquals(12000, $this->line($early)->hpp);
        $this->assertEquals(9000, $this->line($middle)->hpp);
        $this->assertEquals(9000, $this->line($late)->hpp);
        $this->assertEquals(9000, $this->latest()->hpp_berjalan);
        $this->assertNotesEqualLedger([$early, $middle, $late], [$this->productId]);
    }

    public function test_a_sale_in_the_same_second_as_a_purchase_takes_the_new_hpp(): void
    {
        $this->buy('2026-11-03 09:00:00', 10, 20000);
        $note = $this->sale('2026-11-03 09:00:00');

        $this->submit(12000)->assertCreated();

        $this->assertEquals(12000, $this->line($note)->hpp);
        $this->assertNotesEqualLedger([$note], [$this->productId]);
    }

    // ---------------------------------------------------------------- what is sold

    public function test_a_variant_sale_is_restated_with_the_parent_hpp(): void
    {
        $variant = $this->makeProduct('Apel Grade A', 45000);
        DB::table('product_child')->insert(['parent_id' => $this->productId, 'product_id' => $variant]);
        $this->at('2026-10-21 08:00:00');
        $this->giveStock($variant, $this->branch, 5, 10000);
        $note = $this->sale('2026-11-02 09:00:00', 2, $variant);
        $this->at(self::POSTED);

        $this->submit(12000)->assertCreated();

        $this->assertEquals(12000, $this->line($note)->hpp);
        $this->assertNotesEqualLedger([$note], [$this->productId]);
    }

    public function test_only_the_adjusted_part_of_a_parcel_changes_for_ingredient_and_packaging(): void
    {
        $orange = $this->makeProduct('Jeruk', 20000);
        $basket = $this->makeProduct('Keranjang', 5000);
        DB::table('products')->where('id', $basket)->update(['tipe' => 'kemasan']);
        $this->at('2026-10-21 08:00:00');
        $this->giveStock($orange, $this->branch, 20, 4000);
        $this->giveStock($basket, $this->branch, 20, 3000);

        $this->at('2026-11-02 09:00:00');
        $name = DB::table('products')->where('id', $basket)->value('name');
        $note = $this->saveDraft([
            'items' => [['id' => 'parcel1', 'price' => 100000, 'qty' => 2, 'discount' => 0, 'total_input' => 200000]],
            'parcel' => [[
                'id' => 'parcel1', 'qty' => 2, 'budget' => '100000', 'fee' => '0', 'kemasan' => $name, 'kemasanId' => $basket,
                'data' => [['product' => $this->productId, 'qty' => 3, 'price' => 40000], ['product' => $orange, 'qty' => 2, 'price' => 20000]],
            ]],
            'subtotal' => 200000, 'total' => 200000,
        ]);
        $this->pay($note, 200000);
        $this->assertEquals(41000, $this->line($note)->hpp); // 3 x 10.000 + 2 x 4.000 + 3.000
        $this->at(self::POSTED);

        $this->submit(12000)->assertCreated();
        $this->assertEquals(47000, $this->line($note)->hpp);
        $this->assertEquals(94000, $this->line($note)->subtotal_hpp);

        $this->submit(5000, $basket)->assertCreated();
        $this->assertEquals(49000, $this->line($note)->hpp);
        $this->assertEquals(98000, $this->line($note)->subtotal_hpp);
        $this->assertNotesEqualLedger([$note], [$this->productId, $orange, $basket]);
    }

    public function test_made_to_order_juice_gets_the_new_ingredient_cost(): void
    {
        $juice = $this->makeProduct('Jus', 30000);
        DB::table('products')->where('id', $juice)->update(['fee' => 1000]);
        $note = $this->juiceSale('2026-11-02 09:00:00', $juice, 2);
        $this->assertEquals(11000, $this->line($note)->hpp);
        $this->at(self::POSTED);

        $this->submit(12000)->assertCreated();

        $production = DB::table('production')->where('pos_id', $note)->first();
        $this->assertEquals(13000, $production->hpp_per_unit);
        $this->assertEquals(13000, $this->line($note)->hpp);
        $this->assertEquals(26000, $this->line($note)->subtotal_hpp);
        $this->assertNotesEqualLedger([$note], [$juice]);
        $this->assertEquals(13000, DB::table('products')->where('id', $juice)->value('hpp'));
        $this->assertDatabaseHas('hpp_adjustment_restatements', ['table_name' => 'production', 'row_id' => $production->id, 'old_hpp' => 11000, 'new_hpp' => 13000]);
    }

    public function test_juice_partly_from_stock_equals_what_the_ledger_books_also_for_later_sales(): void
    {
        $juice = $this->makeProduct('Jus', 30000);
        DB::table('products')->where('id', $juice)->update(['fee' => 1000]);
        $other = $this->makeBranch('LAIN');
        $this->at('2026-10-21 08:00:00');
        $this->giveStock($juice, $this->branch, 1, 8000);
        $this->giveStock($juice, $other, 3, 8000); // the ledger holds more juice than the selling branch

        $mixed = $this->juiceSale('2026-11-02 09:00:00', $juice, 3); // 1 from stock, 2 made
        $this->at('2026-11-03 09:00:00');
        $later = $this->sale('2026-11-03 09:00:00', 2, $juice, $other);
        $this->at(self::POSTED);

        $this->submit(16000)->assertCreated();

        $this->assertNotesEqualLedger([$mixed, $later], [$juice]);
        $this->assertGreaterThan(0, (float) DB::table('hpp_adjustments')->value('sales_difference'));
    }

    // ---------------------------------------------------------------- what stays

    public function test_a_submitted_opname_keeps_its_values(): void
    {
        $this->at('2026-11-02 09:00:00');
        $this->giveStock($this->productId, $this->branch, 1, 7777);
        $row = (array) DB::table('stock_opname')->orderByDesc('id')->first();
        $this->at(self::POSTED);

        $this->submit(12000)->assertCreated();

        $this->assertEquals($row, (array) DB::table('stock_opname')->where('id', $row['id'])->first());
    }

    public function test_a_draft_changes_nothing(): void
    {
        $note = $this->sale('2026-11-02 09:00:00');
        $line = (array) $this->line($note);

        $this->postJson('/hpp-adjustment', ['draft' => true] + $this->items(12000))->assertCreated();

        $this->assertDatabaseHas('hpp_adjustments', ['status' => 'draft', 'total_difference' => 16000, 'effective_from' => null, 'sales_difference' => 0]);
        $this->assertEquals($line, (array) $this->line($note));
        $this->assertEquals(10000, $this->latest()->hpp_berjalan);
        $this->assertDatabaseCount('hpp_adjustment_restatements', 0);
    }

    public function test_every_rewritten_value_is_kept_for_the_audit(): void
    {
        $note = $this->sale('2026-11-02 09:00:00');

        $id = $this->submit(12000)->assertCreated()->json('data.id');

        $this->assertDatabaseHas('hpp_adjustment_restatements', [
            'hpp_adjustment_id' => $id, 'table_name' => 'pos_transaction_detail', 'row_id' => $this->line($note)->id,
            'old_hpp' => 10000, 'new_hpp' => 12000, 'old_subtotal_hpp' => 20000, 'new_subtotal_hpp' => 24000,
        ]);
    }

    public function test_the_filtered_ledger_equals_the_view_and_the_history_lists_every_row(): void
    {
        $this->buy('2026-11-03 09:00:00', 10, 20000);
        $this->sale('2026-11-04 09:00:00');
        $this->submit(12000)->assertCreated();

        $view = DB::table('product_hpp')->where('product_id', $this->productId)->orderBy('seq')->get()->all();
        $filtered = LedgerSql::hpp([$this->productId])->toBase()->orderBy('seq')->get()->all();
        $this->assertEquals($view, $filtered);
        $this->assertSame(2, count(array_filter($view, fn ($row) => $row->trx_type === 'penyesuaian_hpp')));

        $data = $this->getJson('/product-transaction-data?draw=1&length=100&product_id=' . $this->productId . '&branch=' . $this->branch)
            ->assertOk()->json('data');
        $adjusted = array_values(array_filter($data, fn ($row) => $row['remarks'] === 'PENYESUAIAN HPP'));
        $this->assertCount(2, $adjusted);
        $creator = DB::table('users')->where('id_user', auth()->id())->value('nm_user');
        $this->assertSame([$creator, $creator], array_column($adjusted, 'created_by'));
    }

    // ---------------------------------------------------------------- what is refused

    public function test_a_sold_out_product_with_sales_in_the_window_is_accepted(): void
    {
        $note = $this->sale('2026-11-02 09:00:00', 10);

        $this->getJson("/hpp-adjustment/product/{$this->productId}")->assertOk()->assertJson(['qty' => 0, 'used' => true]);
        $this->submit(12000)->assertCreated();

        $this->assertEquals(120000, $this->line($note)->subtotal_hpp);
        $this->assertDatabaseHas('hpp_adjustments', ['total_difference' => 0, 'sales_difference' => 20000]);
    }

    public function test_a_product_without_stock_and_sales_is_refused(): void
    {
        $this->submit(1000, $this->makeProduct('Kosong', 5000))->assertStatus(422);
        $this->sale('2026-10-25 09:00:00', 10); // sold out before the window
        $this->submit(12000)->assertStatus(422);
    }

    public function test_the_current_hpp_is_accepted_only_when_the_window_holds_something_else(): void
    {
        $this->submit(10000)->assertStatus(422);

        $note = $this->sale('2026-11-02 09:00:00', 2); // sold at 10.000 ...
        $this->buy('2026-11-03 09:00:00', 8, 20000);   // ... and the HPP is 15.000 since
        $this->assertEquals(15000, $this->latest()->hpp_berjalan);

        $this->submit(15000)->assertCreated();
        $this->assertEquals(15000, $this->line($note)->hpp);
        $this->submit(15000)->assertStatus(422);
    }

    public function test_the_new_hpp_must_be_above_zero(): void
    {
        $this->submit(0)->assertStatus(422);
    }

    public function test_an_adjustment_changes_the_hpp_but_not_the_stock(): void
    {
        $this->submit(10500)->assertCreated();

        $this->assertDatabaseHas('hpp_adjustments', ['total_difference' => 5000, 'status' => 'posted', 'reason' => '']);
        $after = $this->latest();
        $this->assertSame('penyesuaian_hpp', $after->trx_type);
        $this->assertEquals(10500, $after->hpp_berjalan);
        $this->assertEquals(10, $after->qty_berjalan);
        $this->assertEquals(105000, $after->total_aset_berjalan);
        $this->assertEquals(5000, $after->nilai_masuk);
    }

    public function test_lowering_the_hpp_books_the_difference_as_value_out_and_can_be_repeated(): void
    {
        $this->submit(9000)->assertCreated();
        $this->assertEquals(10000, $this->latest()->nilai_keluar);

        $this->submit(9000)->assertStatus(422);
        $this->submit(10000)->assertCreated();
        $this->assertEquals(10000, $this->latest()->hpp_berjalan);
    }

    public function test_a_draft_can_be_reopened_and_its_window_starts_from_the_posting(): void
    {
        $this->at('2026-10-08 12:00:00');
        $this->at(self::POSTED);
        $id = $this->postJson('/hpp-adjustment', ['draft' => true] + $this->items(10500))->assertCreated()->json('data.id');
        DB::table('hpp_adjustments')->where('id', $id)->update(['created_at' => '2026-10-08 12:00:00']);

        $form = $this->get("/hpp-adjustment/{$id}/edit")->assertOk();
        $this->assertSame($this->productId, $form->viewData('items')[0]['product_id']);

        $this->putJson("/hpp-adjustment/{$id}", $this->items(10500))->assertOk();

        $this->assertDatabaseHas('hpp_adjustments', ['id' => $id, 'created_at' => self::POSTED, 'effective_from' => '2026-11-01 00:00:00']);
        $this->assertEquals(10500, $this->latest()->hpp_berjalan);
        $this->assertSame(1, DB::table('hpp_adjustment_items')->where('hpp_adjustment_id', $id)->count());
        // Once applied it is closed.
        $this->get("/hpp-adjustment/{$id}/edit")->assertNotFound();
        $this->putJson("/hpp-adjustment/{$id}", $this->items(10500))->assertStatus(422);
    }

    public function test_only_a_draft_can_be_deleted(): void
    {
        $draft = $this->postJson('/hpp-adjustment', ['draft' => true] + $this->items(10500))->json('data.id');

        $this->deleteJson("/hpp-adjustment/{$draft}")->assertOk();
        $this->assertDatabaseMissing('hpp_adjustments', ['id' => $draft]);
        $this->assertDatabaseMissing('hpp_adjustment_items', ['hpp_adjustment_id' => $draft]);

        $posted = $this->submit(10500)->json('data.id');
        $this->deleteJson("/hpp-adjustment/{$posted}")->assertStatus(422);
        $this->assertDatabaseHas('hpp_adjustments', ['id' => $posted]);
    }

    // ---------------------------------------------------------------- who

    public function test_an_administrator_who_is_not_master_cannot_adjust_and_sees_no_buttons(): void
    {
        $draft = $this->postJson('/hpp-adjustment', ['draft' => true] + $this->items(10500))->json('data.id');
        $this->actAsRole($this->makeUser($this->superAdminRoleId()), 1);

        $this->get('/hpp-adjustment/create')->assertForbidden();
        $this->get("/hpp-adjustment/{$draft}/edit")->assertForbidden();
        $this->getJson("/hpp-adjustment/product/{$this->productId}")->assertForbidden();
        $this->submit(10500)->assertForbidden();
        $this->putJson("/hpp-adjustment/{$draft}", $this->items(10500))->assertForbidden();
        $this->deleteJson("/hpp-adjustment/{$draft}")->assertForbidden();

        $page = $this->get('/hpp-adjustment')->assertOk();
        $page->assertDontSee('href="' . route('hpp-adjustment.create') . '"', false);
        $this->assertNull($page->viewData('adjustments')[0]['url']);
        $this->assertNull($this->mobileCreateUrl());

        $this->actAsMasterAccount();
        $this->assertSame(route('hpp-adjustment.create'), $this->mobileCreateUrl());
        $this->get('/hpp-adjustment')->assertSee('href="' . route('hpp-adjustment.create') . '"', false);
    }

    // ---------------------------------------------------------------- pages

    public function test_the_pages_show_the_window_and_both_differences(): void
    {
        $this->sale('2026-11-02 09:00:00');
        $this->submit(12000)->assertCreated();

        $row = $this->get('/hpp-adjustment')->assertOk()->assertSee('Penyesuaian HPP')->viewData('adjustments')[0];
        $this->assertSame('01 Nov 2026, 00:00', $row['effective_from']);
        $this->assertEquals(16000, $row['difference']);
        $this->assertEquals(4000, $row['sales_difference']);
        $this->get('/hpp-adjustment/create')->assertOk()->assertSee('Daftar Produk')->assertSee('01 Nov 2026')
            ->assertSee('tidak bisa dibatalkan')->assertDontSee('hpp-reason');
    }

    public function test_the_form_lists_products_with_their_saldo_and_hpp(): void
    {
        $products = collect($this->get('/hpp-adjustment/create')->assertOk()->viewData('products'))->keyBy('id');

        $this->assertSame(10.0, $products[$this->productId]['qty']);
        $this->assertSame(10000.0, $products[$this->productId]['hpp']);
        $this->assertFalse($products[$this->productId]['used']);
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
