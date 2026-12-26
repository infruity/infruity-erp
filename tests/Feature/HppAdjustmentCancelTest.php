<?php

namespace Tests\Feature;

use App\Support\ProductHpp;
use App\Support\ProductionCost;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Modules\Transaction\Entities\Production;
use Modules\Transaction\Entities\ProductionDetail;
use Tests\Support\HppAdjustmentFixtures;
use Tests\TestCase;

/** php artisan hpp:batalkan-penyesuaian. Run: php vendor/bin/phpunit -c phpunit.mysql.xml */
class HppAdjustmentCancelTest extends TestCase
{
    use HppAdjustmentFixtures;

    private function cancel(array $options): string
    {
        $exit = Artisan::call('hpp:batalkan-penyesuaian', $options);

        return $exit . "\n" . Artisan::output();
    }

    private function run_(string $time, int $fruit): Production
    {
        $this->at($time);
        $production = Production::forceCreate(['product_id' => $this->makeProduct('Selai ' . $fruit, 50000), 'branch_id' => $this->branch,
            'quantity' => 1, 'status' => 'posting', 'created_by' => Auth::id(), 'production_date' => date('Y-m-d')]);
        ProductionDetail::forceCreate(['production_id' => $production->id, 'product_id' => $fruit, 'quantity' => 1]);
        ProductionCost::freeze($production);

        return $production;
    }

    /** Every value a posting or cancelling may write. */
    private function figures(): array
    {
        $read = fn (string $table, array $columns) => DB::table($table)->orderBy('id')->get($columns)->map(fn ($row) => (array) $row)->all();

        return [
            $read('pos_transaction_detail', ['id', 'hpp', 'subtotal_hpp', 'exp', 'exp_value', 'updated_at']),
            $read('production', ['id', 'hpp_per_unit', 'updated_at']),
            $read('sortir_transaction_detail', ['id', 'price', 'subtotal', 'updated_at']),
            $read('sortir_transaction', ['id', 'total', 'updated_at']),
            $read('products', ['id', 'hpp']),
            $read('stock_opname', ['id', 'avg_price', 'difference']),
        ];
    }

    private function statusOf(int $id): string
    {
        return DB::table('hpp_adjustments')->where('id', $id)->value('status');
    }

    private function code(int $id): string
    {
        return DB::table('hpp_adjustments')->where('id', $id)->value('code');
    }

    /** Notes with a product, a parcel and a juice, and a waste document, all in the window. */
    private function history(): void
    {
        $this->sale('2026-11-02 09:00:00');
        $this->at('2026-11-03 09:00:00');
        $parcel = $this->saveDraft([
            'items' => [['id' => 'parcel1', 'price' => 100000, 'qty' => 1, 'discount' => 0, 'total_input' => 100000]],
            'parcel' => [['id' => 'parcel1', 'qty' => 1, 'budget' => '100000', 'fee' => '0', 'kemasan' => '',
                'data' => [['product' => $this->productId, 'qty' => 2, 'price' => 40000]]]],
            'subtotal' => 100000, 'total' => 100000,
        ]);
        $this->pay($parcel, 100000);
        $this->juiceSale('2026-11-04 09:00:00', $this->makeProduct('Jus', 30000), 2);
        $this->waste('2026-11-05 09:00:00', 1);
        ProductHpp::syncCatalog([$this->productId]); // as the pages would have left it
    }

    public function test_the_dry_run_prints_the_changes_and_writes_nothing(): void
    {
        $this->history();
        $id = $this->submit(12000)->assertCreated()->json('data.id');
        $state = [$this->figures(), (array) DB::table('hpp_adjustments')->find($id), DB::table('hpp_adjustment_restatements')->count()];

        $output = $this->cancel(['--semua' => true]);

        $this->assertStringStartsWith("0\n", $output);
        $this->assertStringContainsString($this->code($id), $output);
        $this->assertStringContainsString('SIMULASI', $output);
        $this->assertSame($state, [$this->figures(), (array) DB::table('hpp_adjustments')->find($id), DB::table('hpp_adjustment_restatements')->count()]);
        $this->assertEquals(12000, $this->latest()->hpp_berjalan);
    }

    public function test_cancelling_restores_notes_juice_parcel_and_waste_exactly(): void
    {
        $this->history();
        $before = $this->figures();
        $id = $this->submit(12000)->assertCreated()->json('data.id');
        $this->assertNotEquals($before, $this->figures());

        $this->cancel(['--kode' => $this->code($id), '--jalankan' => true]);

        $this->assertEquals($before, $this->figures());
        $this->assertSame('cancelled', $this->statusOf($id));
        $this->assertNotNull(DB::table('hpp_adjustments')->where('id', $id)->value('cancelled_at'));
        $this->assertDatabaseHas('hpp_adjustment_restatements', ['hpp_adjustment_id' => $id]);
        $this->assertSame(0, DB::table('product_hpp')->where('trx_type', 'penyesuaian_hpp')->count());
        $this->assertEquals(10000, $this->latest()->hpp_berjalan);
        $this->assertSame('Dibatalkan', $this->get('/hpp-adjustment')->viewData('adjustments')[0]['status']);

        $again = $this->cancel(['--semua' => true, '--jalankan' => true]);
        $this->assertStringStartsWith("0\n", $again);
        $this->assertEquals($before, $this->figures());
        $this->deleteJson("/hpp-adjustment/{$id}")->assertStatus(422);
    }

    public function test_two_overlapping_adjustments_are_cancelled_newest_first(): void
    {
        $this->history();
        $before = $this->figures();
        $older = $this->submit(12000)->assertCreated()->json('data.id');
        $this->at('2026-11-09 12:00:00');
        $newer = $this->submit(9000)->assertCreated()->json('data.id');

        $refused = $this->cancel(['--kode' => $this->code($older), '--jalankan' => true]);
        $this->assertStringStartsWith("1\n", $refused);
        $this->assertStringContainsString($this->code($newer), $refused);
        $this->assertSame('posted', $this->statusOf($older));

        $this->cancel(['--semua' => true, '--jalankan' => true]);

        $this->assertEquals($before, $this->figures());
        $this->assertSame(['cancelled', 'cancelled'], [$this->statusOf($older), $this->statusOf($newer)]);
    }

    public function test_exactly_one_of_kode_and_semua_is_required(): void
    {
        $this->assertStringStartsWith("1\n", $this->cancel([]));
        $this->assertStringStartsWith("1\n", $this->cancel(['--semua' => true, '--kode' => 'X']));
        $this->assertStringStartsWith("1\n", $this->cancel(['--kode' => 'TIDAK-ADA', '--jalankan' => true]));
    }

    public function test_what_was_sold_and_made_after_posting_ends_like_a_product_never_adjusted(): void
    {
        $control = $this->makeProduct('Apel Kontrol', 40000);
        $this->at('2026-10-20 08:00:00');
        $this->giveStock($control, $this->branch, 10, 10000);
        $juice = $this->makeProduct('Jus', 30000);
        $controlJuice = $this->makeProduct('Jus Kontrol', 30000);
        $first = [$this->sale('2026-11-02 09:00:00'), $this->sale('2026-11-02 09:00:00', 2, $control)];
        $this->at('2026-11-08 12:00:00');
        $id = $this->submit(12000)->assertCreated()->json('data.id');

        $notes = [$first];
        $this->buy('2026-11-09 09:00:00', 8, 20000);
        $this->buy('2026-11-09 09:00:00', 8, 20000, $control);
        $notes[] = [$this->sale('2026-11-10 09:00:00'), $this->sale('2026-11-10 09:00:00', 2, $control)];
        $notes[] = [
            $this->juiceSale('2026-11-11 09:00:00', $juice, 2),
            $this->juiceSale('2026-11-11 09:00:00', $controlJuice, 2, $control),
        ];
        // Produksi-menu runs, not made for a sale.
        $runs = [$this->run_('2026-11-11 10:00:00', $this->productId), $this->run_('2026-11-11 10:00:00', $control)];
        $this->at('2026-11-12 12:00:00');

        $this->cancel(['--kode' => $this->code($id), '--jalankan' => true]);

        foreach ($notes as [$mine, $theirs]) {
            $this->assertEquals($this->line($theirs)->hpp, $this->line($mine)->hpp);
            $this->assertEquals($this->line($theirs)->subtotal_hpp, $this->line($mine)->subtotal_hpp);
        }
        $this->assertEquals($runs[1]->fresh()->hpp_per_unit, $runs[0]->fresh()->hpp_per_unit);
        $ledger = fn (int $product) => DB::table('product_hpp')->where('product_id', $product)->orderBy('seq')
            ->get(['trx_type', 'qty', 'harga_satuan', 'nilai_masuk', 'nilai_keluar', 'hpp_berjalan', 'total_aset_berjalan'])
            ->map(fn ($row) => (array) $row)->all();
        $this->assertEquals($ledger($control), $ledger($this->productId));
        $this->assertEquals($ledger($controlJuice), $ledger($juice));
        $this->assertEquals(
            DB::table('production')->where('product_id', $controlJuice)->value('hpp_per_unit'),
            DB::table('production')->where('product_id', $juice)->value('hpp_per_unit')
        );
    }

    public function test_a_row_changed_by_hand_is_left_and_listed_and_a_deleted_note_does_not_stop_it(): void
    {
        $changed = $this->sale('2026-11-02 09:00:00');
        $deleted = $this->sale('2026-11-03 09:00:00');
        $waste = $this->waste('2026-11-04 09:00:00', 1);
        $id = $this->submit(12000)->assertCreated()->json('data.id');
        DB::table('pos_transaction_detail')->where('pos_id', $changed)->update(['hpp' => 12345]);
        DB::table('pos_transaction_detail')->where('pos_id', $deleted)->delete();
        DB::table('pos_transaction')->where('id', $deleted)->delete();
        DB::table('sortir_transaction_detail')->where('sortir_id', $waste)->delete();

        $output = $this->cancel(['--semua' => true, '--jalankan' => true]);

        $this->assertStringStartsWith("0\n", $output);
        $this->assertStringContainsString('TIDAK DIUBAH', $output);
        $this->assertStringContainsString((string) $this->line($changed)->id, $output);
        $this->assertEquals(12345, $this->line($changed)->hpp);
        $this->assertEquals(24000, $this->line($changed)->subtotal_hpp);
        $this->assertSame('cancelled', $this->statusOf($id));
    }
}
