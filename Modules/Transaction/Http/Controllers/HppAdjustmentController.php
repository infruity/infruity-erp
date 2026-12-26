<?php

namespace Modules\Transaction\Http\Controllers;

use App\Support\AvatarTone;
use App\Support\DocumentNumber;
use App\Support\InventorySnapshot;
use App\Traits\HasAccessControl;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Modules\Master\Entities\Product;
use Modules\Transaction\Entities\HppAdjustment;

/**
 * HPP adjustments. A posted one revalues the stock from that moment on (product_hpp.sql). Quantities never change.
 * A draft only records the request and is not applied.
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
        $adjustments = $rows->map(function (HppAdjustment $row) use ($creators) {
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
                'url' => $row->status === 'draft' && check_access('hpp-adjustment.store') ? route('hpp-adjustment.edit', $row->id) : null,
                'status' => $row->status === 'posted' ? 'Disesuaikan' : 'Pending',
                'code' => $row->code,
                'created_by' => $creators[$row->created_by] ?? '-',
                'title' => $items->count() > 1 ? $first.' +'.($items->count() - 1).' produk' : $first,
                'items' => $items,
                'difference' => $row->total_difference,
                'reason' => $row->reason,
                'date' => $row->created_at->locale('id')->translatedFormat('d M Y, H:i'),
                'tone' => AvatarTone::cssClass($first),
            ];
        });
        $alpinejs = true;

        return view('transaction::hpp-adjustment.index', compact('adjustments', 'alpinejs'));
    }

    /** The form again, filled with a draft. */
    public function edit(int $id)
    {
        return $this->create(HppAdjustment::with('items.product:id,name')->where('status', 'draft')->findOrFail($id));
    }

    public function create(?HppAdjustment $draft = null)
    {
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
        $ledger = InventorySnapshot::latestHpp($products->pluck('id'));
        $products = $products->reject(fn ($product) => isset($services[$product->id]))->map(function ($product) use ($ledger) {
            return [
                'id' => $product->id, 'name' => $product->name,
                'unit' => $product->unit?->abbreviation ?? '-',
                ...$this->figures($ledger[$product->id] ?? null),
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
                'new_hpp' => $item->new_hpp,
            ];
        })->values();

        return view('transaction::hpp-adjustment.create', compact('products', 'items', 'draft', 'alpinejs'));
    }

    /** Current saldo and HPP of one product, for the preview on the form. */
    public function product(int $id)
    {
        $this->authorizeAccess('hpp-adjustment.store');

        return response()->json($this->position($this->adjustableProduct($id)));
    }

    /** Only a draft can be removed: a posted adjustment is part of the ledger. */
    public function destroy(int $id)
    {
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
        $this->authorizeAccess('hpp-adjustment.store');

        $validated = $request->validate([
            'reason' => 'nullable|string|max:1000',
            'draft' => 'boolean',
            'items' => 'required|array|min:1|max:100',
            'items.*.product_id' => 'required|integer|distinct',
            'items.*.new_hpp' => 'required|numeric|min:0|max:999999999999',
        ]);

        DocumentNumber::lock('hpp-adjustment');

        try {
            $adjustment = DB::transaction(function () use ($validated, $id) {
                $draft = $id ? HppAdjustment::lockForUpdate()->findOrFail($id) : null;
                abort_if($draft && $draft->status !== 'draft', 422, 'Penyesuaian ini sudah diterapkan.');

                $lines = array_map(fn (array $item) => $this->line($item), $validated['items']);

                $adjustment = $draft ?? new HppAdjustment(['code' => DocumentNumber::next(HppAdjustment::class, 'code', 'HPP'.now()->format('ym'))]);
                $adjustment->fill([
                    'reason' => $validated['reason'] ?? '', // the form no longer asks for one
                    'total_difference' => round(array_sum(array_column($lines, 'difference')), 6),
                    'status' => empty($validated['draft']) ? 'posted' : 'draft',
                    'created_by' => Auth::id(),
                ]);
                // The ledger dates the revaluation by created_at: an old draft takes effect now, not back then.
                $adjustment->created_at = now();
                $adjustment->save();
                $adjustment->items()->delete();
                $adjustment->items()->createMany($lines);

                return $adjustment;
            });
        } finally {
            DocumentNumber::unlock('hpp-adjustment');
        }

        return response()->json(['message' => $adjustment->status === 'draft' ? 'Draft disimpan.' : 'HPP disesuaikan.', 'data' => $adjustment], $id ? 200 : 201);
    }

    /** One checked line. The figures are read on the server: what the browser shows is never trusted. */
    private function line(array $item): array
    {
        $productId = $this->adjustableProduct((int) $item['product_id']);
        $name = Product::whereKey($productId)->value('name');
        ['qty' => $qty, 'hpp' => $oldHpp] = $this->position($productId);

        abort_if($qty <= 0, 422, "{$name}: saldo stok kosong atau minus, tidak ada nilai yang bisa disesuaikan.");

        $newHpp = round((float) $item['new_hpp'], 6);
        abort_if(abs($newHpp - $oldHpp) < 0.000001, 422, "{$name}: HPP disesuaikan sama dengan HPP sekarang.");

        return [
            'product_id' => $productId,
            'qty' => $qty,
            'old_hpp' => $oldHpp,
            'new_hpp' => $newHpp,
            'difference' => round($qty * ($newHpp - $oldHpp), 6),
        ];
    }

    private function adjustableProduct(int $id): int
    {
        Product::findOrFail($id);
        abort_if(DB::table('product_child')->where('product_id', $id)->exists(), 422, 'Sesuaikan HPP pada produk induknya.');
        abort_if(Product::serviceIds([$id]) !== [], 422, 'Produk jasa tidak memiliki HPP.');

        return $id;
    }

    /** @return array{qty: float, hpp: float} stock of all branches and the moving HPP, from the ledger */
    private function position(int $productId): array
    {
        return $this->figures(InventorySnapshot::latestHpp([$productId])[$productId] ?? null);
    }

    /** @return array{qty: float, hpp: float} */
    private function figures(?object $row): array
    {
        return ['qty' => (float) ($row->qty_berjalan ?? 0), 'hpp' => (float) ($row->hpp_berjalan ?? 0)];
    }
}
