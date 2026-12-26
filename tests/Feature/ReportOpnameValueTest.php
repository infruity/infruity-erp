<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Report\Http\Controllers\MobileReportController;
use Modules\Report\Http\Controllers\ReportController;
use Tests\Support\QaFixtures;
use Tests\TestCase;

/**
 * Laba Disesuaikan values a finished count at the HPP locked at Submit (stock_opname.avg_price). The endpoint tests
 * skip themselves while the report is locked (ReportController::LOCKED_REPORTS).
 * Run: php vendor/bin/phpunit -c phpunit.mysql.xml
 */
class ReportOpnameValueTest extends TestCase
{
    use DatabaseTransactions;
    use QaFixtures;

    private const DAY = '2026-12-10';

    private int $branchId;

    private int $productId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->requireMysqlTestDatabase();

        $this->branchId = $this->makeBranch('Laba');
        $this->productId = $this->makeProduct('Melon');
        $this->actAsRole($this->makeUser($this->superAdminRoleId(), [], [$this->branchId]), 1);

        $posId = DB::table('pos_transaction')->insertGetId([
            'uuid' => (string) Str::uuid(), 'invoice_number' => 'INV-' . Str::random(8), 'date' => self::DAY,
            'total' => 100000, 'discount' => 0, 'paid' => 100000, 'status' => 'paid', 'branch_id' => $this->branchId,
            'created_by' => 1, 'created_at' => self::DAY . ' 10:00:00', 'updated_at' => self::DAY . ' 10:00:00',
        ]);
        DB::table('pos_transaction_detail')->insert([
            'pos_id' => $posId, 'product_id' => $this->productId, 'quantity' => 5, 'price' => 20000, 'discount' => 0,
            'subtotal' => 100000, 'subtotal_hpp' => 40000, 'exp' => 0, 'exp_value' => 0, 'type' => 'product',
            'created_at' => self::DAY . ' 10:00:00', 'updated_at' => self::DAY . ' 10:00:00',
        ]);
        // 3 short and 1 over at Rp8.000: a net loss of Rp16.000. The open count is not a correction yet.
        $this->opname(-3, 'selesai');
        $this->opname(1, 'selesai');
        $this->opname(-50, 'pending');
    }

    private function opname(float $difference, string $status, ?int $productId = null): void
    {
        DB::table('stock_opname')->insert([
            'code' => 'SO-' . Str::random(8), 'date' => self::DAY, 'branch_id' => $this->branchId, 'status' => $status,
            'product_id' => $productId ?? $this->productId, 'stock' => 100, 'real_stock' => 100 + $difference, 'difference' => $difference,
            'avg_price' => 8000, 'created_by' => 1, 'created_at' => self::DAY . ' 11:00:00', 'updated_at' => self::DAY . ' 11:00:00',
        ]);
    }

    private function filters(array $extra = []): array
    {
        return ['start_date' => self::DAY, 'end_date' => self::DAY, 'branch_id' => $this->branchId] + $extra;
    }

    private function skipWhileLocked(): void
    {
        if (ReportController::isLocked('report-profit-adjusted.index')) {
            $this->markTestSkipped('Laba Disesuaikan is locked.');
        }
    }

    public function test_the_phone_report_values_counts_at_the_locked_hpp(): void
    {
        $request = Request::create('/', 'GET', $this->filters());
        $request->setUserResolver(fn () => auth()->user());
        $events = (new \ReflectionMethod(MobileReportController::class, 'events'))
            ->invoke(app(MobileReportController::class), $request, 'adjusted')->get();

        $counts = $events->where('type', 'Stock Opname');
        $this->assertCount(2, $counts);
        $this->assertEquals(-16000, $counts->sum('amount'));
        $this->assertEquals(16000, $counts->sum('correction'));
        $this->assertEquals(44000, $events->sum('amount'));
    }

    public function test_the_report_list_values_counts_at_the_locked_hpp(): void
    {
        $this->skipWhileLocked();
        $response = $this->getJson(route('report-profit-adjusted.data', $this->filters(['draw' => 1, 'start' => 0, 'length' => 50])))->assertOk();

        $row = collect($response->json('data'))->firstWhere('product_id', $this->productId);
        $this->assertEquals(60000, $row['laba_kotor']);
        $this->assertEquals(16000, $row['koreksi_stock']);
        $this->assertEquals(44000, $row['laba_disesuaikan']);
        $this->assertSame('- Rp 16.000', $response->json('grand_total_koreksi_stock'));
    }

    public function test_the_computer_and_the_phone_show_the_same_totals(): void
    {
        $this->skipWhileLocked();
        // Neither of these products was sold in the period, so only the phone counted them.
        $this->opname(-2, 'selesai', $this->makeProduct('Durian'));
        $sortirId = DB::table('sortir_transaction')->insertGetId([
            'uuid' => (string) Str::uuid(), 'invoice_number' => 'SRT-' . Str::random(8), 'branch_id' => $this->branchId,
            'date' => self::DAY, 'total' => 5000, 'status' => 'paid', 'created_by' => 1,
            'created_at' => self::DAY . ' 12:00:00', 'updated_at' => self::DAY . ' 12:00:00',
        ]);
        DB::table('sortir_transaction_detail')->insert([
            'sortir_id' => $sortirId, 'product_id' => $this->makeProduct('Salak'), 'quantity' => 1, 'price' => 5000,
            'discount' => 0, 'subtotal' => 5000, 'created_by' => 1,
        ]);

        $totals = ['grand_total_laba_kotor', 'grand_total_laba_disesuaikan'];
        foreach (['' => 'Rp 23.000', 'Durian' => '- Rp 16.000', 'Salak' => '- Rp 5.000', 'Melon' => 'Rp 44.000', '10 desember' => 'Rp 23.000', '11 desember' => 'Rp 0'] as $search => $expected) {
            $filters = $this->filters(['draw' => 1, 'start' => 0, 'length' => 50, 'search' => ['value' => (string) $search]]);
            $computer = $this->getJson(route('report-profit-adjusted.data', $filters))->assertOk();
            $phone = $this->getJson(route('reports.mobile.dates', ['type' => 'adjusted'] + $filters))->assertOk();

            $this->assertSame($expected, $phone->json('grand_total_laba_disesuaikan'), "phone, search '{$search}'");
            foreach ($totals as $total) {
                $this->assertSame($this->number($phone->json($total)), $this->number($computer->json($total)), "{$total}, search '{$search}'");
            }
        }
    }

    /** "Rp -16.000" and "- Rp 16.000" are the same amount. */
    private function number(string $rupiah): int
    {
        return (int) preg_replace('/[^0-9]/', '', $rupiah) * (str_contains($rupiah, '-') ? -1 : 1);
    }

    public function test_the_product_history_values_counts_at_the_locked_hpp(): void
    {
        $this->skipWhileLocked();
        $rows = collect($this->getJson(route('report-profit-adjusted.history', $this->filters(['product_id' => $this->productId])))
            ->assertOk()->json('data'))->where('type', 'Stock Opname');

        $this->assertEqualsCanonicalizing([24000.0, -8000.0], $rows->pluck('correction_raw')->map(fn ($v) => (float) $v)->values()->all());
    }

    public function test_no_report_reads_the_never_filled_hpp_column_of_a_count(): void
    {
        foreach (['ReportController', 'MobileReportController'] as $controller) {
            $source = file_get_contents(base_path("Modules/Report/Http/Controllers/{$controller}.php"));
            $this->assertStringNotContainsString('stock_opname.hpp', $source);
            $this->assertStringNotContainsString('o.hpp', $source);
        }
    }
}
