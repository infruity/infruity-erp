<?php

namespace Modules\Transaction\Http\Controllers;

use App\Models\RoleMenu;
use App\Support\AvatarTone;
use App\Support\DocumentNumber;
use App\Support\HppRestatement;
use App\Support\LedgerSql;
use App\Support\StockLock;
use App\Traits\HasAccessControl;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Modules\Master\Entities\Product;
use Modules\Transaction\Entities\HppAdjustment;

/**
 * HPP adjustments. A posted one applies from 00:00 seven days before it was posted: the ledger revalues that window
 * (product_hpp.sql) and the notes sold and waste booked in it get the new cost (HppRestatement). Quantities never
 * change, and a posted one cannot be undone from these pages (only by hpp:batalkan-penyesuaian). A draft only records
 * the request. Only the master account may adjust.
 */
class HppAdjustmentController extends Controller
{
    use HasAccessControl;

    public function index()
    {
        if ($denied = $this->requireAccess('hpp-adjustment.index')) {
            return $denied;
        }

        $rows = HppAdjustment::with('items.product:id,name')->latest('created_at')->latest('id')->get();
        $creators = DB::table('users')->whereIn('id_user', $rows->pluck('created_by')->unique())->pluck('nm_user', 'id_user');
        $mayAdjust = RoleMenu::isMasterAccount() && check_access('hpp-adjustment.store');
        $adjustments = $rows->map(function (HppAdjustment $row) use ($creators, $mayAdjust) {
            $items = $row->items->map(fn ($item) => [
                'product_id' => $item->product_id,
                'product' => $item->product?->name ?? '-',
                'qty' => $item->qty,
                'old_hpp' => $item->old_hpp,
                'new_hpp' => $item->new_hpp,
                'difference' => $item->difference,
            ]);
            $first = $items->first()['product'] ?? '-';

            return [
                'id' => $row->id,
                'url' => $row->status === 'draft' && $mayAdjust ? route('hpp-adjustment.edit', $row->id) : null,
                'status' => ['posted' => 'Disesuaikan', 'cancelled' => 'Dibatalkan'][$row->status] ?? 'Pending',
                'code' => $row->code,
                'created_by' => $creators[$row->created_by] ?? '-',
                'title' => $items->count() > 1 ? $first.' +'.($items->count() - 1).' produk' : $first,
                'items' => $items,
                'difference' => $row->total_difference,
                'sales_difference' => $row->status === 'draft' ? null : $row->sales_difference,
                'waste_difference' => $row->status === 'draft' ? null : $row->waste_difference,
                'effective_from' => $row->effective_from?->locale('id')->translatedFormat('d M Y, H:i'),
                'reason' => $row->reason,
                'date' => $row->created_at->locale('id')->translatedFormat('d M Y, H:i'),
                'tone' => AvatarTone::cssClass($first),
            ];
        });
        $alpinejs = true;
        $windowStart = $this->windowStartLabel();

        return view('transaction::hpp-adjustment.index', compact('adjustments', 'mayAdjust', 'windowStart', 'alpinejs'));
    }

    /** The form again, filled with a draft. */
    public function edit(int $id)
    {
        $this->authorizeMaster();

        return $this->create(HppAdjustment::with('items.product:id,name')->where('status', 'draft')->findOrFail($id));
    }

    public function create(?HppAdjustment $draft = null)
    {
        $this->authorizeMaster();
        if ($denied = $this->requireAccess('hpp-adjustment.store')) {
            return $denied;
        }

        // Variants share their parent's HPP, and a service has none.
        // Same set as the Master > Produk list: no variants, no parcels.
        $products = Product::query()
            ->whereNotIn('id', DB::table('product_child')->select('product_id'))
            ->where('tipe', '!=', 'parcel')
            ->with('unit:id,abbreviation')
            ->orderBy('name')
            ->get(['id', 'name', 'product_unit']);
        $services = array_flip(Product::serviceIds($products->pluck('id')->all()));
        $positions = $this->positions($products->pluck('id')->all(), HppAdjustment::windowStart(now()));
        $products = $products->reject(fn ($product) => isset($services[$product->id]))->map(function ($product) use ($positions) {
            return [
                'id' => $product->id, 'name' => $product->name,
                'unit' => $product->unit?->abbreviation ?? '-',
                ...$this->figures($positions[$product->id] ?? []),
            ];
        })->values();
        $alpinejs = true;

        // Saldo and HPP are today's, not the ones at the time the draft was saved.
        $current = $products->keyBy('id');
        $items = collect($draft?->items)->map(function ($item) use ($current) {
            $product = $current[$item->product_id] ?? [];

            return [
                'product_id' => $item->product_id,
                'name' => $product['name'] ?? $item->product?->name ?? '-',
                'unit' => $product['unit'] ?? '-',
                'qty' => $product['qty'] ?? 0.0,
                'hpp' => $product['hpp'] ?? 0.0,
                'used' => $product['used'] ?? false,
                'new_hpp' => $item->new_hpp,
            ];
        })->values();

        $windowStart = $this->windowStartLabel();

        return view('transaction::hpp-adjustment.create', compact('products', 'items', 'draft', 'windowStart', 'alpinejs'));
    }

    /** Current saldo and HPP of one product, for the preview on the form. */
    public function product(int $id)
    {
        $this->authorizeMaster();
        $this->authorizeAccess('hpp-adjustment.store');

        $id = $this->adjustableProduct($id);

        return response()->json($this->figures($this->positions([$id], HppAdjustment::windowStart(now()))[$id] ?? []));
    }

    /** Only a draft can be removed: a posted adjustment is part of the ledger. */
    public function destroy(int $id)
    {
        $this->authorizeMaster();
        $this->authorizeAccess('hpp-adjustment.store');

        DB::transaction(function () use ($id) {
            $draft = HppAdjustment::lockForUpdate()->findOrFail($id);
            abort_if($draft->status !== 'draft', 422, 'Penyesuaian yang sudah diterapkan tidak bisa dihapus.');
            $draft->delete(); // the items go with it (cascade)
        });

        return response()->json(['message' => 'Draft dihapus.']);
    }

    public function update(Request $request, int $id)
    {
        return $this->store($request, $id);
    }

    /** Saves a new adjustment, or rewrites draft $id. */
    public function store(Request $request, ?int $id = null)
    {
        $this->authorizeMaster();
        $this->authorizeAccess('hpp-adjustment.store');

        $validated = $request->validate([
            'reason' => 'nullable|string|max:1000',
            'draft' => 'boolean',
            'items' => 'required|array|min:1|max:100',
            'items.*.product_id' => 'required|integer|distinct',
            'items.*.new_hpp' => 'required|numeric|gt:0|max:999999999999',
        ]);

        // The HPP is shared by all branches: no sale may be settled at the old one while notes are rewritten.
        // Taken before the transaction and before the number lock, see StockLock.
        $adjustment = StockLock::during(DB::table('branch')->pluck('id')->all(), function () use ($validated, $id) {
            DocumentNumber::lock('hpp-adjustment');
            try {
                return DB::transaction(fn () => $this->save($validated, $id));
            } finally {
                DocumentNumber::unlock('hpp-adjustment');
            }
        });

        return response()->json(['message' => $adjustment->status === 'draft' ? 'Draft disimpan.' : 'HPP disesuaikan.', 'data' => $adjustment], $id ? 200 : 201);
    }

    private function save(array $validated, ?int $id): HppAdjustment
    {
        $draft = $id ? HppAdjustment::lockForUpdate()->findOrFail($id) : null;
        abort_if($draft && $draft->status !== 'draft', 422, 'Penyesuaian ini sudah diterapkan.');

        $postedAt = now();
        $from = HppAdjustment::windowStart($postedAt);
        $posted = empty($validated['draft']);
        $lines = array_map(fn (array $item) => $this->line($item, $from), $validated['items']);
        // Reads the notes and their ledger values as they are before this adjustment exists.
        $restatement = $posted ? new HppRestatement(array_column($lines, 'new_hpp', 'product_id'), $from) : null;

        $adjustment = $draft ?? new HppAdjustment(['code' => DocumentNumber::next(HppAdjustment::class, 'code', 'HPP'.$postedAt->format('ym'))]);
        $adjustment->fill([
            'reason' => $validated['reason'] ?? '', // the form no longer asks for one
            'total_difference' => round(array_sum(array_column($lines, 'difference')), 6),
            'effective_from' => $posted ? $from : null,
            'status' => $posted ? 'posted' : 'draft',
            'created_by' => Auth::id(),
        ]);
        // The posting moment, also for an old draft.
        $adjustment->created_at = $postedAt;
        $adjustment->save();
        $adjustment->items()->delete();
        $adjustment->items()->createMany($lines);

        if ($restatement) {
            ['sales' => $sales, 'waste' => $waste] = $restatement->apply($adjustment->id);
            $adjustment->fill(['sales_difference' => $sales, 'waste_difference' => $waste])->save();
        }

        return $adjustment;
    }

    /** One checked line. The figures are read on the server: what the browser shows is never trusted. */
    private function line(array $item, Carbon $from): array
    {
        $productId = $this->adjustableProduct((int) $item['product_id']);
        $name = Product::whereKey($productId)->value('name');
        $rows = $this->positions([$productId], $from)[$productId] ?? [];
        ['qty' => $qty, 'hpp' => $oldHpp, 'used' => $used] = $this->figures($rows);
        $newHpp = round((float) $item['new_hpp'], 6);
        // Unfinished waste is not in the ledger yet, but its saved price is rewritten too.
        $waste = HppRestatement::wasteLines([$productId], $from);
        $wasted = (clone $waste)->exists();

        abort_if($qty <= 0 && ! $used && ! $wasted, 422, "{$name}: tidak ada stok, penjualan, pemakaian, maupun barang buang dalam 7 hari terakhir, tidak ada nilai yang bisa disesuaikan.");

        $differs = fn (float $value) => abs($newHpp - $value) >= 0.000001;
        // Only what stock left at counts: a purchase row's own average is replaced again in the same second.
        $changes = $differs($oldHpp) || collect($rows)->contains(fn ($row) => $row['in_window'] && $row['out'] && $differs($row['unit']))
            || $waste->where('d.price', '!=', round($newHpp, 2))->exists();
        abort_unless($changes, 422, "{$name}: HPP disesuaikan sama dengan HPP yang sudah berlaku, tidak ada yang berubah.");

        return [
            'product_id' => $productId,
            'qty' => $qty,
            'old_hpp' => $oldHpp,
            'new_hpp' => $newHpp,
            'difference' => round(max(0.0, $qty) * ($newHpp - $oldHpp), 6),
        ];
    }

    private function adjustableProduct(int $id): int
    {
        $product = Product::findOrFail($id);
        abort_if(DB::table('product_child')->where('product_id', $id)->exists(), 422, 'Sesuaikan HPP pada produk induknya.');
        abort_if($product->tipe === 'parcel', 422, 'HPP parcel mengikuti isinya.');
        abort_if(Product::serviceIds([$id]) !== [], 422, 'Produk jasa tidak memiliki HPP.');

        return $id;
    }

    /**
     * The ledger of each product (all branches), newest row first, reduced to what an adjustment needs.
     *
     * @return array<int, list<array{qty: float, hpp: float, unit: float, out: bool, used: bool, in_window: bool}>>
     */
    private function positions(array $productIds, Carbon $from): array
    {
        $rows = LedgerSql::hpp($productIds)->toBase()->orderByDesc('seq')
            ->get(['product_id', 'type', 'qty_berjalan', 'hpp_berjalan', 'harga_satuan', 'trx_type', 'created_at']);
        $start = $from->toDateTimeString();

        $positions = [];
        foreach ($rows as $row) {
            $positions[(int) $row->product_id][] = [
                'qty' => (float) $row->qty_berjalan,
                'hpp' => (float) $row->hpp_berjalan,
                'unit' => (float) $row->harga_satuan,
                'out' => $row->type === '-',
                // Sold, used in juice or a production, or thrown away.
                'used' => in_array($row->trx_type, ['penjualan', 'bahan_produksi', 'barang_buang'], true),
                'in_window' => (string) $row->created_at >= $start,
            ];
        }

        return $positions;
    }

    /** @return array{qty: float, hpp: float, used: bool} stock, moving HPP and whether any was used in the window */
    private function figures(array $rows): array
    {
        return [
            'qty' => $rows[0]['qty'] ?? 0.0,
            'hpp' => $rows[0]['hpp'] ?? 0.0,
            'used' => collect($rows)->contains(fn ($row) => $row['used'] && $row['in_window']),
        ];
    }

    private function windowStartLabel(): string
    {
        return HppAdjustment::windowStart(now())->locale('id')->translatedFormat('d M Y');
    }

    private function authorizeMaster(): void
    {
        abort_unless(RoleMenu::isMasterAccount(), 403, 'Penyesuaian HPP hanya untuk akun master.');
    }
}
