<?php

namespace Tests\Support;

use App\Support\InventorySnapshot;
use Illuminate\Support\Carbon;
use App\Support\ErpMobileAction;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

/**
 * Penyesuaian HPP scenarios: 10 apples at Rp10.000 bought before the window, the clock at the posting moment, and
 * sales, waste and adjustments made through the real endpoints. saveTransaction disconnects the database, so rows are
 * committed and removed afterwards instead of rolled back.
 */
trait HppAdjustmentFixtures
{
    use QaFixtures;

    private const POSTED = '2026-11-08 12:00:00';

    private int $branch;
    private int $productId;
    private int $cash;

    protected function setUp(): void
    {
        parent::setUp();
        $this->requireMysqlTestDatabase();
        // saveTransaction disconnects the database, so DatabaseTransactions cannot isolate these tests.
        $this->rememberCommittedBaseline();

        $this->at('2026-10-20 08:00:00');
        $this->branch = $this->makeBranch('HPP');
        $this->productId = $this->makeProduct('Apel', 40000);
        $this->giveStock($this->productId, $this->branch, 10, 10000);
        $this->cash = $this->paymentMethodId('Cash');
        $this->actAsMasterAccount();
        $this->at(self::POSTED);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        $this->cleanCommittedRows();
        parent::tearDown();
    }

    protected function at(string $time): void
    {
        Carbon::setTestNow(Carbon::parse($time));
    }

    protected function items(float $newHpp, ?int $productId = null): array
    {
        return ['items' => [['product_id' => $productId ?? $this->productId, 'new_hpp' => $newHpp]]];
    }

    protected function submit(float $newHpp, ?int $productId = null)
    {
        return $this->postJson('/hpp-adjustment', $this->items($newHpp, $productId));
    }

    protected function latest(): object
    {
        return InventorySnapshot::latestHpp([$this->productId])[$this->productId];
    }

    protected function mobileCreateUrl(): ?string
    {
        $request = Request::create('/hpp-adjustment');
        $request->setRouteResolver(fn () => Route::getRoutes()->match($request));

        return ErpMobileAction::resolve($request)['url'];
    }

    protected function buy(string $time, float $qty, int $price, ?int $productId = null): void
    {
        $this->at($time);
        $id = DB::table('wholesale')->insertGetId([
            'uuid' => (string) Str::uuid(), 'branch_id' => $this->branch, 'order_number' => 'WQA' . Str::upper(Str::random(8)),
            'order_date' => date('Y-m-d'), 'status' => 'posting', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('wholesale_product')->insert([
            'wholesale_id' => $id, 'product_id' => $productId ?? $this->productId, 'quantity' => $qty, 'price' => $price, 'status' => 'complete',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->at(self::POSTED);
    }

    protected function saveDraft(array $override): int
    {
        $payload = array_merge([
            'customer_id' => null, 'date' => date('Y-m-d'), 'invoice_number' => 'INVQA' . Str::upper(Str::random(8)),
            'items' => [], 'discount' => 0, 'ongkir' => 0, 'discount_ongkir' => 0, 'status' => 'draft', 'branch_id' => $this->branch,
        ], $override);

        return (int) $this->postJson('/pos/save-transaction', $payload)->assertOk()->json('transaksi_id');
    }

    protected function pay(int $pos, int $amount): void
    {
        $this->postJson('/pos/savePayment', [
            'idempotency_key' => (string) Str::uuid(), 'date' => date('Y-m-d'), 'transaction_id' => $pos,
            'payments' => [['payment_id' => $this->cash, 'amount' => number_format($amount, 0, ',', '.')]],
            'total_payment' => $amount,
        ])->assertOk()->assertJson(['success' => true]);
    }

    /** A paid sale of a product at $time; the clock is left there. */
    protected function sale(string $time, float $qty = 2, ?int $productId = null, ?int $branch = null): int
    {
        $this->at($time);
        $total = (int) (40000 * $qty);
        $pos = $this->saveDraft([
            'items' => [['id' => $productId ?? $this->productId, 'price' => 40000, 'qty' => $qty, 'discount' => 0, 'total_input' => $total]],
            'subtotal' => $total, 'total' => $total, 'branch_id' => $branch ?? $this->branch,
        ]);
        $this->pay($pos, $total);
        $this->at(self::POSTED);

        return $pos;
    }

    /** A paid juice sale made to order from one fruit per cup. */
    protected function juiceSale(string $time, int $juice, int $cups, ?int $fruit = null): int
    {
        $this->at($time);
        $total = 30000 * $cups;
        $pos = $this->saveDraft([
            'items' => [['id' => 'jus1', 'price' => 30000, 'qty' => $cups, 'discount' => 0, 'total_input' => $total]],
            'jus' => [[
                'productId' => $juice, 'qty' => $cups, 'price' => 30000, 'discount' => 0, 'total_input' => $total,
                'product_receipt_id' => [$fruit ?? $this->productId], 'product_receipt_qty' => [1],
            ]],
            'subtotal' => $total, 'total' => $total,
        ]);
        $this->pay($pos, $total);

        return $pos;
    }

    protected function line(int $pos): object
    {
        return DB::table('pos_transaction_detail')->where('pos_id', $pos)->whereNull('deleted_at')->first();
    }

    /** Everything a restatement must leave alone on a note. */
    protected function noteStamps(int $pos): array
    {
        return [
            (array) DB::table('pos_transaction_detail')->where('pos_id', $pos)
                ->first(['price', 'quantity', 'discount', 'subtotal', 'exp', 'exp_value', 'created_at', 'updated_at']),
            (array) DB::table('pos_transaction')->where('id', $pos)->first(['total', 'paid', 'created_at', 'updated_at']),
        ];
    }

    protected function ledgerCogs(int $product, int $pos): float
    {
        return (float) DB::table('product_hpp')->where('product_id', $product)->where('trx_type', 'penjualan')
            ->where('trx_id', $pos)->sum('cogs');
    }

    /** Sum of subtotal_hpp on each note = the ledger COGS of the products it took stock of. */
    protected function assertNotesEqualLedger(array $notes, array $ledgers): void
    {
        foreach ($notes as $pos) {
            $onNote = (float) DB::table('pos_transaction_detail')->where('pos_id', $pos)->whereNull('deleted_at')->sum('subtotal_hpp');
            $booked = array_sum(array_map(fn ($product) => $this->ledgerCogs($product, $pos), $ledgers));
            $this->assertEqualsWithDelta($booked, $onNote, 0.05, "note {$pos}");
        }
    }

    /** A sortir (waste) document; "paid" is finished, "draft" is not. Returns its id. */
    protected function waste(string $time, float $qty, string $status = 'paid', int $price = 10000, int $discount = 0, ?int $productId = null, ?int $id = null): int
    {
        $this->at($time);
        $response = $this->postJson('/sortir/save-transaction', [
            'branch_id' => $this->branch, 'date' => date('Y-m-d'), 'status' => $status, 'sortir_id' => $id,
            'items' => [['id' => $productId ?? $this->productId, 'qty' => $qty, 'price' => $price, 'discount' => $discount]],
        ])->assertOk();
        $this->at(self::POSTED);

        return (int) $response->json('transaksi_id');
    }
}
