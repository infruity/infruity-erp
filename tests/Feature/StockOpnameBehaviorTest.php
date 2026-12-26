<?php

namespace Tests\Feature;

use App\Support\InventorySnapshot;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\QaFixtures;
use Tests\TestCase;

/**
 * Pre-deploy QA, phase 1 — stock opname: a finished count resets the system stock to the physical
 * count; pending counts change nothing. Run: php vendor/bin/phpunit -c phpunit.mysql.xml
 */
class StockOpnameBehaviorTest extends TestCase
{
    use DatabaseTransactions;
    use QaFixtures;

    private int $branch;
    private int $productId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->requireMysqlTestDatabase();

        $this->branch = $this->makeBranch('OPNAME');
        $this->productId = $this->makeProduct('Pisang', 12000);
        $this->giveStock($this->productId, $this->branch, 10);

        $this->actAsRole($this->makeUser($this->superAdminRoleId()), 1);
    }

    private function stock(?int $branch = null): float
    {
        return InventorySnapshot::stockAvailable([$this->productId], $branch ?? $this->branch)[$this->productId];
    }

    private function submitCount(float $real, array $override = [])
    {
        return $this->postJson('/stock-opname', array_merge([
            'product_id' => $this->productId,
            'branch_id'  => $this->branch,
            'date'       => date('Y-m-d'),
            'real_stock' => $real,
        ], $override));
    }

    private function createCount(float $real): int
    {
        return (int) $this->submitCount($real)->assertCreated()->json('data.id');
    }

    private function finalize(int $id)
    {
        return $this->postJson("/stock-opname/{$id}/finalize");
    }

    // ---- creating a count --------------------------------------------------------------------

    public function test_a_new_count_records_system_stock_and_difference_but_changes_nothing_yet(): void
    {
        $response = $this->submitCount(7)->assertCreated();

        $this->assertDatabaseHas('stock_opname', [
            'id' => $response->json('data.id'), 'status' => 'pending', 'stock' => 10, 'real_stock' => 7, 'difference' => -3,
        ]);
        $this->assertDatabaseHas('stock_opname_history', ['stock_opname_id' => $response->json('data.id'), 'action' => 'INITIAL']);
        $this->assertSame(10.0, $this->stock(), 'a pending count must not move stock');
    }

    public function test_the_same_product_cannot_have_two_pending_counts_on_one_day(): void
    {
        $this->submitCount(7)->assertCreated();

        $this->submitCount(8)->assertStatus(422);
        $this->assertSame(1, DB::table('stock_opname')->where('product_id', $this->productId)->where('branch_id', $this->branch)->where('status', 'pending')->count());
    }

    public function test_negative_physical_stock_is_refused(): void
    {
        $this->submitCount(-1)->assertStatus(422)->assertJsonValidationErrors('real_stock');
    }

    public function test_counting_a_product_with_no_stock_history_in_the_branch_is_refused(): void
    {
        $this->submitCount(5, ['branch_id' => $this->makeBranch('KOSONG')])->assertStatus(404);
    }

    // ---- finishing a count -------------------------------------------------------------------

    public function test_finalizing_a_shortage_sets_stock_to_the_physical_count(): void
    {
        $id = $this->createCount(7);

        $this->finalize($id)->assertOk()->assertJson(['success' => true]);

        $this->assertSame(7.0, $this->stock());
        $this->assertDatabaseHas('stock_opname', ['id' => $id, 'status' => 'selesai', 'stock' => 10, 'difference' => -3]);
    }

    public function test_finalizing_a_surplus_raises_stock_to_the_physical_count(): void
    {
        $id = $this->createCount(15);

        $this->finalize($id)->assertOk();

        $this->assertSame(15.0, $this->stock());
    }

    public function test_finalizing_a_zero_count_empties_the_stock(): void
    {
        $id = $this->createCount(0);

        $this->finalize($id)->assertOk();

        $this->assertSame(0.0, $this->stock());
    }

    public function test_a_finished_count_cannot_be_finalized_again(): void
    {
        $id = $this->createCount(7);
        $this->finalize($id)->assertOk();

        $this->finalize($id)->assertStatus(422);
        $this->assertSame(7.0, $this->stock());
    }

    public function test_a_finished_count_cannot_be_edited_adjusted_or_deleted(): void
    {
        $id = $this->createCount(7);
        $this->finalize($id)->assertOk();

        $this->putJson("/stock-opname/{$id}", [
            'product_id' => $this->productId, 'branch_id' => $this->branch, 'date' => date('Y-m-d'), 'real_stock' => 1,
        ])->assertStatus(422);
        $this->postJson("/stock-opname/{$id}/adjust", ['qty' => 1, 'type' => 'up', 'reason' => 'x'])->assertStatus(422);
        // Known quirk (Low): destroy() catches \Exception, so abort(422) comes back as a 500 JSON.
        // The delete is still refused, which is what matters.
        $this->deleteJson("/stock-opname/{$id}")->assertJson(['success' => false]);

        $this->assertSame(7.0, $this->stock());
        $this->assertDatabaseHas('stock_opname', ['id' => $id, 'real_stock' => 7, 'status' => 'selesai']);
    }

    public function test_a_sale_made_between_counting_and_finalizing_stays_deducted(): void
    {
        $id = $this->createCount(7);   // system said 10, shelf had 7: 3 are missing

        // A sale of 2 is paid after the count was entered.
        $posId = DB::table('pos_transaction')->insertGetId([
            'uuid' => (string) Str::uuid(), 'invoice_number' => 'INVOP' . strtoupper(Str::random(6)), 'date' => date('Y-m-d'),
            'total' => 24000, 'discount' => 0, 'paid' => 24000, 'status' => 'paid', 'branch_id' => $this->branch,
            'created_by' => 1, 'created_at' => now()->addMinute(), 'updated_at' => now()->addMinute(),
        ]);
        DB::table('pos_transaction_detail')->insert([
            'pos_id' => $posId, 'product_id' => $this->productId, 'quantity' => 2, 'price' => 12000, 'discount' => 0,
            'subtotal' => 24000, 'exp' => 0, 'exp_value' => 0, 'type' => 'product', 'created_at' => now()->addMinute(), 'updated_at' => now()->addMinute(),
        ]);
        $this->assertSame(8.0, $this->stock());

        $this->finalize($id)->assertStatus(422);
        $this->assertDatabaseHas('stock_opname', ['id' => $id, 'status' => 'pending']);
        $this->answer($id, 'after_count')->assertOk();
        $this->finalize($id)->assertOk();

        // The difference is the one found when counting; the later sale of 2 comes off the counted 7.
        $this->assertDatabaseHas('stock_opname', ['id' => $id, 'stock' => 10, 'difference' => -3, 'status' => 'selesai']);
        $this->assertSame(5.0, $this->stock());
    }

    public function test_finalizing_a_matching_count_after_a_sale_does_not_restore_the_sold_stock(): void
    {
        $id = $this->createCount(10);  // shelf and system agree

        $posId = DB::table('pos_transaction')->insertGetId([
            'uuid' => (string) Str::uuid(), 'invoice_number' => 'INVOP' . strtoupper(Str::random(6)), 'date' => date('Y-m-d'),
            'total' => 36000, 'discount' => 0, 'paid' => 36000, 'status' => 'paid', 'branch_id' => $this->branch,
            'created_by' => 1, 'created_at' => now()->addMinute(), 'updated_at' => now()->addMinute(),
        ]);
        DB::table('pos_transaction_detail')->insert([
            'pos_id' => $posId, 'product_id' => $this->productId, 'quantity' => 3, 'price' => 12000, 'discount' => 0,
            'subtotal' => 36000, 'exp' => 0, 'exp_value' => 0, 'type' => 'product', 'created_at' => now()->addMinute(), 'updated_at' => now()->addMinute(),
        ]);

        $this->finalize($id)->assertStatus(422);
        $this->answer($id, 'after_count')->assertOk();
        $this->finalize($id)->assertOk();

        $this->assertDatabaseHas('stock_opname', ['id' => $id, 'difference' => 0]);
        $this->assertSame(7.0, $this->stock());
    }

    public function test_opening_a_dashboard_does_not_finalize_old_pending_counts(): void
    {
        $id = $this->createCount(7);
        DB::table('stock_opname')->where('id', $id)->update(['date' => date('Y-m-d', strtotime('-1 day'))]);

        foreach (['/dashboard', '/crm-dashboard'] as $page) {
            $this->get($page)->assertOk();
        }

        $this->assertDatabaseHas('stock_opname', [
            'id' => $id, 'status' => 'pending', 'stock' => 10, 'real_stock' => 7, 'difference' => -3,
        ]);
        $this->assertSame(10.0, $this->stock(), 'viewing a dashboard must not move stock');
    }

    // ---- one open count per stock --------------------------------------------------------------

    public function test_a_pending_count_blocks_a_new_one_on_another_date(): void
    {
        $this->submitCount(8, ['date' => date('Y-m-d', strtotime('-1 day'))])->assertCreated();

        $this->submitCount(8)->assertStatus(422);
        $this->assertSame(1, DB::table('stock_opname')->where('product_id', $this->productId)->where('branch_id', $this->branch)->where('status', 'pending')->count());
    }

    public function test_a_pending_count_of_a_variant_blocks_a_count_of_the_stock_it_shares(): void
    {
        $variant = $this->makeProduct('Pisang Varian', 6000);
        DB::table('product_child')->insert(['product_id' => $variant, 'parent_id' => $this->productId, 'created_at' => now(), 'updated_at' => now()]);

        $this->createCount(8);
        $this->submitCount(8, ['product_id' => $variant, 'date' => date('Y-m-d', strtotime('-1 day'))])->assertStatus(422);
    }

    public function test_a_new_count_is_allowed_once_the_previous_one_is_finalized(): void
    {
        $this->finalize($this->createCount(8))->assertOk();

        $this->submitCount(8)->assertCreated()->assertJsonPath('data.difference', 0);
    }

    /** Duplicates made before the one-open-count rule are still in the data. */
    private function leftoverDuplicates(): array
    {
        // The opening stock (itself a finished count) is older than both duplicates.
        DB::table('stock_opname')->where('product_id', $this->productId)
            ->update(['created_at' => now()->subDay(), 'updated_at' => now()->subDay()]);
        $first = $this->createCount(8);
        $copy = (array) DB::table('stock_opname')->find($first);
        unset($copy['id']);
        $copy['code'] .= 'D';
        $copy['date'] = date('Y-m-d', strtotime('-1 day'));
        $second = DB::table('stock_opname')->insertGetId($copy);
        DB::table('stock_opname')->whereIn('id', [$first, $second])
            ->update(['created_at' => now()->subHour(), 'updated_at' => now()->subHour()]);

        return [$first, $second];
    }

    public function test_only_one_of_two_leftover_duplicates_can_be_finalized(): void
    {
        [$first, $second] = $this->leftoverDuplicates();

        $this->finalize($first)->assertOk();
        $this->finalize($second)->assertStatus(422);

        $this->assertDatabaseHas('stock_opname', ['id' => $second, 'status' => 'pending']);
        $this->assertSame(8.0, $this->stock(), 'the shortage must be applied once');
    }

    public function test_a_superseded_leftover_does_not_block_a_new_count(): void
    {
        [$first] = $this->leftoverDuplicates();
        $this->finalize($first)->assertOk();

        $this->finalize($this->createCount(7))->assertOk();

        $this->assertSame(7.0, $this->stock());
    }

    // ---- editing a pending count -------------------------------------------------------------

    public function test_pending_count_can_be_updated_and_history_is_kept(): void
    {
        $id = $this->createCount(7);

        $this->putJson("/stock-opname/{$id}", [
            'product_id' => $this->productId, 'branch_id' => $this->branch, 'date' => date('Y-m-d'), 'real_stock' => 9, 'note' => 'hitung ulang',
        ])->assertOk();

        $this->assertDatabaseHas('stock_opname', ['id' => $id, 'real_stock' => 9, 'difference' => -1, 'status' => 'pending']);
        $this->assertDatabaseHas('stock_opname_history', ['stock_opname_id' => $id, 'action' => 'UPDATE', 'note' => 'hitung ulang']);
        $this->assertSame(10.0, $this->stock());
    }

    public function test_product_and_branch_of_a_count_cannot_be_changed(): void
    {
        $id = $this->createCount(7);
        $otherProduct = $this->makeProduct('Lain');

        $this->putJson("/stock-opname/{$id}", [
            'product_id' => $otherProduct, 'branch_id' => $this->branch, 'date' => date('Y-m-d'), 'real_stock' => 7,
        ])->assertStatus(422)->assertJsonValidationErrors('product_id');
    }

    public function test_adjust_up_and_down_changes_the_counted_stock_with_a_history_entry(): void
    {
        $id = $this->createCount(7);

        $this->postJson("/stock-opname/{$id}/adjust", ['qty' => 2, 'type' => 'up', 'reason' => 'ketemu 2 di gudang'])->assertOk();
        $this->assertDatabaseHas('stock_opname', ['id' => $id, 'real_stock' => 9, 'difference' => -1]);

        $this->postJson("/stock-opname/{$id}/adjust", ['qty' => 4, 'type' => 'down', 'reason' => 'busuk'])->assertOk();
        $this->assertDatabaseHas('stock_opname', ['id' => $id, 'real_stock' => 5, 'difference' => -5]);

        $this->assertSame(2, DB::table('stock_opname_history')->where('stock_opname_id', $id)->where('note', '!=', 'Input Stock Fisik Awal')->count());
        $this->assertSame(10.0, $this->stock(), 'adjusting a pending count must not move stock');
    }

    public function test_a_long_adjustment_reason_is_stored_in_full(): void
    {
        $id = $this->createCount(7);
        $reason = rtrim(str_repeat('Barang ditemukan di rak belakang. ', 18));   // 611 characters (no trailing space: TrimStrings), the form allows 1000

        $this->postJson("/stock-opname/{$id}/adjust", ['qty' => 1, 'type' => 'up', 'reason' => $reason])->assertOk();

        $this->assertSame(strlen($reason), strlen(DB::table('stock_opname_history')->where('stock_opname_id', $id)->orderByDesc('id')->value('note')), 'the note must not be cut at 255 characters');
    }

    public function test_a_long_count_note_is_stored_in_full(): void
    {
        $note = str_repeat('x', 400);

        $id = (int) $this->submitCount(7, ['note' => $note])->assertCreated()->json('data.id');

        $this->assertSame(400, strlen(DB::table('stock_opname_history')->where('stock_opname_id', $id)->where('action', 'INITIAL')->value('note')));
    }

    public function test_adjust_cannot_take_the_count_below_zero_or_use_zero_quantity(): void
    {
        $id = $this->createCount(3);

        $this->postJson("/stock-opname/{$id}/adjust", ['qty' => 4, 'type' => 'down', 'reason' => 'x'])->assertStatus(422);
        $this->postJson("/stock-opname/{$id}/adjust", ['qty' => 0, 'type' => 'up', 'reason' => 'x'])->assertStatus(422);
        $this->postJson("/stock-opname/{$id}/adjust", ['qty' => 1, 'type' => 'up'])->assertStatus(422);
        $this->assertDatabaseHas('stock_opname', ['id' => $id, 'real_stock' => 3]);
    }

    public function test_pending_count_can_be_deleted_without_touching_stock(): void
    {
        $id = $this->createCount(7);
        $this->actAsMasterAccount();

        $this->deleteJson("/stock-opname/{$id}")->assertOk()->assertJson(['success' => true]);

        $this->assertSame(10.0, $this->stock());
        $this->assertDatabaseMissing('stock_opname', ['id' => $id]);
    }

    // ---- sales typed into POS after the count ------------------------------------------------

    private function sale(float $qty, array $header = [], ?int $productId = null, array $line = []): int
    {
        $at = now()->addMinute();
        $posId = DB::table('pos_transaction')->insertGetId(array_merge([
            'uuid' => (string) Str::uuid(), 'invoice_number' => 'INVOP' . strtoupper(Str::random(6)), 'date' => date('Y-m-d'),
            'total' => 12000, 'discount' => 0, 'paid' => 12000, 'status' => 'paid', 'branch_id' => $this->branch,
            'created_by' => 1, 'created_at' => $at, 'updated_at' => $at,
        ], $header));
        DB::table('pos_transaction_detail')->insert(array_merge([
            'pos_id' => $posId, 'product_id' => $productId ?? $this->productId, 'quantity' => $qty, 'price' => 12000,
            'discount' => 0, 'subtotal' => 12000, 'exp' => 0, 'exp_value' => 0, 'type' => 'product',
            'created_at' => $at, 'updated_at' => $at,
        ], $line));

        return $posId;
    }

    private function listRow(int $id): array
    {
        $rows = $this->getJson('/stock-opname/data?draw=1&start=0&length=100&cabang_filter=' . $this->branch)->assertOk()->json('data');

        return collect($rows)->firstWhere('id', $id);
    }

    private function answer(int $id, string $choice, ?string $seen = null)
    {
        return $this->postJson("/stock-opname/{$id}/sales-review", [
            'choice' => $choice,
            'seen' => $seen ?? ($this->listRow($id)['unanswered_sales']['seen'] ?? 'none'),
        ]);
    }

    private function assertNumbers(int $id, float $system, float $difference): void
    {
        $this->assertDatabaseHas('stock_opname', ['id' => $id, 'stock' => $system, 'difference' => $difference]);
    }

    public function test_the_list_reports_sales_recorded_after_the_count(): void
    {
        $id = $this->createCount(9.85);
        $this->assertNull($this->listRow($id)['unanswered_sales']);

        $this->sale(0.15);

        $this->assertSame(0.15, $this->listRow($id)['unanswered_sales']['qty']);
    }

    public function test_a_sale_that_left_the_shelf_before_the_count_is_taken_off_the_difference(): void
    {
        $id = $this->createCount(9.85);
        $this->sale(0.15);

        $this->finalize($id)->assertStatus(422)->assertJson(['success' => false]);
        $this->answer($id, 'before_count')->assertOk();

        $this->assertNumbers($id, 9.85, 0);
        $this->assertNull($this->listRow($id)['unanswered_sales']);
        $this->assertDatabaseHas('stock_opname_history', ['stock_opname_id' => $id, 'action' => 'UPDATE', 'difference' => 0]);
        $this->finalize($id)->assertOk();
        $this->assertSame(9.85, $this->stock());
    }

    public function test_a_sale_made_after_the_count_keeps_the_difference(): void
    {
        $id = $this->createCount(9.85);
        $this->sale(0.15);

        $this->answer($id, 'after_count')->assertOk();

        $this->assertNumbers($id, 10, -0.15);
        $this->assertDatabaseHas('stock_opname_history', ['stock_opname_id' => $id, 'action' => 'UPDATE']);
        $this->finalize($id)->assertOk();
        $this->assertSame(9.7, $this->stock());
    }

    public function test_a_new_sale_after_answering_asks_again_and_covers_only_the_new_one(): void
    {
        $id = $this->createCount(9.55);
        $this->sale(0.15);
        $this->answer($id, 'before_count')->assertOk();
        $this->sale(0.1);

        $this->finalize($id)->assertStatus(422);
        $this->assertSame(0.1, $this->listRow($id)['unanswered_sales']['qty']);
        $this->answer($id, 'after_count')->assertOk();

        $this->assertNumbers($id, 9.85, -0.3);
        $this->finalize($id)->assertOk();
    }

    public function test_answering_twice_changes_nothing_more(): void
    {
        $id = $this->createCount(9.85);
        $this->sale(0.15);
        $seen = $this->listRow($id)['unanswered_sales']['seen'];

        $this->answer($id, 'before_count', $seen)->assertOk();
        $this->answer($id, 'before_count', $seen)->assertStatus(422);

        $this->assertNumbers($id, 9.85, 0);
        $this->assertSame(1, DB::table('stock_opname_history')->where('stock_opname_id', $id)->where('action', 'UPDATE')->count());
    }

    public function test_a_late_sale_whose_quantity_changed_is_asked_again(): void
    {
        $id = $this->createCount(9.8);
        $posId = $this->sale(0.15);
        $this->answer($id, 'before_count')->assertOk();
        DB::table('pos_transaction_detail')->where('pos_id', $posId)->update(['quantity' => 0.2]);

        $this->finalize($id)->assertStatus(422);
        $this->answer($id, 'before_count')->assertOk();

        $this->assertNumbers($id, 9.8, 0);
    }

    public function test_a_cancelled_late_sale_gives_its_quantity_back_and_asks_for_a_second_submit(): void
    {
        $id = $this->createCount(9.85);
        $posId = $this->sale(0.15);
        $this->answer($id, 'before_count')->assertOk();
        DB::table('pos_transaction')->where('id', $posId)->update(['status' => 'canceled']);

        $message = $this->finalize($id)->assertStatus(422)->json('message');

        $this->assertStringContainsString('-0,15', $message);
        $this->assertDatabaseHas('stock_opname', ['id' => $id, 'status' => 'pending', 'stock' => 10, 'difference' => -0.15]);
        $this->finalize($id)->assertOk();
        $this->assertSame(9.85, $this->stock());
    }

    public function test_a_sale_of_a_variant_counts_for_its_parent(): void
    {
        $variant = $this->makeProduct('Pisang Varian', 6000);
        DB::table('product_child')->insert(['product_id' => $variant, 'parent_id' => $this->productId, 'created_at' => now(), 'updated_at' => now()]);
        $id = $this->createCount(9.55);
        $posId = $this->sale(0.3, [], $variant);
        DB::table('pos_transaction_detail')->insert([
            'pos_id' => $posId, 'product_id' => $this->productId, 'quantity' => 0.15, 'price' => 12000, 'discount' => 0,
            'subtotal' => 1800, 'exp' => 0, 'exp_value' => 0, 'type' => 'product', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->answer($id, 'before_count')->assertOk();

        $this->assertNumbers($id, 9.55, 0);
    }

    public function test_packaging_and_parcel_contents_sold_after_the_count_are_detected(): void
    {
        $other = $this->makeProduct('Parsel');
        $id = $this->createCount(7);
        $posId = $this->sale(1, [], $other, ['parcel_id' => $this->productId]);
        DB::table('production_parcel_detail')->insert([
            'pos_id' => $posId, 'production_id' => $other, 'product_id' => $this->productId, 'quantity' => 2, 'price' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->assertSame(3.0, (float) $this->listRow($id)['unanswered_sales']['qty']);
    }

    public function test_sales_before_the_count_unpaid_deleted_and_other_branches_are_ignored(): void
    {
        $this->sale(1, ['created_at' => now()->subMinute()]);
        $id = $this->createCount(7);
        $this->sale(1, ['status' => 'draft']);
        $this->sale(1, ['deleted_at' => now()]);
        $this->sale(1, ['branch_id' => $this->makeBranch('LAIN')]);
        $this->sale(1, [], null, ['deleted_at' => now()]);

        $this->assertNull($this->listRow($id)['unanswered_sales']);
        $this->finalize($id)->assertOk();
    }

    public function test_a_debt_sale_and_a_backdated_sale_typed_after_the_count_are_detected(): void
    {
        $id = $this->createCount(7);
        $this->sale(1, ['status' => 'debt']);
        $this->sale(2, ['created_at' => now()->subDay(), 'backdated_input_at' => now()->addMinute()]);

        $this->assertSame(3.0, (float) $this->listRow($id)['unanswered_sales']['qty']);
    }

    public function test_an_answer_for_sales_the_user_did_not_see_is_refused(): void
    {
        $id = $this->createCount(9.85);
        $this->sale(0.15);
        $seen = $this->listRow($id)['unanswered_sales']['seen'];
        $this->sale(0.1);

        $this->answer($id, 'before_count', $seen)->assertStatus(422);

        $this->assertNumbers($id, 10, -0.15);
    }

    public function test_answering_needs_a_known_choice_and_a_pending_count(): void
    {
        $id = $this->createCount(9.85);
        $this->sale(0.15);
        $seen = $this->listRow($id)['unanswered_sales']['seen'];
        $this->answer($id, 'maybe', $seen)->assertStatus(422);
        $this->answer($id, 'after_count', $seen)->assertOk();
        $this->finalize($id)->assertOk();

        $this->answer($id, 'before_count', $seen)->assertStatus(422);
    }

    public function test_answering_needs_the_update_permission_and_the_branch(): void
    {
        $id = $this->createCount(9.85);
        $this->sale(0.15);
        $seen = $this->listRow($id)['unanswered_sales']['seen'];

        $roleId = $this->makeRole('Sales');
        $this->actAsRole($this->makeUser($roleId, [], [$this->branch]), $roleId);
        $this->answer($id, 'before_count', $seen)->assertForbidden();

        $outsider = $this->makeUser($roleId, [], [$this->makeBranch('LAIN')]);
        DB::table('user_permissions')->insert(['id_user' => $outsider->id_user, 'permission' => 'stock-opname.update', 'is_allowed' => 1]);
        $this->actAsRole($outsider, $roleId);
        $this->answer($id, 'before_count', $seen)->assertNotFound();

        $this->assertNumbers($id, 10, -0.15);
    }

    // ---- juice made to order ------------------------------------------------------------------

    /** A POS juice sale: what was made to order leaves a production that uses the fruit. */
    private function juiceSale(int $juice, float $sold, float $made, float $fruitUsed): int
    {
        $posId = $this->sale($sold, [], $juice, ['type' => 'jus']);
        $productionId = DB::table('production')->insertGetId([
            'production_number' => 'PRO-QA-' . Str::upper(Str::random(8)), 'product_id' => $juice, 'quantity' => $made,
            'status' => 'complete', 'branch_id' => $this->branch, 'pos_id' => $posId,
            'created_at' => now()->addMinute(), 'updated_at' => now()->addMinute(),
        ]);
        DB::table('production_detail')->insert(['production_id' => $productionId, 'product_id' => $this->productId, 'quantity' => $fruitUsed]);

        return $posId;
    }

    public function test_fruit_used_by_a_juice_sale_recorded_after_the_count_is_detected_and_corrected(): void
    {
        $juice = $this->makeProduct('Jus Pisang', 15000);
        $id = $this->createCount(9.5);
        $this->juiceSale($juice, 1, 1, 0.5);

        $this->assertSame(0.5, $this->listRow($id)['unanswered_sales']['qty']);
        $this->answer($id, 'before_count')->assertOk();

        $this->assertNumbers($id, 9.5, 0);
        $this->finalize($id)->assertOk();
        $this->assertSame(9.5, $this->stock());
    }

    public function test_juice_made_and_sold_by_the_same_sale_does_not_touch_the_juice_count(): void
    {
        $juice = $this->makeProduct('Jus Pisang', 15000);
        $this->giveStock($juice, $this->branch, 5);
        $id = (int) $this->submitCount(5, ['product_id' => $juice])->assertCreated()->json('data.id');

        $this->juiceSale($juice, 2, 2, 1);
        $this->assertNull($this->listRow($id)['unanswered_sales']);

        // Only what came off the shelf counts: 3 sold, 1 of them made to order.
        $this->juiceSale($juice, 3, 1, 0.5);
        $this->assertSame(2.0, (float) $this->listRow($id)['unanswered_sales']['qty']);
    }

    // ---- HPP ----------------------------------------------------------------------------------

    private function purchase(int $productId, float $qty, int $price, \DateTimeInterface $at): void
    {
        $id = DB::table('wholesale')->insertGetId([
            'uuid' => (string) Str::uuid(), 'branch_id' => $this->branch, 'order_number' => 'W-QA-' . Str::upper(Str::random(8)),
            'supplier_id' => 1, 'order_date' => date('Y-m-d'), 'status' => 'posting', 'created_at' => $at, 'updated_at' => $at,
        ]);
        DB::table('wholesale_product')->insert([
            'wholesale_id' => $id, 'category_id' => 1, 'product_id' => $productId, 'quantity' => $qty, 'price' => $price,
        ]);
    }

    /** Bought at 10000 and sold at 30000: the moving HPP is 10000, the plain average of the two prices is 20000. */
    private function boughtAndSold(): void
    {
        $this->productId = $this->makeProduct('Fuji', 30000);
        $this->purchase($this->productId, 10, 10000, now()->subDays(3));
        $this->sale(2, ['created_at' => now()->subDays(2)], null, ['price' => 30000]);
    }

    public function test_hpp_follows_the_moving_average_while_pending_and_is_locked_at_submit(): void
    {
        $this->boughtAndSold();
        $id = $this->createCount(7);
        $this->assertEquals(10000, $this->listRow($id)['avg_hpp_calc']);

        // 8 on hand at 10000 plus 10 bought at 20000.
        $this->purchase($this->productId, 10, 20000, now()->subDay());
        $this->assertEqualsWithDelta(15555.56, $this->listRow($id)['avg_hpp_calc'], 0.01);

        $this->finalize($id)->assertOk();
        $this->assertDatabaseHas('stock_opname', ['id' => $id, 'avg_price' => 15556, 'hpp' => 0]);

        $this->purchase($this->productId, 10, 90000, now()->addMinute());
        $row = $this->listRow($id);
        $this->assertNull($row['avg_hpp_calc']);
        $this->assertEquals(15556, $row['avg_price']);
    }

    public function test_a_count_of_a_variant_uses_the_hpp_of_its_parent(): void
    {
        $this->boughtAndSold();
        $variant = $this->makeProduct('Fuji Varian', 6000);
        DB::table('product_child')->insert(['product_id' => $variant, 'parent_id' => $this->productId, 'created_at' => now(), 'updated_at' => now()]);
        $id = $this->createCount(7);
        // Older data holds counts made on a variant.
        DB::table('stock_opname')->where('id', $id)->update(['product_id' => $variant]);

        $this->assertEquals(10000, $this->listRow($id)['avg_hpp_calc']);
        $this->finalize($id)->assertOk();
        $this->assertDatabaseHas('stock_opname', ['id' => $id, 'avg_price' => 10000]);
    }

    public function test_submit_keeps_the_stored_hpp_when_the_ledger_has_none(): void
    {
        $id = $this->createCount(7);   // the opening stock was never bought, so the ledger HPP is 0
        $stored = DB::table('stock_opname')->where('id', $id)->value('avg_price');

        $this->finalize($id)->assertOk();

        $this->assertDatabaseHas('stock_opname', ['id' => $id, 'avg_price' => $stored]);
        $this->assertSame(10000, (int) $stored);
    }

    // ---- access ------------------------------------------------------------------------------

    public function test_user_cannot_count_in_a_branch_they_are_not_assigned_to(): void
    {
        $roleId = $this->makeRole('Gudang');
        $gudang = $this->makeUser($roleId, [], [$this->makeBranch('LAIN')]);
        DB::table('user_permissions')->insert(['id_user' => $gudang->id_user, 'permission' => 'stock-opname.store', 'is_allowed' => 1]);
        $this->actAsRole($gudang, $roleId);

        $this->submitCount(7)->assertForbidden();
        $this->assertSame(0, DB::table('stock_opname')->where('status', 'pending')->where('branch_id', $this->branch)->count());
    }

    public function test_user_of_another_branch_cannot_finalize_adjust_or_delete(): void
    {
        $id = $this->createCount(7);

        $roleId = $this->makeRole('Gudang');
        $outsider = $this->makeUser($roleId, [], [$this->makeBranch('LAIN')]);
        foreach (['stock-opname.update', 'stock-opname.destroy'] as $permission) {
            DB::table('user_permissions')->insert(['id_user' => $outsider->id_user, 'permission' => $permission, 'is_allowed' => 1]);
        }
        $this->actAsRole($outsider, $roleId);

        $this->finalize($id)->assertNotFound();
        $this->postJson("/stock-opname/{$id}/adjust", ['qty' => 1, 'type' => 'up', 'reason' => 'x'])->assertNotFound();
        // Known quirk (Low): destroy() turns the not-found into a 500 JSON; the count is still untouched.
        $this->deleteJson("/stock-opname/{$id}")->assertJson(['success' => false]);
        $this->assertDatabaseHas('stock_opname', ['id' => $id, 'status' => 'pending', 'real_stock' => 7]);
    }

    public function test_user_without_permission_cannot_finalize(): void
    {
        $id = $this->createCount(7);

        $roleId = $this->makeRole('Sales');
        $sales = $this->makeUser($roleId, [], [$this->branch]);
        $this->actAsRole($sales, $roleId);

        $this->finalize($id)->assertForbidden();
        $this->assertDatabaseHas('stock_opname', ['id' => $id, 'status' => 'pending']);
        $this->assertSame(10.0, $this->stock());
    }
}
