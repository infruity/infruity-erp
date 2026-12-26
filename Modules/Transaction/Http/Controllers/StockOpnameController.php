<?php

namespace Modules\Transaction\Http\Controllers;

use App\Support\StockLock;
use App\Support\OpnameSalesReview;
use App\Support\Like;
use App\Support\ProductHpp;
use App\Support\NegativeStockWarning;
use App\Support\DocumentNumber;
use Illuminate\Contracts\Support\Renderable;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Carbon;
use Modules\Transaction\Entities\StockOpname;
use Yajra\DataTables\Facades\DataTables;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Auth;
use Modules\Master\Entities\Branch;
use Modules\Master\Entities\UserBranch;
use Exception;

class StockOpnameController extends Controller
{
    use \App\Traits\HasAccessControl;

    private function allowedOpname($id): StockOpname
    {
        return StockOpname::whereIn('branch_id', UserBranch::getUserBranch())->findOrFail($id);
    }

    /**
     * Display a listing of the resource.
     * @return Renderable
     */
    public function index()
    {
        if ($denied = $this->requireAccess('stock-opname.index')) {
            return $denied;
        }

        $userBranches = UserBranch::getUserBranch();
        $data['branches'] = Branch::whereIn('id', $userBranches)->get();

        $emptyStockProducts = NegativeStockWarning::forBranches($userBranches);

        $data['emptyStockData'] = $emptyStockProducts;

        return view('transaction::stock-opname.index', $data);
    }

    /**
     * Show the form for creating a new resource.
     * @return Renderable
     */
    public function create()
    {
        if ($denied = $this->requireAccess('stock-opname.create')) {
            return $denied;
        }

        return view('transaction::create');
    }

    /**
     * Store a newly created resource in storage.
     * @param Request $request
     * @return Renderable
     */
    public function store(Request $request)
    {
        if ($denied = $this->requireAccess('stock-opname.store')) {
            return $denied;
        }

        // Validasi input
        $validated = $request->validate([
            'product_id' => 'required|exists:products,id',
            'branch_id' => 'required|exists:branch,id',
            'date' => 'required|date',
            'real_stock' => 'required|numeric|min:0',
            'note' => 'nullable|string',
            'details' => 'nullable|array',
            'details.*.name' => 'required|string',
            'details.*.qty' => 'required|numeric|min:0',
        ]);

        abort_unless(in_array((int) $validated['branch_id'], array_map('intval', UserBranch::getUserBranch()), true), 403);

        \App\Support\StockProduct::assertCountable([$validated['product_id']], 'product_id');
        // The ledger takes every row of a variant out of the parent's stock, so a count there could only lower it.
        if (DB::table('product_child')->where('product_id', $validated['product_id'])->exists()) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'product_id' => 'Produk varian memakai stok produk induknya. Hitung produk induknya.',
            ]);
        }

        $family = StockOpname::stockFamily($validated['product_id']);

        // Held until the row is saved, so two counts made at the same moment get different codes.
        DocumentNumber::lock('stock-opname');

        // Simpan data ke database
        try {
            DB::beginTransaction();
            // Taken before any other read, so two saves of the same stock run one after the other
            // and the second one sees the first.
            DB::table('products')->where('id', $family[0])->lockForUpdate()->first();

            // One open count per stock, whatever its date: two open counts hold the same difference.
            $open = StockOpname::whereIn('product_id', $family)
                ->where('branch_id', $validated['branch_id'])
                ->where('status', '!=', 'selesai')
                ->orderBy('id')
                ->get()
                ->first(fn ($count) => ! $count->isSuperseded($family));
            if ($open) {
                DB::rollBack();
                return response()->json([
                    'message' => "Produk ini (atau variannya) masih punya stock opname yang belum selesai di cabang ini: {$open->code}, tanggal "
                        . Carbon::parse($open->date)->format('d/m/Y') . '. Koreksi atau Submit yang itu dulu.',
                ], 422);
            }

            $productStock = DB::table('product_stock')
                ->where('id', $validated['product_id'])
                ->where('branch_id', $validated['branch_id'])
                ->first();
            if (!$productStock) {
                DB::rollBack();
                return response()->json([
                    'message' => 'Stok produk tidak ditemukan.',
                ], 404);
            }
            // Follows the ledger until Submit, which locks it.
            $avg_price = (int) round((float) (ProductHpp::ledger([$validated['product_id']])[$validated['product_id']] ?? 0));
            $stockAvailable = $productStock->stock_available;
            $stock = new StockOpname();
            $stock->code = StockOpname::getOrderNumber();
            $stock->product_id = $validated['product_id'];
            $stock->date = $validated['date'];
            $stock->branch_id = $validated['branch_id'];
            $stock->avg_price = $avg_price;
            $stock->stock = $stockAvailable;
            $stock->real_stock = $validated['real_stock'];
            $stock->difference =  (Double)$validated['real_stock'] - (Double)$stockAvailable;
            $stock->details = isset($validated['details']) ? json_encode($validated['details']) : null;
            $stock->status = 'pending';
            $stock->created_by = Auth::user()->id_user;
            $stock->save();

            $noteText = $request->input('note') ?: 'Input Stock Fisik Awal';
            DB::table('stock_opname_history')->insert([
                'stock_opname_id' => $stock->id,
                'action' => 'INITIAL',
                'note' => $noteText,
                'real_stock' => $stock->real_stock,
                'difference' => $stock->difference,
                'details' => $stock->details,
                'created_by' => Auth::user()->id_user,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            DB::commit();
        } catch (Exception $e) {
            DB::rollback();
            if ($e instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface
                || $e instanceof \Illuminate\Database\Eloquent\ModelNotFoundException
                || $e instanceof \Illuminate\Validation\ValidationException) {
                throw $e;
            }
            return response()->json([
                'message' => 'Transaksi gagal disimpan.',
                'data' => $stock
            ], 404);
        } finally {
            DocumentNumber::unlock('stock-opname');
        }

        // Kirim response JSON
        return response()->json([
            'message' => 'Transaksi berhasil disimpan.',
            'data' => $stock
        ], 201);
    }

    /**
     * Show the specified resource.
     * @param int $id
     * @return Renderable
     */
    public function show($id)
    {
        return view('transaction::show');
    }

    /**
     * Show the form for editing the specified resource.
     * @param int $id
     * @return Renderable
     */
    public function edit($id)
    {
        if ($denied = $this->requireAccess('stock-opname.edit')) {
            return $denied;
        }

        $stock = StockOpname::with('product.unit')->whereIn('branch_id', UserBranch::getUserBranch())->findOrFail($id);
        $stock->name = $stock->product->name;

        // Fetch latest history note
        $latestHistory = DB::table('stock_opname_history')
            ->where('stock_opname_id', $id)
            ->orderBy('created_at', 'desc')
            ->first();
        $stock->note = $latestHistory ? $latestHistory->note : '';

        return response()->json($stock);
    }

    /**
     * Update the specified resource in storage.
     * @param Request $request
     * @param int $id
     * @return Renderable
     */
    public function update(Request $request, $id)
    {
        if ($denied = $this->requireAccess('stock-opname.update')) {
            return $denied;
        }

        $validated = $request->validate([
            'product_id' => 'required|exists:products,id',
            'branch_id' => 'required|exists:branch,id',
            'date' => 'required|date',
            'real_stock' => 'required|numeric|min:0',
            'note' => 'nullable|string',
            'details' => 'nullable|array',
            'details.*.name' => 'required|string',
            'details.*.qty' => 'required|numeric|min:0',
        ]);

        abort_unless(in_array((int) $validated['branch_id'], array_map('intval', UserBranch::getUserBranch()), true), 403);

        try {
            DB::beginTransaction();
            $stock = StockOpname::whereIn('branch_id', UserBranch::getUserBranch())->lockForUpdate()->findOrFail($id);
            abort_if($stock->status === 'selesai', 422, 'Stock opname yang sudah selesai tidak dapat diubah.');
            if ((int) $stock->product_id !== (int) $validated['product_id']
                || (int) $stock->branch_id !== (int) $validated['branch_id']) {
                throw \Illuminate\Validation\ValidationException::withMessages(['product_id' => 'Produk dan cabang stock opname tidak dapat diubah.']);
            }

            $stock->product_id = $validated['product_id'];
            $stock->date = $validated['date'];
            $stock->branch_id = $validated['branch_id'];
            $stock->real_stock = $validated['real_stock'];
            $stock->difference = (Double)$validated['real_stock'] - (Double)$stock->stock;
            $stock->details = isset($validated['details']) ? json_encode($validated['details']) : null;
            $stock->updated_by = Auth::user()->id_user;
            $stock->save();

            $noteText = $request->input('note') ?: 'Penyesuaian Stok Fisik';
            DB::table('stock_opname_history')->insert([
                'stock_opname_id' => $stock->id,
                'action' => 'UPDATE',
                'note' => $noteText,
                'real_stock' => $stock->real_stock,
                'difference' => $stock->difference,
                'details' => $stock->details,
                'created_by' => Auth::user()->id_user,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            DB::commit();
        } catch (Exception $e) {
            DB::rollback();
            if ($e instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface
                || $e instanceof \Illuminate\Database\Eloquent\ModelNotFoundException
                || $e instanceof \Illuminate\Validation\ValidationException) {
                throw $e;
            }
            return response()->json([
                'message' => 'Transaksi gagal diperbarui.',
            ], 500);
        }

        return response()->json([
            'message' => 'Transaksi berhasil diperbarui.',
            'data' => $stock
        ]);
    }

    /**
     * Remove the specified resource from storage.
     * @param int $id
     * @return Renderable
     */
    public function destroy($id)
    {
        if ($denied = $this->requireAccess('stock-opname.destroy')) {
            return $denied;
        }

        try {
            DB::beginTransaction();
            $stock = StockOpname::whereIn('branch_id', UserBranch::getUserBranch())->lockForUpdate()->findOrFail($id);
            $stock->delete();
            DB::commit();
            return response()->json([
                'success' => true,
                'message' => 'Data berhasil dihapus.'
            ]);
        } catch (\Exception $e) {
            report($e);
            DB::rollback();
            return response()->json([
                'success' => false,
                'message' => 'Gagal menghapus data: ' . $e->getMessage()
            ], 500);
        }
    }

    public function export(Request $request)
    {
        $this->authorizeAccess('stock-opname.index');
        return \Maatwebsite\Excel\Facades\Excel::download(new \App\Exports\StockOpnameExport($request), 'stock-opname-'.date('YmdHis').'.xlsx');
    }

    public function preview(Request $request)
    {
        $this->authorizeAccess('stock-opname.index');
        $userBranches = UserBranch::getUserBranch();
        $query = StockOpname::with('product.unit')
            ->whereIn('stock_opname.branch_id', $userBranches);

        $branchStr = 'SEMUA CABANG';
        if ($request->has('cabang_filter') && $request->cabang_filter !== 'all') {
            $query->where('stock_opname.branch_id', $request->cabang_filter);
            $branch = Branch::find($request->cabang_filter);
            if ($branch) {
                $branchStr = $branch->name;
            }
        }

        $dateStr = '';
        if ($request->has('start_date') && $request->start_date != '') {
            $query->whereDate('stock_opname.date', '>=', $request->start_date);
            $start = \Carbon\Carbon::parse($request->start_date);
            $dateStr .= $start->translatedFormat('d F Y');
        }

        if ($request->has('end_date') && $request->end_date != '') {
            $query->whereDate('stock_opname.date', '<=', $request->end_date);
            $end = \Carbon\Carbon::parse($request->end_date);
            if ($request->start_date != $request->end_date) {
                $dateStr .= ' - ' . $end->translatedFormat('d F Y');
            }
        }

        if ($dateStr == '') {
            $dateStr = 'SEMUA TANGGAL';
        }

        $data = $query->orderBy('stock_opname.created_at', 'desc')->get();

        return view('transaction::stock-opname.exports.preview', [
            'data' => $data,
            'branchStr' => $branchStr,
            'dateStr' => $dateStr
        ]);
    }

    public function get_data(Request $request)
    {
        $this->authorizeAccess('stock-opname.index');
        $request->validate([
            'status_filter' => ['nullable', 'in:all,draft,selesai'],
            'result_filter' => ['nullable', 'in:all,lebih,kurang,sesuai'],
        ]);
        $userBranches = UserBranch::getUserBranch();
        $query = StockOpname::with('product.unit')
            ->leftJoin('users', 'stock_opname.created_by', '=', 'users.id_user')
            ->leftJoin('branch', 'stock_opname.branch_id', '=', 'branch.id')
            ->leftJoin('products', 'stock_opname.product_id', '=', 'products.id')
            ->select(
                'stock_opname.*',
                'users.nm_user as creator_name',
                'branch.name as branch_name',
                'products.name as product_name',
                DB::raw('(SELECT COUNT(*) FROM stock_opname_discussions WHERE stock_opname_discussions.stock_opname_id = stock_opname.id) as discussions_count'),
                DB::raw('(SELECT COUNT(*) FROM stock_opname_history WHERE stock_opname_history.stock_opname_id = stock_opname.id) as history_count')
            )
            ->whereIn('stock_opname.branch_id', $userBranches);

        if ($request->has('cabang_filter') && $request->cabang_filter !== 'all') {
            $query->where('stock_opname.branch_id', $request->cabang_filter);
        }

        if ($request->has('start_date') && $request->start_date != '') {
            $query->whereDate('stock_opname.date', '>=', $request->start_date);
        }

        if ($request->has('end_date') && $request->end_date != '') {
            $query->whereDate('stock_opname.date', '<=', $request->end_date);
        }

        // "Draf" is the pending status; the label the list renders is the same one filtered here.
        if ($request->filled('status_filter') && $request->status_filter !== 'all') {
            $query->where('stock_opname.status', $request->status_filter === 'draft' ? 'pending' : 'selesai');
        }

        // A row's difference is the one found at counting time, pending or finalized.
        // Filter on that same expression so a filtered list never contradicts the numbers it shows.
        $resultFilter = $request->input('result_filter', 'all');
        if (in_array($resultFilter, ['lebih', 'kurang', 'sesuai'], true)) {
            // Compare in exact thousandths, exactly like OpnameSalesReview::difference(): rounding the plain
            // subtraction is ambiguous at half-cent ties, where SQL and binary floats disagree.
            $gap = 'ROUND(stock_opname.real_stock * 1000) - ROUND(stock_opname.stock * 1000)';
            $query->whereRaw(match ($resultFilter) {
                'lebih' => "{$gap} >= 5",
                'kurang' => "{$gap} <= -5",
                'sesuai' => "{$gap} BETWEEN -4 AND 4",
            });
        }

        $query->orderBy('stock_opname.created_at', 'desc');

        $response = DataTables::of($query)
            ->filter(function ($q) use ($request) {
                if ($request->has('search') && !empty($request->search['value'])) {
                    $search = $request->search['value'];
                    $q->where(function ($sub) use ($search) {
                        $sub->where('stock_opname.code', 'like', Like::contains($search))
                            ->orWhere('products.name', 'like', Like::contains($search))
                            ->orWhere('users.nm_user', 'like', Like::contains($search))
                            ->orWhere('branch.name', 'like', Like::contains($search));
                    });
                }
            })
            ->addIndexColumn()
            ->make(true);

        // Looked up for the rows on this page only: the ledger reads are too costly to join into the paged query.
        $payload = $response->getData(true);
        $rows = $payload['data'] ?? [];
        if ($rows !== []) {
            $pending = StockOpname::whereIn('id', array_column($rows, 'id'))->where('status', '!=', 'selesai')->get()->keyBy('id');
            $sales = OpnameSalesReview::salesAfterCounts($pending);
            $hpp = ProductHpp::ledger($pending->pluck('product_id'));

            foreach ($rows as $i => $row) {
                $count = $pending[$row['id']] ?? null;
                // A pending count follows the current HPP; a finished one keeps the avg_price stored at Submit.
                $rows[$i]['avg_hpp_calc'] = $count ? ($hpp[$count->product_id] ?? null) : null;
                // One rounding authority: the list renders this difference and the result filter
                // compares the same expression, so a row cannot land in a bucket it contradicts.
                $rows[$i]['display_difference'] = OpnameSalesReview::difference($row['real_stock'], $row['stock']);
                $rows[$i]['unanswered_sales'] = $count
                    ? OpnameSalesReview::summary(OpnameSalesReview::unanswered($count, $sales[$count->id])) : null;
                unset($rows[$i]['sales_review']);
            }
            $payload['data'] = $rows;
        }

        return response()->json($payload, $response->getStatusCode(), $response->headers->all());
    }

    public function get_history($id)
    {
        $this->authorizeAccess('stock-opname.index');
        $stockOpname = StockOpname::with('product.unit')->whereIn('branch_id', UserBranch::getUserBranch())->findOrFail($id);
        
        $history = DB::table('stock_opname_history')
            ->leftJoin('users', 'stock_opname_history.created_by', '=', 'users.id_user')
            ->select('stock_opname_history.*', 'users.nm_user as creator_name')
            ->where('stock_opname_id', $id)
            ->orderBy('created_at', 'desc')
            ->get();

        $history->transform(function ($item) {
            $item->details = $item->details ? json_decode($item->details) : null;
            return $item;
        });
            
        if ($history->isEmpty()) {
            $creator = DB::table('users')->where('id_user', $stockOpname->created_by)->first();
            $history = collect([[
                'action' => 'INITIAL',
                'note' => 'Input Stock Fisik Awal',
                'real_stock' => $stockOpname->real_stock,
                'difference' => $stockOpname->difference,
                'details' => $stockOpname->details ? json_decode($stockOpname->details) : null,
                'created_by' => $stockOpname->created_by,
                'creator_name' => $creator ? $creator->nm_user : 'System',
                'created_at' => $stockOpname->created_at->toDateTimeString(),
            ]]);
        }
        
        return response()->json([
            'code' => $stockOpname->code,
            'unit' => $stockOpname->product->unit->abbreviation ?? 'Kg',
            'history' => $history
        ]);
    }

    public function get_discussion($id)
    {
        $this->authorizeAccess('stock-opname.index');
        $stockOpname = StockOpname::with('product')->whereIn('branch_id', UserBranch::getUserBranch())->findOrFail($id);
        
        $discussions = DB::table('stock_opname_discussions')
            ->leftJoin('users', 'stock_opname_discussions.created_by', '=', 'users.id_user')
            ->select('stock_opname_discussions.*', 'users.nm_user as creator_name')
            ->where('stock_opname_id', $id)
            ->orderBy('created_at', 'asc')
            ->get();
            
        return response()->json([
            'code' => $stockOpname->code,
            'product_name' => $stockOpname->product->name ?? '-',
            'discussions' => $discussions
        ]);
    }

    public function post_discussion(Request $request, $id)
    {
        $this->authorizeAccess('stock-opname.index');
        $stockOpname = $this->allowedOpname($id);
        
        $validated = $request->validate([
            'message' => 'required|string|max:1000'
        ]);
        
        $insertedId = DB::table('stock_opname_discussions')->insertGetId([
            'stock_opname_id' => $id,
            'message' => $validated['message'],
            'created_by' => Auth::user()->id_user,
            'created_at' => now(),
            'updated_at' => now()
        ]);
        
        $newDiscussion = DB::table('stock_opname_discussions')
            ->leftJoin('users', 'stock_opname_discussions.created_by', '=', 'users.id_user')
            ->select('stock_opname_discussions.*', 'users.nm_user as creator_name')
            ->where('stock_opname_discussions.id', $insertedId)
            ->first();
            
        return response()->json([
            'message' => 'Pesan berhasil dikirim.',
            'discussion' => $newDiscussion
        ], 201);
    }

    public function adjust(Request $request, $id)
    {
        if ($denied = $this->requireAccess('stock-opname.update')) {
            return $denied;
        }

        $validated = $request->validate([
            'qty' => 'required|numeric|min:0.01',
            'type' => 'required|in:up,down',
            'reason' => 'required|string|max:1000',
        ]);

        try {
            DB::beginTransaction();

            $stock = StockOpname::whereIn('branch_id', UserBranch::getUserBranch())->lockForUpdate()->findOrFail($id);
            abort_if($stock->status === 'selesai', 422, 'Stock opname yang sudah selesai tidak dapat diubah.');

            $oldRealStock = (float)$stock->real_stock;
            $adjustQty = (float)$validated['qty'];

            if ($validated['type'] === 'up') {
                $newRealStock = $oldRealStock + $adjustQty;
            } else {
                $newRealStock = $oldRealStock - $adjustQty;
            }

            if ($newRealStock < 0) {
                DB::rollBack();
                return response()->json([
                    'message' => 'Stok fisik setelah penyesuaian tidak boleh kurang dari 0.'
                ], 422);
            }

            $stock->real_stock = $newRealStock;
            $stock->difference = $newRealStock - (float)$stock->stock;
            $stock->updated_by = Auth::user()->id_user;
            $stock->save();

            DB::table('stock_opname_history')->insert([
                'stock_opname_id' => $stock->id,
                'action' => 'UPDATE',
                'note' => $validated['reason'],
                'real_stock' => $stock->real_stock,
                'difference' => $stock->difference,
                'details' => $stock->details,
                'created_by' => Auth::user()->id_user,
                'created_at' => now(),
                'updated_at' => now()
            ]);

            DB::commit();
        } catch (Exception $e) {
            DB::rollback();
            if ($e instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface
                || $e instanceof \Illuminate\Database\Eloquent\ModelNotFoundException
                || $e instanceof \Illuminate\Validation\ValidationException) {
                throw $e;
            }
            return response()->json([
                'message' => 'Gagal melakukan penyesuaian stok: ' . $e->getMessage()
            ], 500);
        }

        return response()->json([
            'message' => 'Penyesuaian stok berhasil disimpan.',
            'data' => $stock
        ]);
    }

    /** The user's answer for the sales recorded after the count (see OpnameSalesReview). */
    public function sales_review(Request $request, $id)
    {
        // Only ever called by script, so a plain 403 rather than a redirect to another page.
        $this->authorizeAccess('stock-opname.update');

        $validated = $request->validate([
            'choice' => 'required|in:before_count,after_count',
            'seen' => 'required|string',
        ]);
        $beforeCount = $validated['choice'] === 'before_count';
        // Read outside the transaction: the first plain read inside it must come after the locks.
        $branchIds = UserBranch::getUserBranch();
        [$family, $branchId] = $this->lockScope($id, $branchIds);

        try {
            return StockLock::during([$branchId], fn () => DB::transaction(function () use ($id, $branchIds, $family, $validated, $beforeCount) {
                $stockOpname = $this->lockCount($id, $branchIds, $family);
                if ($stockOpname->status === 'selesai') {
                    return $this->refused('Stock Opname sudah difinalisasi.');
                }

                $sales = OpnameSalesReview::salesAfterCount($stockOpname);
                $summary = OpnameSalesReview::summary(OpnameSalesReview::unanswered($stockOpname, $sales));
                if (($summary['seen'] ?? null) !== $validated['seen']) {
                    return $this->refused('Daftar penjualan setelah hitungan sudah berubah. Lihat lagi, lalu pilih kembali.');
                }

                OpnameSalesReview::answer($stockOpname, $sales, $beforeCount);
                $quantity = OpnameSalesReview::quantityText($summary['qty']);
                $this->saveReviewed($stockOpname, $beforeCount
                    ? "Penjualan {$quantity} setelah hitungan: barang sudah keluar sebelum dihitung, selisih disesuaikan."
                    : "Penjualan {$quantity} setelah hitungan: terjual setelah dihitung, selisih tetap.");

                return response()->json(['success' => true, 'message' => 'Pilihan tersimpan.', 'data' => $stockOpname]);
            }));
        } catch (Exception $e) {
            report($e);

            return $this->failed($e, 'Gagal menyimpan pilihan');
        }
    }

    public function finalize($id)
    {
        if ($denied = $this->requireAccess('stock-opname.update')) {
            return $denied;
        }

        // Read outside the transaction: the first plain read inside it must come after the locks.
        $branchIds = UserBranch::getUserBranch();
        [$family, $branchId] = $this->lockScope($id, $branchIds);

        // Held from before the transaction until it ends; see App\Support\StockLock. A refusal returns normally, so
        // whatever it saved is committed: nothing, except the numbers corrected for cancelled sales.
        try {
            return StockLock::during([$branchId], fn () => DB::transaction(function () use ($id, $branchIds, $family) {
                $stockOpname = $this->lockCount($id, $branchIds, $family);

                if ($stockOpname->status === 'selesai') {
                    return $this->refused('Stock Opname sudah difinalisasi.');
                }

                if ($stockOpname->isSuperseded($family)) {
                    return $this->refused('Opname lain untuk stok ini sudah difinalisasi setelah draf ini dibuat, jadi selisihnya tidak boleh diterapkan lagi. '
                        . 'Hapus draf ini, atau buat hitungan baru kalau stok masih berbeda.');
                }

                $sales = OpnameSalesReview::salesAfterCount($stockOpname);
                if (OpnameSalesReview::releaseCancelled($stockOpname, $sales)) {
                    $difference = OpnameSalesReview::quantityText($stockOpname->difference);
                    $this->saveReviewed($stockOpname, "Penjualan yang dibatalkan dikembalikan ke stok sistem, selisih menjadi {$difference}.");

                    return $this->refused("Ada penjualan yang dibatalkan, selisih berubah menjadi {$difference}. Periksa lalu Submit lagi.");
                }
                if (OpnameSalesReview::unanswered($stockOpname, $sales) !== []) {
                    return $this->refused('Ada penjualan yang dicatat setelah barang dihitung. Buka detail opname dan pilih dulu apakah barangnya sudah keluar sebelum dihitung.');
                }

                // HPP is locked here. Read before the status changes, so this count is not part of its own average.
                $productId = (int) $stockOpname->product_id;
                $hpp = (int) round((float) (ProductHpp::ledger([$productId])[$productId] ?? 0));
                if ($hpp !== 0) {
                    $stockOpname->avg_price = $hpp;
                }

                // Finalizing approves the difference found when the shelf was counted. The system stock
                // recorded then is not read again: sales and other movements made since the count stay
                // in the ledger, and recomputing against today's stock would undo them.
                $stockOpname->status = 'selesai';
                $stockOpname->updated_by = Auth::user()->id_user;
                $stockOpname->save();

                return response()->json([
                    'success' => true,
                    'message' => 'Stock Opname berhasil difinalisasi.',
                    'data' => $stockOpname
                ]);
            }));
        } catch (Exception $e) {
            report($e);

            return $this->failed($e, 'Gagal melakukan finalisasi');
        }
    }

    /** @return array{0: list<int>, 1: int} the count's stock family and branch, needed before the locks are taken */
    private function lockScope($id, array $branchIds): array
    {
        $count = StockOpname::whereIn('branch_id', $branchIds)->findOrFail($id);

        return [StockOpname::stockFamily($count->product_id), (int) $count->branch_id];
    }

    /** Call first inside the transaction. */
    private function lockCount($id, array $branchIds, array $family): StockOpname
    {
        DB::table('products')->where('id', $family[0])->lockForUpdate()->first();

        return StockOpname::whereIn('branch_id', $branchIds)->lockForUpdate()->findOrFail($id);
    }

    private function failed(Exception $e, string $message)
    {
        if ($e instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface
            || $e instanceof \Illuminate\Database\Eloquent\ModelNotFoundException
            || $e instanceof \Illuminate\Validation\ValidationException) {
            throw $e;
        }

        return response()->json(['success' => false, 'message' => $message . ': ' . $e->getMessage()], 500);
    }

    private function refused(string $message)
    {
        return response()->json(['success' => false, 'message' => $message], 422);
    }

    private function saveReviewed(StockOpname $stockOpname, string $note): void
    {
        $stockOpname->updated_by = Auth::user()->id_user;
        $stockOpname->save();

        DB::table('stock_opname_history')->insert([
            'stock_opname_id' => $stockOpname->id,
            'action' => 'UPDATE',
            'note' => $note,
            'real_stock' => $stockOpname->real_stock,
            'difference' => $stockOpname->difference,
            'details' => $stockOpname->details,
            'created_by' => Auth::user()->id_user,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
