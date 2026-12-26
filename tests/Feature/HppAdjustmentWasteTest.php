<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\Support\HppAdjustmentFixtures;
use Tests\TestCase;

/** Barang buang (sortir) in the window of a Penyesuaian HPP. Run: php vendor/bin/phpunit -c phpunit.mysql.xml */
class HppAdjustmentWasteTest extends TestCase
{
    use HppAdjustmentFixtures;

    private function wasteLine(int $sortir): object
    {
        return DB::table('sortir_transaction_detail')->where('sortir_id', $sortir)->first();
    }

    private function wasteHeader(int $sortir): object
    {
        return DB::table('sortir_transaction')->where('id', $sortir)->first();
    }

    public function test_waste_in_the_window_is_priced_at_the_new_hpp(): void
    {
        $before = $this->waste('2026-10-31 23:00:00', 1);
        $paid = $this->waste('2026-11-02 09:00:00', 2, discount: 500);
        $draft = $this->waste('2026-11-03 09:00:00', 1.5, 'draft');
        $untouched = [(array) $this->wasteLine($before), (array) $this->wasteHeader($before)];
        $stamps = [$this->wasteLine($paid)->updated_at, $this->wasteHeader($paid)->updated_at];
        $this->at('2026-11-08 12:00:00');

        $this->submit(12000)->assertCreated();

        $this->assertEquals(12000, $this->wasteLine($paid)->price);
        $this->assertEquals(23500, $this->wasteLine($paid)->subtotal);
        $this->assertEquals(23500, $this->wasteHeader($paid)->total);
        $this->assertEquals(12000, $this->wasteLine($draft)->price);
        $this->assertEquals(18000, $this->wasteLine($draft)->subtotal);
        $this->assertEquals(18000, $this->wasteHeader($draft)->total);
        $this->assertEquals($untouched, [(array) $this->wasteLine($before), (array) $this->wasteHeader($before)]);
        $this->assertSame($stamps, [$this->wasteLine($paid)->updated_at, $this->wasteHeader($paid)->updated_at], 'the 30 minute edit window stays');
        // Only the finished document counts: 2 x (12.000 - 10.000).
        $this->assertDatabaseHas('hpp_adjustments', ['waste_difference' => 4000, 'sales_difference' => 0]);
        $this->assertDatabaseHas('hpp_adjustment_restatements', ['table_name' => 'sortir_transaction_detail',
            'row_id' => $this->wasteLine($paid)->id, 'old_hpp' => 10000, 'new_hpp' => 12000, 'old_subtotal_hpp' => 19500, 'new_subtotal_hpp' => 23500]);
        $this->assertDatabaseHas('hpp_adjustment_restatements', ['table_name' => 'sortir_transaction',
            'row_id' => $paid, 'old_subtotal_hpp' => 19500, 'new_subtotal_hpp' => 23500]);

        $gross = DB::table('sortir_transaction_detail')->where('sortir_id', $paid)->sum(DB::raw('subtotal + discount'));
        $booked = DB::table('product_hpp')->where('product_id', $this->productId)->where('trx_type', 'barang_buang')
            ->where('created_at', '>=', '2026-11-01')->sum('nilai_keluar');
        $this->assertEquals((float) $booked, (float) $gross);

        $row = $this->get('/hpp-adjustment')->assertOk()->viewData('adjustments')[0];
        $this->assertEquals(4000, $row['waste_difference']);
        $this->get('/hpp-adjustment/create')->assertSee('barang buang');
    }

    public function test_a_variant_wasted_and_a_discount_above_the_new_value(): void
    {
        $variant = $this->makeProduct('Apel Grade A', 45000);
        DB::table('product_child')->insert(['parent_id' => $this->productId, 'product_id' => $variant]);
        $this->at('2026-10-21 08:00:00');
        $this->giveStock($variant, $this->branch, 5, 10000);
        $sortir = $this->waste('2026-11-02 09:00:00', 1, discount: 9000, productId: $variant);
        $this->at('2026-11-08 12:00:00');

        $this->submit(8000)->assertCreated();

        $this->assertEquals(8000, $this->wasteLine($sortir)->price);
        $this->assertEquals(0, $this->wasteLine($sortir)->subtotal);
        $this->assertEquals(0, $this->wasteHeader($sortir)->total);
    }

    public function test_a_product_with_only_waste_in_the_window_can_be_adjusted(): void
    {
        $sortir = $this->waste('2026-11-02 09:00:00', 10);

        $this->getJson("/hpp-adjustment/product/{$this->productId}")->assertOk()->assertJson(['qty' => 0, 'used' => true]);
        $this->submit(12000)->assertCreated();

        $this->assertEquals(120000, $this->wasteHeader($sortir)->total);
    }

    public function test_a_sold_out_ingredient_of_juice_sold_in_the_window_can_be_adjusted(): void
    {
        $juice = $this->makeProduct('Jus', 30000);
        $note = $this->juiceSale('2026-11-02 09:00:00', $juice, 10); // uses all 10 apples
        $this->at('2026-11-08 12:00:00');

        $this->submit(12000)->assertCreated();

        $this->assertEquals(120000, $this->line($note)->subtotal_hpp);
    }

    public function test_switching_the_feature_off_hides_the_pages_and_changes_no_figure(): void
    {
        $note = $this->sale('2026-11-02 09:00:00');
        $id = $this->submit(12000)->assertCreated()->json('data.id');
        $this->get('/stock-opname')->assertSee('href="' . route('hpp-adjustment.index') . '"', false);
        $this->get('/user')->assertOk()->assertSee('Penyesuaian HPP');

        config(['features.hpp_adjustment' => false]);

        $this->get('/hpp-adjustment')->assertNotFound();
        $this->get('/hpp-adjustment/create')->assertNotFound();
        $this->get("/hpp-adjustment/{$id}/edit")->assertNotFound();
        $this->getJson("/hpp-adjustment/product/{$this->productId}")->assertNotFound();
        $this->submit(9000)->assertNotFound();
        $this->putJson("/hpp-adjustment/{$id}", $this->items(9000))->assertNotFound();
        $this->deleteJson("/hpp-adjustment/{$id}")->assertNotFound();
        $this->get('/stock-opname')->assertDontSee('href="' . route('hpp-adjustment.index') . '"', false);
        $this->get('/user')->assertOk()->assertDontSee('Penyesuaian HPP');
        $this->assertNull($this->mobileCreateUrl());
        $this->assertEquals(12000, $this->latest()->hpp_berjalan);
        $this->assertEquals(12000, $this->line($note)->hpp);
    }
}
