<?php
namespace Modules\Pos\Http\Controllers;

use App\Support\PosBackdate;
use App\Support\StockLock;
use Illuminate\Support\Facades\Schema;
use App\Support\DocumentNumber;
use App\Support\NegativeStockWarning;
use Modules\Pos\Services\PaymentSubmission;
use App\Support\InventorySnapshot;
use App\Support\PosDiscount;
use App\Support\PosSettlement;
use App\Support\PosStockCheck;
use App\Support\PosVoucher;
use App\Support\ProductHpp;
use Illuminate\Support\Facades\Log;

use Illuminate\Contracts\Support\Renderable;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Modules\Crm\Entities\CustomerDeposito;
use Modules\Crm\Entities\CustomerTier;
use Modules\Crm\Entities\Deposito;
use Modules\Crm\Entities\SettingExp;
use Modules\Master\Entities\Branch;
use Modules\Master\Entities\Product;
use Modules\Master\Entities\UserBranch;
use Modules\Pos\Entities\OrderBook;
use Modules\Pos\Entities\Payment;
use Modules\Pos\Entities\PosDetailModel;
use Modules\Pos\Entities\PosModel;
use Modules\Pos\Entities\SettingNota;
use Modules\Transaction\Entities\Production;
use Modules\Transaction\Entities\ProductionDetail;
use Modules\Transaction\Entities\ProductionParcelDetail;
use Modules\Transaction\Entities\ProductStock;
use Modules\Transaction\Entities\ProductReceipt;
use Yajra\DataTables\Facades\DataTables;

class PosController extends Controller
{
    use \App\Traits\HasAccessControl;

    /**
     * Walk-in sales ("Pelanggan Umum") post customer_id 0, which has no customer row;
     * only a positive id must exist.
     */
    private function customerRule(): array
    {
        return [
            "nullable",
            "integer",
            "min:0",
            Rule::when(fn ($input) => (int) ($input->customer_id ?? 0) > 0, "exists:customer,id"),
        ];
    }

    /**
     * Display a listing of the resource.
     * @return Renderable
     */
    public function index()
    {
        if ($denied = $this->requireAccess('pos.index')) {
            return $denied;
        }

        $data['alpinejs'] = true;
        $userBranches     = UserBranch::getUserBranch();
        $data['branches'] = Branch::whereIn('id', $userBranches)->get();

        // Cek product_stock yang kosong pada branch yang dimiliki user
        $emptyStockProducts = NegativeStockWarning::forBranches($userBranches);

        $data['emptyStockData'] = $emptyStockProducts;

        return view('pos::pos.index2', $data);
    }

    /**
     * Show the form for creating a new resource.
     * @return Renderable
     */
    public function create()
    {
        if ($denied = $this->requireAccess('pos.create')) {
            return $denied;
        }

        $data['alpinejs'] = true;

        // Autosaved drafts that already hold items become "Pending" (status draft) so a new transaction starts blank.
        PosModel::where('created_by', Auth::id())
            ->where('status', 'temp')
            ->whereHas('details')
            ->update(['status' => 'draft']);

        // Cek apakah ada temp transaksi untuk user ini
        $draft = PosModel::with([
            'customer',
            'courier',
            'branch',
            'branch_proses',
        ])
            ->where('created_by', Auth::id())
            ->where('status', 'temp')
            // Only an empty draft is reused; those with items were just promoted to Pending above.
            ->whereDoesntHave('details')
            ->orderBy('id', 'desc')
            ->first();

        if ($draft) {
            $draft->load([
                'details',
                'details.parcel',
                'details.product',
                'details.product.unit',
                'details.product.productionParcelDetails' => function($q) use ($draft) {
                    $q->where('pos_id', $draft->id);
                },
                'details.product.productionParcelDetails.product',
                'details.product.productionParcelDetails.product.productBranches',
                'details.product.productionParcelDetails.product.get_stock',
            ]);
            $data['data']           = $draft;
            $data['detail']         = $draft->details;
            $data['invoice_number'] = $draft->invoice_number;
        } else {
            $draft = PosModel::reserveInvoiceNumber(function (string $invoiceNumber) {
                $draft = new PosModel();
                $draft->uuid = Str::uuid();
                $draft->invoice_number = $invoiceNumber;
                $draft->created_by = Auth::id();
                $draft->status = 'temp';
                $draft->date = date('Y-m-d');
                $draft->total = 0;
                $draft->save();

                return $draft;
            });

            $data['data']           = $draft;
            $data['detail']         = [];
            $data['invoice_number'] = $draft->invoice_number;
        }

        return view('pos::pos.create2', $data);
    }

    /**
     * The walk-in customer ("Pelanggan Umum") is sent by the form as id 0 or an empty value; it means "no customer",
     * which the nullable|exists rule only accepts as null.
     */
    private function normalizeWalkInCustomer(Request $request): void
    {
        if (in_array($request->input('customer_id'), [0, '0', '', null], true)) {
            $request->merge(['customer_id' => null]);
        }
    }

    /**
     * Show the specified resource.
     * @param int $id
     * @return Renderable
     */
    public function show($id)
    {
        if ($denied = $this->requireAccess('pos.show')) {
            return $denied;
        }

        $data['data']         = PosModel::with(['customer', 'paymentDetails'])->whereIn('branch_id', UserBranch::getUserBranch())->findOrFail($id);
        $data['detail']       = PosDetailModel::with('product.unit')->where('pos_id', $id)->get();
        $data['parcelDetail'] = ProductionParcelDetail::with('product.unit')->where('pos_id', $id)->get();
        $data['setting']      = SettingNota::where('branch_id', $data['data']->branch_id)->first() ?? SettingNota::first();
        // dd($data);
        return view('pos::pos.receipt', $data);
    }

    /**
     * Show the form for editing the specified resource.
     * @param int $id
     * @return Renderable
     */
    public function edit($id)
    {
        if ($denied = $this->requireAccess('pos.edit')) {
            return $denied;
        }

        $data['alpinejs']       = true;
        $data['data']           = PosModel::with('customer', 'customer.customerTier', 'courier', 'branch', 'branch_proses', 'user', 'productions', 'productions.productionDetails', 'productions.productionDetails.products', 'productions.productionDetails.products.get_stock')
            ->whereIn('branch_id', UserBranch::getUserBranch())->findOrFail($id);

        $isRecent = false;
        if ($data['data']->updated_at && $data['data']->updated_at->diffInMinutes(now()) <= 30) {
            $isRecent = true;
        }

        if ($data['data']->status === 'paid') {
            return redirect()->route('pos.index')->with('error', 'Transaksi yang sudah dibayar (paid) tidak dapat diedit.');
        }

        if ($data['data']->status === 'debt' && !$isRecent) {
            return redirect()->route('pos.index')->with('error', 'Tidak bisa diedit, buatlah transaksi baru.');
        }

        $data['detail'] = PosDetailModel::with([
            'product',
            'parcel',
            'product.unit',
            'product.productionParcelDetails' => function($q) use ($id) {
                $q->where('pos_id', $id);
            },
            'product.productionParcelDetails.product',
            'product.productionParcelDetails.product.get_stock',
            'product.productionParcelDetails.product.productBranches',
            'product.productReceipt',
            'product.productReceipt.ingredients',
            'product.productReceipt.ingredients.get_stock'
        ])->where('pos_id', $id)->get();
        $this->giveEachParcelLineItsOwnIngredients($data['detail']);
        $data['invoice_number'] = $data['data']->invoice_number;
        return view('pos::pos.create2', $data);
    }

    /**
     * Update the specified resource in storage.
     * @param Request $request
     * @param int $id
     * @return Renderable
     */
    public function update(Request $request, $id)
    {
        if ($denied = $this->requireAccess('pos.update')) {
            return $denied;
        }

        return response()->json(['success' => false, 'message' => 'Method not implemented.'], 501);
    }

    /**
     * Remove the specified resource from storage.
     * @param int $id
     * @return Renderable
     */
    public function destroy($id)
    {
        if (config('features.pos_trial_full_delete')) {
            return $this->destroyInTrial($id);
        }
        if ($denied = $this->requireAccess('pos.destroy')) {
            return $denied;
        }

        try {
            DB::beginTransaction();
            // Any account of the branch may delete a saved Pending sale; an autosave (temp) only its own account.
            $pos = PosModel::whereIn('branch_id', UserBranch::getUserBranch())
                ->where(fn ($query) => $query->whereIn('status', ['draft', 'pending'])
                    ->orWhere(fn ($own) => $own->where('status', 'temp')->where('created_by', Auth::id())))
                ->lockForUpdate()->findOrFail($id);
            if (Payment::where('pos_id', $id)->exists()) {
                throw ValidationException::withMessages(['transaction_id' => 'Transaksi yang memiliki pembayaran tidak dapat dihapus.']);
            }

            // Hapus production parcel details
            ProductionParcelDetail::where('pos_id', $id)->delete();

            // Hapus production details untuk productions yang terkait
            $productionIds = Production::where('pos_id', $id)->pluck('id');
            ProductionDetail::whereIn('production_id', $productionIds)->delete();

            // Hapus productions
            Production::where('pos_id', $id)->delete();

            // Hapus POS details, payments, dan transaksi utama
            PosDetailModel::where('pos_id', $id)->delete();
            Payment::where('pos_id', $id)->delete();
            $pos->delete();

            DB::commit();
            return response()->json([
                'success' => true,
                'message' => 'Data berhasil dihapus.',
            ]);
        } catch (\Exception $e) {
            DB::rollback();
            if ($e instanceof ValidationException
                || $e instanceof \Illuminate\Database\Eloquent\ModelNotFoundException) {
                throw $e;
            }
            return response()->json([
                'success' => false,
                'message' => 'Gagal menghapus data: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Trial mode only (features.pos_trial_full_delete): removes a sale in any status. The sale, its lines and its
     * payments are soft deleted, so stock, cash and reports stop counting them but the rows can still be restored.
     */
    private function destroyInTrial($id)
    {
        if ($denied = $this->requireAccess('pos.index')) {
            return $denied;
        }

        $branches = UserBranch::getUserBranch();
        $found = PosModel::whereIn('branch_id', $branches)->findOrFail($id);

        StockLock::during([$found->branch_id, $found->branch_process_id], fn () => DB::transaction(function () use ($id, $branches) {
            $pos = PosModel::whereIn('branch_id', $branches)->lockForUpdate()->findOrFail($id);
            Log::warning('POS trial delete', [
                'pos_id' => $pos->id, 'user_id' => Auth::id(), 'status' => $pos->status, 'total' => $pos->total,
                'payment_ids' => Payment::where('pos_id', $pos->id)->pluck('id')->all(),
            ]);

            // The deposit voucher this sale used goes back to the customer.
            if ($pos->deposito_id && $pos->voucher_qty > 0) {
                Deposito::whereKey($pos->deposito_id)->lockForUpdate()->first()?->increment('voucher_qty', $pos->voucher_qty);
            }

            $productions = Production::where('pos_id', $pos->id);
            $produced = (clone $productions)->pluck('product_id');
            ProductionParcelDetail::where('pos_id', $pos->id)->delete();
            ProductionDetail::whereIn('production_id', (clone $productions)->pluck('id'))->delete();
            $productions->delete();
            PosDetailModel::where('pos_id', $pos->id)->delete();
            Payment::where('pos_id', $pos->id)->delete();

            // Also marked canceled, for any query that looks at the status but not at deleted_at.
            $pos->status = 'canceled';
            $pos->save();
            $pos->delete();

            if ($produced->isNotEmpty()) {
                ProductHpp::syncCatalog($produced);
            }
        }));

        return response()->json(['success' => true, 'message' => 'Data berhasil dihapus.']);
    }

    public function savePayment(Request $request)
    {
        $this->normalizeWalkInCustomer($request);
        if ($denied = $this->requireAccess('pos.savePayment')) {
            return $denied;
        }

        if (! Schema::hasTable('pos_payment_submissions')) {
            return response()->json(['success' => false, 'message' => 'Pembayaran belum tersedia. Hubungi administrator untuk menyelesaikan pembaruan sistem.'], 503);
        }
        $request->merge([
            'idempotency_key' => $request->header('Idempotency-Key', $request->input('idempotency_key')),
            'payments'        => \App\Support\BlankPaymentAmount::asZero($request->input('payments')),
        ]);
        $data = $request->validate([
            'idempotency_key' => 'required|uuid',
            'date'           => 'required|date',
            'transaction_id' => 'required|exists:pos_transaction,id',
            // 'branch_id' => 'required|exists:branch,id',
            // 'account_id' => 'required|exists:account,id',
            // 'payment_id' => 'required|exists:payment_method,id',
            'payments'       => 'required|array|min:1',
            'payments.*.payment_id' => 'required|integer|exists:payment_method,id',
            'payments.*.amount' => ['required', 'regex:/^\d+(?:\.\d{3})*$/'],
            'total_payment'  => 'required|numeric|min:0',
            'customer_id'    => $this->customerRule(),
        ]);

        $paymentAmounts = collect($data['payments'])->map(fn ($item) => (float) str_replace('.', '', (string) $item['amount']));
        // Rp0 is a payment only when nothing is owed (a voucher covers the bill); that is checked below.
        if (($paymentAmounts->sum() > 0 && $paymentAmounts->contains(fn ($amount) => $amount <= 0))
            || abs($paymentAmounts->sum() - (float) $data['total_payment']) > 0.01) {
            throw ValidationException::withMessages(['payments' => 'Jumlah rincian pembayaran harus positif dan sama dengan total pembayaran.']);
        }

        $fingerprint = PaymentSubmission::fingerprint($data);
        // Read outside the transaction: the first plain read inside it must come after the lock,
        // or a payment made at the same moment stays invisible to this one.
        $branchIds = UserBranch::getUserBranch();

        // Held from before the transaction until it ends; see App\Support\StockLock.
        StockLock::lock(PosModel::whereKey($data['transaction_id'])->value('branch_id'));
        try {
            DB::beginTransaction();

            $posForVoucher = PosModel::whereKey($data['transaction_id'])
                ->whereIn('branch_id', $branchIds)
                ->lockForUpdate()->firstOrFail();
            // Check authorization before replay; a completed request stays replayable
            // even when the original attempt made the invoice fully paid.
            $replay = PaymentSubmission::replay((int) $posForVoucher->id, $data['idempotency_key'], (int) Auth::id(), $fingerprint);
            if ($replay !== null) {
                DB::commit();
                return response()->json($replay)->header('Idempotency-Replayed', 'true');
            }
            if (! in_array($posForVoucher->status, ['draft', 'temp', 'pending', 'debt'], true)) {
                throw ValidationException::withMessages(['transaction_id' => 'Transaksi ini tidak dapat dibayar lagi.']);
            }
            // Ongkir tanpa kurir = "Ambil di toko" dengan biaya kirim. Berlaku selama pemilih kurir masih tampil (belum dibayar).
            if (in_array($posForVoucher->status, ['draft', 'temp', 'pending'], true)
                && (float) $posForVoucher->ongkir > 0
                && empty($posForVoucher->courier_id)) {
                throw ValidationException::withMessages(['courier_id' => 'Kurir belum dipilih. Anda memasukkan biaya ongkir, tetapi tidak memilih kurir.']);
            }
            // A delivery (a courier is chosen, so not "Ambil di toko") cannot be paid without an address.
            if (in_array($posForVoucher->status, ['draft', 'temp', 'pending'], true)
                && ! empty($posForVoucher->courier_id)
                && in_array(trim((string) $posForVoucher->ongkir_address), ['', '-'], true)) {
                throw ValidationException::withMessages(['ongkir_address' => 'Alamat pengiriman wajib diisi sebelum membayar pesanan yang dikirim kurir.']);
            }
            if ($posForVoucher->customer_id && ! empty($data['customer_id']) && (int) $data['customer_id'] !== (int) $posForVoucher->customer_id) {
                throw ValidationException::withMessages(['customer_id' => 'Pelanggan tidak sesuai dengan transaksi.']);
            }

            $methods = DB::table('payment_method')->whereIn('id', collect($data['payments'])->pluck('payment_id'))
                ->pluck('name', 'id');
            $paymentNames   = collect($data['payments'])->map(fn ($item) => $methods[$item['payment_id']])->toArray();
            $paymentIds     = collect($data['payments'])->pluck('payment_id')->toArray();
            $paymentAmounts = $paymentAmounts->toArray();

            $existingPaid = (float) Payment::where('pos_id', $posForVoucher->id)->sum('total')
                - (float) Payment::where('pos_id', $posForVoucher->id)->sum('return');
            [$voucher, $deposito] = PosVoucher::for($posForVoucher, true);
            // Rounded like the payment page rounds it: notes saved earlier may still hold a fraction.
            $due = max(0, round((float) $posForVoucher->total - $voucher - $existingPaid));
            $amount = array_sum($paymentAmounts);
            if ($due <= 0 && $amount > 0) {
                throw ValidationException::withMessages(['payments' => 'Tidak ada sisa tagihan yang dapat dibayar. Isi pembayaran Rp0 untuk menyelesaikan transaksi.']);
            }
            // Rp0 with a balance still due is allowed: the note is kept as "Belum Bayar" (debt, nothing paid yet).
            $change = max(0, $amount - $due);
            if ($change > 0 && collect($paymentNames)->contains(fn ($name) => strtolower($name) !== 'cash')) {
                throw ValidationException::withMessages(['payments' => 'Kembalian hanya dapat diberikan untuk pembayaran tunai.']);
            }

            $payment = new Payment([
                'uuid'              => Str::uuid(),
                'date'              => $data['date'],
                'nota_number'       => date('YmdHis') . Str::random(4),
                'pos_id'            => $data['transaction_id'],
                'branch_id'         => $posForVoucher->branch_id,
                // 'branch_id' => $data['branch_id'],
                // 'account_id' => $data['account_id'],
                'payment_method'    => json_encode($paymentNames),
                'payment_method_id' => json_encode($paymentIds),
                'payment_amount'    => json_encode($paymentAmounts),
                'total'             => $amount,
                'created_by'        => Auth::id(),
            ]);
            // dd($payment);
            $payment->save();

            if (in_array($posForVoucher->status, PosSettlement::UNPAID, true)) {
                // An opname may have been finished between saving the susulan and paying it.
                if ($posForVoucher->backdated_input_at) {
                    PosBackdate::assertNotCounted($posForVoucher->created_at, $posForVoucher->branch_id, PosBackdate::productIds($posForVoucher->id));
                }
                PosStockCheck::assertAvailable($posForVoucher);
            }

            if ($deposito && $voucher > 0 && $deposito->voucher_qty > 0) {
                    $posForVoucher->voucher = $voucher;
                    $posForVoucher->voucher_qty = 1;
                    $posForVoucher->deposito_id = $deposito->id;
                    $deposito->decrement('voucher_qty');
            }

            $pos = $posForVoucher;
            $pos->paid = $existingPaid + $amount - $change;
            $payment->return = $change;
            $payment->remaining = max(0, round((float) $pos->total - (float) $pos->voucher - (float) $pos->paid));
            $payment->save();
            $status = $payment->remaining <= 0.01 ? 'paid' : 'debt';
            // $pos->ongkir_status = 'delivered';
            // First payment: the stock leaves now, so the HPP is frozen now. Before the new status is saved.
            if (in_array($pos->getOriginal('status'), PosSettlement::UNPAID, true)) {
                PosSettlement::settle($pos);
            }
            $pos->status = $status;
            $pos->save();

            if (in_array($status, ['paid', 'debt'])) {
                Production::where('pos_id', $pos->id)
                    ->where('status', 'draft')
                    ->update(['status' => 'complete']);
            }

            $response = [
                'success' => true,
                'message' => 'Transaksi berhasil disimpan',
                'payment' => $payment->toArray(),
                'pos' => $pos->toArray(),
            ];
            PaymentSubmission::remember((int) $pos->id, $data['idempotency_key'], (int) Auth::id(), $fingerprint, (int) $payment->id, $response);
            DB::commit();
            return response()->json($response);
        } catch (ValidationException $e) {
            DB::rollBack();
            throw $e;
        } catch (\Exception $e) {
            DB::rollback();
            if ($e instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface
                || $e instanceof \Illuminate\Database\Eloquent\ModelNotFoundException) {
                throw $e;
            }
            return response()->json([
                'success' => false,
                'message' => 'Gagal menyimpan transaksi',
                'error'   => $e->getMessage(),
            ], 500);
        } finally {
            StockLock::release();
        }
    }

    public function listPayment($id)
    {
        if ($denied = $this->requireAccess('pos.listPayment')) {
            return $denied;
        }

        PosModel::whereIn('branch_id', UserBranch::getUserBranch())->findOrFail($id);
        $payments = Payment::with('paymentMethod')->where('pos_id', $id)
            ->orderBy('date', 'asc')
            ->get();

        return response()->json($payments);
    }

    public function showReceipt($id)
    {
        if ($denied = $this->requireAccess('pos.receipt')) {
            return $denied;
        }

        $data['data']    = PosModel::with('customer')->whereIn('branch_id', UserBranch::getUserBranch())->findOrFail($id);
        $data['detail']  = PosDetailModel::with('product')->where('pos_id', $id)->get();
        $data['setting'] = SettingNota::where('branch_id', $data['data']->branch_id)->first() ?? SettingNota::first();
        // dd($data);
        return view('pos::pos.receipt2', $data);
    }

    public function saveTransaction(Request $request)
    {
        $this->normalizeWalkInCustomer($request);
        if ($denied = $this->requireAccess('pos.receipt')) {
            return $denied;
        }

        // dd($request->all());
        $data = $request->validate([
            // 'customer_id' => 'nullable|exists:customer,id',
            'customer_id'       => $this->customerRule(),
            'date'              => 'required|date',
            // Only sent for a transaksi susulan; see PosBackdate.
            'backdated_at'      => 'nullable|date_format:Y-m-d\TH:i',
            'invoice_number'    => 'nullable',
            'items'             => 'required|array',
            'items.*.id'        => 'nullable',
            'items.*.price'     => 'nullable|numeric|min:0|max:2000000000',
            'items.*.qty'       => 'nullable|numeric|min:0.01|max:1000000',
            'items.*.discount'  => 'nullable|numeric|min:0|max:2000000000',
            'items.*.total_input' => 'nullable|numeric|min:0|max:2000000000',
            'parcel'            => 'nullable|array',
            'parcel.*.qty'      => 'required|numeric|gt:0|max:1000000',
            // validate() drops keys without a rule, and the parcel block below reads these.
            'parcel.*.id'           => 'nullable',
            'parcel.*.budget'       => 'required',
            'parcel.*.fee'          => 'nullable',
            'parcel.*.kemasan'      => 'nullable|string',
            'parcel.*.kemasanId'    => 'nullable',
            'parcel.*.kemasanName'  => 'nullable|string',
            'parcel.*.kemasanPrice' => 'nullable',
            'parcel.*.hpp'          => 'nullable|numeric',
            'parcel.*.data'     => 'required|array|min:1',
            'parcel.*.data.*.price'     => 'nullable|numeric|min:0',
            'parcel.*.data.*.priceAwal' => 'nullable|numeric|min:0',
            'parcel.*.data.*.product' => 'required|integer|exists:products,id',
            'parcel.*.data.*.qty' => 'required|numeric|gt:0|max:1000000',
            'jus'               => 'nullable|array',
            'jus.*.productId'   => 'required|integer|exists:products,id',
            'jus.*.qty'         => 'required|numeric|gt:0|max:1000000',
            'jus.*.price'       => 'nullable|numeric|min:0|max:2000000000',
            'jus.*.discount'    => 'nullable|numeric|min:0',
            'jus.*.total_input' => 'nullable|numeric|min:0|max:2000000000',
            'jus.*.product_receipt_id' => 'nullable|array',
            'jus.*.product_receipt_id.*' => 'integer|exists:products,id',
            'jus.*.product_receipt_qty' => 'nullable|array',
            'jus.*.product_receipt_qty.*' => 'numeric|gt:0',
            'subtotal'          => 'required|numeric|min:0|max:9000000000',
            'discount'          => 'nullable|numeric|min:0|max:9000000000',
            'ongkir'            => 'required|numeric|min:0|max:2000000000',
            'discount_ongkir'   => 'required|numeric|min:0|max:2000000000',
            // Absent only from a page opened before the Rp / % buttons existed; see PosDiscount.
            'discount_type'        => 'nullable|in:percent,amount',
            'discount_ongkir_type' => 'nullable|in:percent,amount',
            'total'             => 'required|numeric|min:0|max:9000000000',
            'status'            => 'nullable|in:draft,temp,pending',
            'process_status'    => 'nullable|in:none,pending,done',
            'ongkir_date'       => 'nullable|date',
            'ongkir_time'       => 'nullable',
            'note'              => 'nullable',
            'courier_id'        => 'nullable',
            'courier_type'      => 'nullable',
            'ongkir_address'    => 'nullable',
            'kemasan_price'     => 'nullable|numeric|min:0',
            'branch_id'         => 'required|integer|exists:branch,id',
            'branch_process_id' => 'nullable|integer|exists:branch,id',
        ]);

        $allowedBranches = UserBranch::getUserBranch();
        if (! in_array((int) $data['branch_id'], array_map('intval', $allowedBranches), true)
            || (! empty($data['branch_process_id']) && ! in_array((int) $data['branch_process_id'], array_map('intval', $allowedBranches), true))) {
            abort(403, 'Cabang transaksi tidak diizinkan.');
        }

        $soldAt = PosBackdate::parse($data['backdated_at'] ?? null);
        if ($soldAt) {
            $data['date'] = $soldAt->toDateString();
        }

        // Harga khusus tetap mengikuti input kasir; angka header selalu berasal dari rincian.
        $calculatedSubtotal = collect($data['items'])->sum(fn ($item) => self::lineTotal($item));
        $globalDiscount = (float) ($data['discount'] ?? 0);
        $discountAmount = PosDiscount::amount($globalDiscount, $data['discount_type'] ?? null, $calculatedSubtotal);
        $shipping = (float) $data['ongkir'];
        $shippingDiscount = (float) $data['discount_ongkir'];
        $shippingDiscountAmount = PosDiscount::amount($shippingDiscount, $data['discount_ongkir_type'] ?? null, $shipping);
        if ($discountAmount > $calculatedSubtotal || $shippingDiscountAmount > $shipping
            || abs($calculatedSubtotal - (float) $data['subtotal']) > 0.01) {
            throw ValidationException::withMessages(['subtotal' => 'Rincian dan diskon transaksi tidak sesuai.']);
        }
        $data['subtotal'] = $calculatedSubtotal;
        // Whole rupiah: a percent discount can leave a fraction, which the cashier cannot pay.
        $data['total'] = round(max(0, $calculatedSubtotal - $discountAmount + $shipping - $shippingDiscountAmount));

        try {
            $userId     = Auth::id();
            $isTempSave = ($data['status'] ?? null) === 'temp';

            
            // Kumpulkan semua ID Produk untuk mengurutkan lockForUpdate (Mencegah Deadlock)
            $allProductIdsToLock = [];
            if (!empty($data['items'])) {
                foreach ($data['items'] as $item) {
                    if (isset($item['id']) && is_numeric($item['id'])) {
                        $allProductIdsToLock[] = $item['id'];
                    }
                }
            }
            if (!empty($data['parcel'])) {
                foreach ($data['parcel'] as $parcel) {
                    if (!empty($parcel['data'])) {
                        foreach ($parcel['data'] as $item) {
                            $allProductIdsToLock[] = $item['product'];
                        }
                    }
                    $kemasanId = $parcel['kemasanId'] ?? null;
                    if (empty($kemasanId) && !empty($parcel['kemasan'])) {
                        $kemasanProduct = Product::where('name', $parcel['kemasan'])->first();
                        $kemasanId = $kemasanProduct?->id;
                    }
                    if (!empty($kemasanId)) {
                        $allProductIdsToLock[] = $kemasanId;
                    }
                }
            }
            if (!empty($data['jus'])) {
                foreach ($data['jus'] as $jus) {
                    if (!empty($jus['productId'])) {
                        $allProductIdsToLock[] = $jus['productId'];
                    }
                    if (!empty($jus['product_receipt_id'])) {
                        foreach ($jus['product_receipt_id'] as $receiptProductId) {
                            $allProductIdsToLock[] = $receiptProductId;
                        }
                    }
                }
            }
            
            $allProductIdsToLock = array_unique($allProductIdsToLock);

            // Tambahkan parent_id ke lock untuk mencegah deadlock jika validasi stok mengenai parent product
            $parentIdsToLock = [];
            foreach ($allProductIdsToLock as $lockId) {
                $product = Product::find($lockId);
                if ($product) {
                    $parentId = $product->getParentId();
                    if ($parentId) {
                        $parentIdsToLock[] = $parentId;
                    }
                }
            }
            $allProductIdsToLock = array_unique(array_merge($allProductIdsToLock, $parentIdsToLock));
            sort($allProductIdsToLock);

            // A juice makes a production run, which needs a number nobody else is taking.
            $numbersProduction = ! empty($data['jus']);
            if ($numbersProduction) {
                DocumentNumber::lock('production');
            }

            DB::beginTransaction();

            // Kunci master produk secara berurutan agar antrean checkout terjaga dan bebas Deadlock
            foreach ($allProductIdsToLock as $lockId) {
                Product::where('id', $lockId)->lockForUpdate()->first();
            }

            // Stock of every locked product in one query (the view rebuilds the whole
            // ledger per call). Draft/temp/pending saves are not in the stock ledger,
            // so this snapshot stays valid for the rest of the request.
            $stockSnapshot = InventorySnapshot::stockAvailable($allProductIdsToLock, $data['branch_id']);
            $stockOf = function ($productId) use (&$stockSnapshot, $data): float {
                $productId = (int) $productId;
                if (! array_key_exists($productId, $stockSnapshot)) {
                    $stockSnapshot += InventorySnapshot::stockAvailable([$productId], $data['branch_id']);
                }

                return $stockSnapshot[$productId];
            };

            $requiredStocks = [];

            $addRequiredStock = function($productId, $qty) use (&$requiredStocks) {
                if (!$productId) return;
                $product = Product::find($productId);
                $stockProductId = $productId;
                if ($product) {
                    $parentId = $product->getParentId();
                    $stockProductId = $parentId ?? $product->id;
                }
                if (!isset($requiredStocks[$stockProductId])) {
                    $requiredStocks[$stockProductId] = 0;
                }
                $requiredStocks[$stockProductId] += (float)$qty;
            };

            // Kumpulkan kebutuhan stok buah
            if (isset($data['items'])) {
                foreach ($data['items'] as $item) {
                    if (isset($item['id']) && is_numeric($item['id'])) {
                        $addRequiredStock($item['id'], $item['qty'] ?? 0);
                    }
                }
            }

            // Kumpulkan kebutuhan stok untuk parcel
            if (isset($data['parcel'])) {
                foreach ($data['parcel'] as $parcel) {
                    foreach ($parcel['data'] as $item) {
                        $requiredQty = ((float)($item['qty'] ?? 0)) * ((float)($parcel['qty'] ?? 0));
                        $addRequiredStock($item['product'], $requiredQty);
                    }

                    // Kumpulkan kebutuhan stok kemasan
                    $kemasanId = $parcel['kemasanId'] ?? null;
                    if (empty($kemasanId) && !empty($parcel['kemasan'])) {
                        $kemasanProduct = Product::where('name', $parcel['kemasan'])->first();
                        $kemasanId = $kemasanProduct?->id;
                    }
                    if (!empty($kemasanId)) {
                        $addRequiredStock($kemasanId, $parcel['qty'] ?? 0);
                    }
                }
            }

            // Kumpulkan kebutuhan stok bahan baku jus
            $remainingStockJusValidation = [];
            if (isset($data['jus'])) {
                foreach ($data['jus'] as $jus) {
                    $productId = $jus['productId'] ?? null;
                    if (!$productId) continue;

                    if (!isset($remainingStockJusValidation[$productId])) {
                        $remainingStockJusValidation[$productId] = $stockOf($productId);
                    }

                    $currentStock = $remainingStockJusValidation[$productId];
                    $jusQty = (float)($jus['qty'] ?? 0);

                    if ($currentStock <= 0) {
                        $productionQty = $jusQty;
                        $consumeStockQty = 0;
                    } elseif ($currentStock < $jusQty) {
                        $productionQty = $jusQty - $currentStock;
                        $consumeStockQty = $currentStock;
                    } else {
                        $productionQty = 0;
                        $consumeStockQty = $jusQty;
                    }

                    $remainingStockJusValidation[$productId] -= $consumeStockQty;

                    if ($consumeStockQty > 0) {
                        $addRequiredStock($productId, $consumeStockQty);
                    }

                    if ($productionQty > 0 && isset($jus['product_receipt_id']) && is_array($jus['product_receipt_id'])) {
                        foreach ($jus['product_receipt_id'] as $key => $receiptProductId) {
                            $receiptQty  = (float)($jus['product_receipt_qty'][$key] ?? 0);
                            $requiredQty = $receiptQty * $productionQty;
                            $addRequiredStock($receiptProductId, $requiredQty);
                        }
                    }
                }
            }

            // Jasa tidak punya batas stok.
            $requiredStocks = array_diff_key($requiredStocks, array_flip(Product::serviceIds(array_keys($requiredStocks))));

            // Validasi stok akumulatif dari semua sumber
            foreach ($requiredStocks as $stockProductId => $requiredQty) {
                $currentStock = $stockOf($stockProductId);

                if (PosStockCheck::isShort($currentStock, $requiredQty)) {
                    $product     = Product::find($stockProductId);
                    $productName = $product ? $product->name : 'Produk #' . $stockProductId;
                    throw new \Exception("Stok \"{$productName}\" tidak mencukupi. Stok tersedia: {$currentStock}, dibutuhkan: {$requiredQty}");
                }
            }
            
            if ($soldAt) {
                PosBackdate::assertNotCounted($soldAt, $data['branch_id'], array_merge(array_keys($requiredStocks), collect($allProductIdsToLock)->all()));
            }

            $invoiceNumber = $data['invoice_number'] ?? null;
            $pos           = null;
            $posId         = null;

            if (! empty($invoiceNumber)) {
                $pos = PosModel::where('invoice_number', $invoiceNumber)
                    ->lockForUpdate()
                    ->first();
            }

            if ($pos) {
                // A saved Pending sale may be finished by any account of its branch; an autosave in progress
                // (temp) stays with the account that is typing it.
                if (($pos->status === 'temp' && (int) $pos->created_by !== (int) $userId)
                    || ($pos->branch_id !== null && (int) $pos->branch_id !== (int) $data['branch_id'])
                    || ($pos->branch_id !== null && ! in_array((int) $pos->branch_id, array_map('intval', $allowedBranches), true))) {
                    abort(403, 'Transaksi ini tidak dapat diubah.');
                }
                $isRecent = false;
                if ($pos->updated_at && $pos->updated_at->diffInMinutes(now()) <= 30) {
                    $isRecent = true;
                }

                if (! in_array($pos->status, ['temp', 'draft', 'pending'], true)
                    || Payment::where('pos_id', $pos->id)->exists()) {
                    throw ValidationException::withMessages(['invoice_number' => 'Transaksi yang sudah dibayar tidak dapat diubah.']);
                }

                $this->clearExistingPosRelations($pos->id);
                $posId          = $pos->id ?? null;
                $originalStatus = $pos->status;

            } else {
                // The form's draft is gone; never give a new sale the number of
                // another (also deleted) note. ORD numbers follow their order book.
                if (! empty($invoiceNumber) && str_starts_with($invoiceNumber, 'INV')
                    && PosModel::invoiceNumberTaken($invoiceNumber)) {
                    throw ValidationException::withMessages(['invoice_number' => 'Nomor nota sudah dipakai transaksi lain. Muat ulang halaman untuk mendapat nomor baru.']);
                }

                $pos            = new PosModel();
                $pos->uuid      = Str::uuid();
                $pos->created_by = $userId;
                $originalStatus = null;
            }

            $statusToSave = $data['status'] ?? 'draft';
            if ($pos->exists && $originalStatus && $originalStatus !== 'temp' && $statusToSave === 'temp') {
                $statusToSave = $originalStatus;
            }

            $pos->fill([
                'customer_id'       => $data['customer_id'],
                'date'              => $data['date'],
                'invoice_number'    => $invoiceNumber,
                'subtotal'          => $data['subtotal'],
                'total'             => $data['total'],
                'discount'          => $data['discount'],
                'discount_type'     => $data['discount_type'] ?? null,
                'ongkir'            => $data['ongkir'],
                'ongkir_discount'   => $data['discount_ongkir'] ?? 0,
                'ongkir_discount_type' => $data['discount_ongkir_type'] ?? null,
                'ongkir_date'       => $data['ongkir_date'] ?? null,
                'ongkir_time'       => $data['ongkir_time'] ?? null,
                'status'            => $statusToSave,
                'process_status'    => $data['process_status'] ?? 'none',
                'process_date'      => date('Y-m-d H:i:s'),
                'note'              => $data['note'] ?? null,
                'courier_id'        => $data['courier_id'] ?? null,
                'courier_type'      => $data['courier_type'] ?? null,
                'ongkir_address'    => $data['ongkir_address'] ?? null,
                'branch_id'         => $data['branch_id'] ?? null,
                'branch_process_id' => $data['branch_process_id'] ?? null,
            ]);
            if ($pos->delivery_address_snapshot && $pos->isDirty(['customer_id', 'ongkir_address'])) {
                $pos->delivery_address_snapshot = null;
            }
            // A susulan sits in the stock ledger, lists and nota at the time it happened; the input time is kept apart.
            $pos->created_at = $soldAt ?? now();
            $pos->backdated_input_at = $soldAt ? ($pos->backdated_input_at ?? now()) : null;
            $pos->updated_by = $userId;
            $pos->save();
            $this->deleteDuplicatePosDrafts($userId, $invoiceNumber, $pos->id);

            // Simpan item transaksi
            $transaksiId = $pos->id;
            $settingExp  = SettingExp::first();

            $globalDiscountNominal = PosDiscount::amount($data['discount'] ?? 0, $data['discount_type'] ?? null, $data['subtotal']);

            // HPP of every involved product in one query. Once this request writes rows
            // into a product's HPP history, that product is read again so results stay
            // identical.
            $hppSnapshot    = InventorySnapshot::latestHpp($allProductIdsToLock);
            $hppTouched     = [];
            $hppDirectOnly  = false;
            $hppIsStale     = function (int $productId) use (&$hppSnapshot, &$hppTouched, &$hppDirectOnly): bool {
                return $hppDirectOnly || isset($hppTouched[$productId]) || ! array_key_exists($productId, $hppSnapshot);
            };
            $hppOf = function (int $productId) use (&$hppSnapshot, $hppIsStale) {
                if ($hppIsStale($productId)) {
                    return InventorySnapshot::latestHpp([$productId])[$productId] ?? null;
                }

                return $hppSnapshot[$productId];
            };

            // Parcel and juice rows are stored from their own lists; their money comes from the matching cart row.
            $cartRows = collect($data['items'])->filter(fn ($row) => isset($row['id']) && ! is_numeric($row['id']))->keyBy('id');

            foreach ($data['items'] as $item) {
                if (is_numeric($item['id'])) {
                    $itemTotal   = self::lineTotal($item);
                    $prosentase  = $data['subtotal'] > 0 ? ($itemTotal / $data['subtotal']) : 0;
                    $posDiscount = $prosentase * $globalDiscountNominal;
                    $product     = Product::find($item['id']);

                    // Ambil parent/child dari product yang dipilih
                    $childProducts = $product->childProducts()->get();
                    $parentId      = $product->getParentId();

                    // Jika product memiliki parent, gunakan parent_id untuk HPP, jika tidak gunakan product itu sendiri
                    $hppProductId = $parentId ?? $product->id;
                    $productHpp   = $hppOf($hppProductId);
                    // A service has no cost, whatever its ledger once held.
                    $hppValue     = $product->is_service ? 0.0 : (float) ($productHpp->hpp_berjalan ?? 0);

                    $posDetail = PosDetailModel::create([
                        'pos_id'               => $transaksiId,
                        'product_id'           => $item['id'],
                        'price'                => $item['price'],
                        'quantity'             => $item['qty'],
                        'discount'             => $item['discount'] ?? 0,
                        'diskon_global'        => $posDiscount,
                        'subtotal'             => $itemTotal,
                        'price_after_discount' => $item['price'] - $posDiscount,
                        'exp'                  => $item['price'] - $hppValue,
                        'exp_value'            => ($item['price'] - $hppValue) * $settingExp->value_exp,
                        'created_at'           => now(),
                        'updated_at'           => now(),
                        'type'                 => 'product',
                        'created_by'           => $userId,
                    ]);
                    $hppTouched[$hppProductId] = true;

                    // Stock was validated above, so the whole qty goes out at the moving HPP.
                    $posDetail->update([
                        'hpp'           => $hppValue,
                        'debt_quantity' => 0,
                        'subtotal_hpp'  => $hppValue * (float) $posDetail->quantity,
                    ]);
                }
            }

            $serviceIds = array_flip(Product::serviceIds());
            $movingHpp = static function (int $productId) use (&$hppSnapshot, $hppIsStale, $serviceIds): float {
                if (isset($serviceIds[$productId])) {
                    return 0.0;
                }
                $current = $hppIsStale($productId)
                    ? (InventorySnapshot::latestHpp([$productId])[$productId] ?? null)?->hpp_berjalan
                    : $hppSnapshot[$productId]?->hpp_berjalan;
                return (float) ($current ?? Product::whereKey($productId)->value('hpp') ?? 0);
            };

            if (isset($data['parcel'])) {
                foreach ($data['parcel'] as $key => $value) {
                    $parcel         = $value;
                    $kemasanProduct = null;
                    if (! empty($parcel['kemasan'])) {
                        $kemasanProduct = Product::where('name', $parcel['kemasan'])->first();
                    }
                    $parcelHpp = collect($value['data'])->sum(function ($item) use ($movingHpp) {
                        return (float) $item['qty'] * $movingHpp((int) $item['product']);
                    });
                    $kemasanId = (int) ($parcel['kemasanId'] ?? $kemasanProduct->id ?? 0);
                    if ($kemasanId) {
                        $parcelHpp += $movingHpp($kemasanId);
                    }
                    // The default packaging means "no packaging": leave it out of the name, as the till's cart does.
                    $namedPackaging     = $kemasanId && Product::whereKey($kemasanId)->value('is_default') ? '' : ($parcel['kemasan'] ?? '');
                    $productNameBase    = 'Parcel ' . ($namedPackaging !== '' ? $namedPackaging . '-' : '')
                        . formatRibuanToK(preg_replace('/[^0-9]/', '', $parcel['budget']));
                    $productPrice       = preg_replace('/[^0-9]/', '', $parcel['budget']);
                    
                    // Reusable Parcel Product (Anti-Bloat)
                    $product = Product::firstOrCreate(
                        ['name' => $productNameBase, 'tipe' => 'parcel'],
                        [
                            'description'  => $productNameBase,
                            'price'        => $productPrice,
                            'product_unit' => 3,
                            'status'       => 'no-receipt',
                            'hpp'          => $parcelHpp,
                            'fee'          => preg_replace('/[^0-9]/', '', $parcel['fee']),
                            'created_by'   => $userId,
                        ]
                    );

                    // The cart row of this parcel carries the same id; without one, budget x sets.
                    $parcelSubtotal = isset($parcel['id'], $cartRows[$parcel['id']])
                        ? self::lineTotal($cartRows[$parcel['id']])
                        : (float) $productPrice * (float) $parcel['qty'];
                    $parcelProrate  = $data['subtotal'] > 0 ? ($parcelSubtotal / $data['subtotal']) : 0;
                    $parcelDiscount = $parcelProrate * $globalDiscountNominal;

                    $parcelLineId = PosDetailModel::insertGetId([
                        'pos_id'        => $transaksiId,
                        'parcel_id'     => ! empty($parcel['kemasanId']) ? $parcel['kemasanId'] : ($kemasanProduct->id ?? null),
                        'product_id'    => $product->id,
                        'price'         => $product->price,
                        'quantity'      => $parcel['qty'],
                        'discount'      => 0,
                        'diskon_global' => $parcelDiscount,
                        'subtotal'      => $parcelSubtotal,
                        'kemasan_price' => isset($parcel['kemasanPrice']) ? preg_replace('/[^0-9]/', '', $parcel['kemasanPrice']) : ($kemasanProduct->price ?? 0),
                        'hpp'           => $parcelHpp,
                        'subtotal_hpp'  => $parcelHpp * (float) $parcel['qty'],
                        'exp'           => $product->price - $parcelHpp,
                        'exp_value'     => ($product->price - $parcelHpp) * $settingExp->value_exp,
                        'created_at'    => now(),
                        'updated_at'    => now(),
                        'type'          => 'parcel',
                        'created_by'    => $userId,
                    ]);
                    $hppTouched[$product->id] = true;
                    if ($parcelParentId = $product->getParentId()) {
                        $hppTouched[$parcelParentId] = true;
                    }
                    foreach ($value['data'] as $item) {
                        $parcelQtyPerSet = (float) ($item['qty'] ?? 0);
                        $parcelLinePrice = (float) ($item['price'] ?? 0);
                        $parcelBasePrice = (float) ($item['priceAwal'] ?? 0);

                        if ($parcelBasePrice <= 0 && $parcelQtyPerSet > 0) {
                            $parcelBasePrice = $parcelLinePrice / $parcelQtyPerSet;
                        }

                        ProductionParcelDetail::insert([
                            'production_id' => $product->id,
                            'pos_id'        => $transaksiId,
                            'pos_detail_id' => $parcelLineId,
                            'product_id'    => $item['product'],
                            'kemasan_id'    => $parcel['kemasanId'] ?? null,
                            'quantity'      => $parcelQtyPerSet * $value['qty'],
                            'quantity_kemasan'  => $parcel['qty'],
                            'price'         => $parcelLinePrice,
                            'price_awal'    => $parcelBasePrice,
                        ]);
                    }
                }
            }

            // Juice lines write production rows that change HPP history as they go;
            // keep reading HPP directly from here on.
            $hppDirectOnly = true;

            if (!empty($data['jus'])) {
                $remainingStockJus = [];
                foreach ($data['jus'] as $index => $value) {
                    $productId = $value['productId'];
                    if (!isset($remainingStockJus[$productId])) {
                        $remainingStockJus[$productId] = $stockOf($productId);
                    }

                    $currentStock = $remainingStockJus[$productId];
                    $qtyToProcess = (float)$value['qty'];

                    // Tentukan qty produksi berdasarkan ketersediaan stok
                    if ($currentStock <= 0) {
                        $productionQty = $qtyToProcess;
                        $consumeStockQty = 0;
                    } elseif ($currentStock < $qtyToProcess) {
                        $productionQty = $qtyToProcess - $currentStock;
                        $consumeStockQty = $currentStock;
                    } else {
                        $productionQty = 0;
                        $consumeStockQty = $qtyToProcess;
                    }

                    // Update remaining stock
                    $remainingStockJus[$productId] -= $consumeStockQty;

                    // HPP per unit of the juice made now: recipe ingredients at their
                    // moving HPP + the juice product's service fee (products.fee).
                    $recipeHpp      = 0;
                    $jusServiceCost = 0;
                    if ($productionQty > 0) {
                        if (empty($value['product_receipt_id'])) {
                            throw ValidationException::withMessages(['jus' => 'Resep jus diperlukan ketika stok produk jadi tidak mencukupi.']);
                        }
                        foreach ($value['product_receipt_id'] as $receiptKey => $receiptProductId) {
                            $recipeHpp += (float) ($value['product_receipt_qty'][$receiptKey] ?? 0)
                                * $movingHpp((int) $receiptProductId);
                        }
                        $jusServiceCost = (float) (Product::whereKey($value['productId'])->value('fee') ?? 0);
                        $recipeHpp += $jusServiceCost;
                    }
                    $jusHpp = $qtyToProcess > 0
                        ? (($consumeStockQty * $movingHpp((int) $productId)) + ($productionQty * $recipeHpp)) / $qtyToProcess
                        : 0;

                    if ($productionQty > 0) {
                        $production = new Production([
                            'production_number' => Production::getOrderNumber(),
                            'product_id'        => $value['productId'],
                            'production_date'   => $soldAt ?? now(),
                            'status'            => $statusToSave === 'paid' || $statusToSave === 'debt' ? 'complete' : 'draft',
                            'created_by'        => Auth::user()->id_user,
                            'quantity'          => $productionQty,
                            // Frozen now: ingredients' moving HPP + service fee, per unit.
                            'service_cost'      => $jusServiceCost,
                            'hpp_per_unit'      => $recipeHpp,
                            'staff_id'          => Auth::user()->id_user,
                            'pos_id'            => $transaksiId,
                            'branch_id'         => $data['branch_id'] ?? null,
                        ]);
                        if ($soldAt) {
                            // The juice is made just before it is sold.
                            $production->created_at = $soldAt->copy()->subSecond();
                        }
                        $production->save();
                        if (isset($value['product_receipt_id'])) {
                            foreach ($value['product_receipt_id'] as $receiptKey => $productReceiptId) {
                                $productionDetail = new ProductionDetail([
                                    'production_id' => $production->id,
                                    'product_id'    => $productReceiptId,
                                    'quantity'      => $value['product_receipt_qty'][$receiptKey] * $productionQty,
                                ]);
                                $productionDetail->save();
                            }
                        }
                    }

                    $jusSubtotal = isset($value['id'], $cartRows[$value['id']])
                        ? self::lineTotal($cartRows[$value['id']])
                        : self::lineTotal($value);
                    $jusProrate  = $data['subtotal'] > 0 ? ($jusSubtotal / $data['subtotal']) : 0;
                    $jusDiscount = $jusProrate * $globalDiscountNominal;

                    PosDetailModel::insert([
                        'pos_id'     => $transaksiId,
                        'product_id' => $value['productId'],
                        'price'      => $value['price'],
                        'quantity'   => $value['qty'],
                        'discount'   => $value['discount'],
                        'diskon_global' => $jusDiscount,
                        'subtotal'   => $jusSubtotal,
                        'hpp'        => $jusHpp,
                        'exp'        => $value['price'] - $jusHpp,
                        'exp_value'  => ($value['price'] - $jusHpp) * $settingExp->value_exp,
                        'created_at' => now(),
                        'updated_at' => now(),
                        'type'       => 'jus',
                        'created_by' => $userId,
                    ]);
                }
            }

            if (! $isTempSave && preg_match('/ORD\d+/i', $data['invoice_number'])) {
                $orderBook = OrderBook::where('invoice_number', $data['invoice_number'])->first();
                if ($orderBook) {
                    $orderBook->status = 'done';
                    $orderBook->save();
                }
            }

            // Pastikan pos.created_at lebih baru dari production.created_at agar secara alami tampil di atas saat diurutkan DESC
            $latestProduction = Production::where('pos_id', $transaksiId)->orderBy('created_at', 'desc')->first();
            if ($latestProduction) {
                $pos->created_at = \Carbon\Carbon::parse($latestProduction->created_at)->addSeconds(1);
                $pos->save();
            }

            $storedSubtotal = (float) PosDetailModel::where('pos_id', $transaksiId)->sum('subtotal');
            if (! $isTempSave && abs($storedSubtotal - (float) $data['subtotal']) > 1) {
                throw ValidationException::withMessages(['subtotal' => 'Jumlah baris barang tidak sama dengan subtotal nota. Periksa keranjang lalu simpan lagi.']);
            }

            DB::commit();

            return response()->json([
                'success'        => true,
                'message'        => 'Transaksi berhasil disimpan',
                'transaksi_id'   => $transaksiId,
                'invoice_number' => $pos->invoice_number,
            ]);
        } catch (\Throwable $e) {
            report($e);
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], $e instanceof ValidationException ? 422 : 500);
        } finally {
            if ($numbersProduction ?? false) {
                DocumentNumber::unlock('production');
            }
        }
    }

    /**
     * What one cart row is worth. The form computes the same way: a missing or zero total_input (a parcel is added
     * with 0) falls back to price x qty - discount.
     */
    private static function lineTotal(array $row): float
    {
        $totalInput = (float) ($row['total_input'] ?? 0);

        return $totalInput > 0
            ? $totalInput
            : ((float) ($row['price'] ?? 0) * (float) ($row['qty'] ?? 0)) - (float) ($row['discount'] ?? 0);
    }

    /**
     * Parcels of one budget share one product, and the ingredients are loaded through the product. Rows saved before
     * they carried their line cannot be split: the first such line gets them all and the others none, so saving is
     * refused until the cashier re-enters them, instead of taking the stock twice.
     */
    private function giveEachParcelLineItsOwnIngredients($lines): void
    {
        $seen = [];
        foreach ($lines as $line) {
            if ($line->type !== 'parcel' || ! $line->product) {
                continue;
            }
            $rows = $line->product->productionParcelDetails;
            $own = $rows->where('pos_detail_id', $line->id);
            if ($own->isEmpty()) {
                $own = isset($seen[$line->product_id]) ? $rows->take(0) : $rows->whereNull('pos_detail_id');
            }
            $seen[$line->product_id] = true;
            // Lines share the loaded product, so each needs its own copy before its rows are replaced.
            $line->setRelation('product', (clone $line->product)->setRelation('productionParcelDetails', $own->values()));
        }
    }

    private function clearExistingPosRelations(int $posId): void
    {
        ProductionParcelDetail::where('pos_id', $posId)->delete();
        PosDetailModel::where('pos_id', $posId)->forceDelete();

        $productionIds = Production::where('pos_id', $posId)->pluck('id');
        if ($productionIds->isNotEmpty()) {
            ProductionDetail::whereIn('production_id', $productionIds)->delete();
            Production::whereIn('id', $productionIds)->delete();
        }
    }

    private function deleteDuplicatePosDrafts(int $userId, ?string $invoiceNumber, int $keepPosId): void
    {
        if (empty($invoiceNumber)) {
            return;
        }

        $duplicates = PosModel::where('invoice_number', $invoiceNumber)
            ->where('id', '!=', $keepPosId)
            ->where('created_by', $userId)
            ->where('status', 'temp')
            ->get();

        foreach ($duplicates as $duplicate) {
            if (Payment::where('pos_id', $duplicate->id)->exists()) {
                continue;
            }
            $this->clearExistingPosRelations($duplicate->id);
            $duplicate->forceDelete();
        }
    }

    /**
     * Pembayaran: the courier can still be changed while the transaction is unpaid (same fields saveTransaction writes).
     */
    public function updateCourier(Request $request, $id)
    {
        if ($denied = $this->requireAccess('pos.payment')) {
            return $denied;
        }

        $data = $request->validate([
            'courier_id'   => 'nullable|integer|exists:kurir,id',
            'courier_type' => 'nullable|in:internal,external',
        ]);

        $pos = PosModel::whereIn('branch_id', UserBranch::getUserBranch())->findOrFail($id);
        if ($pos->status === 'paid') {
            return response()->json(['success' => false, 'message' => 'Transaksi yang sudah dibayar tidak dapat diubah.'], 422);
        }

        $pos->update([
            'courier_id'   => $data['courier_id'] ?? null,
            'courier_type' => empty($data['courier_id']) ? null : ($data['courier_type'] ?? null),
        ]);

        return response()->json(['success' => true]);
    }

    /** Delivery date and time edited on the payment page. */
    public function updateSchedule(Request $request, $id)
    {
        if ($denied = $this->requireAccess('pos.payment')) {
            return $denied;
        }

        $data = $request->validate([
            'ongkir_date' => 'nullable|required_with:ongkir_time|date_format:Y-m-d|after_or_equal:2000-01-01',
            'ongkir_time' => 'nullable|date_format:H:i',
        ]);

        $pos = PosModel::whereIn('branch_id', UserBranch::getUserBranch())->findOrFail($id);
        // The status is part of the write, so a payment made at the same moment cannot be followed by an edit.
        $editable = PosModel::whereKey($pos->id)->whereIn('status', ['temp', 'draft', 'pending']);
        if (! (clone $editable)->exists()) {
            return response()->json(['success' => false, 'message' => 'Transaksi ini tidak dapat diubah lagi.'], 422);
        }

        $editable->update([
            'ongkir_date' => $data['ongkir_date'] ?? null,
            'ongkir_time' => $data['ongkir_time'] ?? null,
        ]);

        return response()->json(['success' => true]);
    }

    /**
     * Diskon Nota and Ongkos Kirim edited on the payment page. Same rules as saveTransaction (see PosDiscount);
     * the header total and each line's share of the discount follow.
     */
    public function updateTotals(Request $request, $id)
    {
        if ($denied = $this->requireAccess('pos.payment')) {
            return $denied;
        }

        $data = $request->validate([
            'discount' => 'nullable|numeric|min:0',
            'discount_type' => 'nullable|in:percent,amount',
            'ongkir'   => 'nullable|numeric|min:0',
        ]);

        $editable = fn (PosModel $sale) => in_array($sale->status, PosSettlement::UNPAID, true) || PosDiscount::isUntouchedDebt($sale);

        $pos = PosModel::whereIn('branch_id', UserBranch::getUserBranch())->findOrFail($id);
        if (! $editable($pos)) {
            return response()->json(['success' => false, 'message' => 'Transaksi ini tidak dapat diubah lagi.'], 422);
        }

        return DB::transaction(function () use ($data, $pos, $editable) {
            // Asked again behind a lock: a payment made at the same moment must not have its total rewritten.
            $pos = PosModel::whereKey($pos->id)->lockForUpdate()->firstOrFail();
            if (! $editable($pos)) {
                return response()->json(['success' => false, 'message' => 'Transaksi ini tidak dapat diubah lagi.'], 422);
            }
            $isDebt = $pos->status === 'debt';

            $details       = PosDetailModel::where('pos_id', $pos->id)->lockForUpdate()->get();
            $itemsSubtotal = (float) $details->sum('subtotal');

            $discountInput  = (float) ($data['discount'] ?? 0);
            // A page opened before the update sends no unit; the stored one then no longer describes its number.
            $discountType   = $data['discount_type'] ?? null;
            $discountAmount = PosDiscount::amount($discountInput, $discountType, $itemsSubtotal);
            // On a debt only Diskon Nota may change; the shipping stays as it was recorded.
            $ongkir         = $isDebt ? (float) $pos->ongkir : (float) ($data['ongkir'] ?? 0);
            $shipDiscInput  = (float) ($pos->ongkir_discount ?? 0);
            $shipDiscAmount = PosDiscount::amount($shipDiscInput, $pos->ongkir_discount_type, $ongkir);

            // A recorded debt is recalculated only when its total is what its lines and discounts give.
            $storedDiscount = PosDiscount::amount($pos->discount, $pos->discount_type, $itemsSubtotal);
            if ($isDebt && abs(max(0, $itemsSubtotal - $storedDiscount + $ongkir - $shipDiscAmount) - (float) $pos->total) > 1) {
                return response()->json(['success' => false, 'message' => 'Total nota ini tidak cocok dengan rincian itemnya, jadi diskonnya tidak bisa diubah.'], 422);
            }

            if ($discountAmount > $itemsSubtotal) {
                return response()->json(['success' => false, 'message' => 'Diskon nota tidak boleh melebihi subtotal item.'], 422);
            }
            if ($shipDiscAmount > $ongkir) {
                return response()->json(['success' => false, 'message' => 'Ongkos kirim tidak boleh lebih kecil dari diskon ongkirnya.'], 422);
            }

            $total = round(max(0, $itemsSubtotal - $discountAmount + $ongkir - $shipDiscAmount));

            foreach ($details as $detail) {
                $share = $itemsSubtotal > 0 ? ((float) $detail->subtotal / $itemsSubtotal) * $discountAmount : 0;
                $update = ['diskon_global' => $share];
                if ($detail->type === 'product') {
                    $update['price_after_discount'] = (float) $detail->price - $share;
                }
                $detail->update($update);
            }

            if ($isDebt) {
                // A receivable changes after it was recorded: keep who did it and from what.
                Log::warning('POS discount changed on an unpaid debt', [
                    'pos_id' => $pos->id, 'user_id' => Auth::id(),
                    'total' => [(float) $pos->total, $total], 'discount' => [(float) $pos->discount, $discountInput],
                ]);
            }

            $pos->update([
                'discount' => $discountInput,
                'discount_type' => $discountType,
                'ongkir'   => $ongkir,
                'total'    => $total,
            ]);

            return response()->json(['success' => true, 'total' => $total]);
        });
    }

    public function payment($id)
    {
        if ($denied = $this->requireAccess('pos.payment')) {
            return $denied;
        }

        $data['alpinejs'] = true;
        $data['data']     = PosModel::with('customer')->whereIn('branch_id', UserBranch::getUserBranch())->findOrFail($id);

        if ($data['data']->status === 'paid') {
            return redirect()->route('pos.index')->with('error', 'Transaksi yang sudah dibayar (paid) tidak dapat diakses untuk pembayaran lagi.');
        }

        $data['detail']   = PosDetailModel::with('product')->where('pos_id', $id)->get();
        $data['tier']     = CustomerTier::where('customer_id', $data['data']->customer_id)->first();
        $data['deposito'] = CustomerDeposito::where('customer_id', $data['data']->customer_id)->where('quantity', '>', 0)->first();
        [$data['voucherValue'], $data['voucherDeposit']] = PosVoucher::for($data['data']);
        // dd($data);
        return view('pos::pos.payment', $data);
    }

    public function printPayment($id)
    {
        if ($denied = $this->requireAccess('pos.printPayment')) {
            return $denied;
        }

        // $data['data'] = PosModel::with('customer', 'user')->findOrFail($id);
        $data['listPayment'] = Payment::with('paymentMethod', 'pos')->where('pos_id', $id)->get();
        $pos = PosModel::whereIn('branch_id', UserBranch::getUserBranch())->findOrFail($id);
        $data['setting']     = SettingNota::where('branch_id', $pos->branch_id)->first() ?? SettingNota::first();
        $data['detail']      = PosDetailModel::with('product')->where('pos_id', $id)->get();
        return view('pos::pos.print-list-payment', $data);
    }

    public function printDraftPayment($id)
    {
        if ($denied = $this->requireAccess('pos.printDraftPayment')) {
            return $denied;
        }

        $data['data']        = PosModel::with('customer', 'user')->whereIn('branch_id', UserBranch::getUserBranch())->findOrFail($id);
        $data['listPayment'] = Payment::with('paymentMethod', 'pos')->where('pos_id', $id)->get();
        $data['setting']     = SettingNota::where('branch_id', $data['data']->branch_id)->first() ?? SettingNota::first();
        $data['detail']      = PosDetailModel::with('product')->where('pos_id', $id)->get();
        $data['tier']        = CustomerTier::where('customer_id', $data['data']->customer_id)->first();
        $data['deposito']    = CustomerDeposito::where('customer_id', $data['data']->customer_id)->where('quantity', '>', 0)->first();
        if (request()->query('preview') === 'mobile') {
            $data['data']->load(['paymentDetails', 'courier']);
            $data['detail']->load('product.unit');
            $data['parcelDetail'] = ProductionParcelDetail::with('product.unit')->where('pos_id', $id)->get();
            $data['receiptPreview'] = true;
            return view('pos::pos.receipt', $data);
        }
        // dd($data);
        return view('pos::pos.print2', $data);
    }

    public function uploadReceipt(Request $request)
    {
        if ($denied = $this->requireAccess('pos.upload-receipt')) {
            return $denied;
        }

        $request->validate([
            'image' => 'required|string',
        ]);

        $image = $request->input('image');

        // Validasi format base64 image
        if (!preg_match('/^data:image\/(png|jpg|jpeg|gif);base64,/', $image)) {
            return response()->json(['error' => 'Format gambar tidak didukung. Gunakan PNG, JPG, atau GIF.'], 400);
        }

        // Pisahkan data:image/png;base64,
        $image_parts  = explode(";base64,", $image);
        if (count($image_parts) < 2 || empty($image_parts[1])) {
            return response()->json(['error' => 'Data gambar tidak valid.'], 400);
        }

        $image_base64 = base64_decode($image_parts[1]);
        if ($image_base64 === false || strlen($image_base64) > 5 * 1024 * 1024) {
            return response()->json(['error' => 'Gambar terlalu besar (maks 5MB) atau tidak valid.'], 400);
        }

        $fileName = 'receipt_' . time() . '_' . Str::random(8) . '.png';

        // Simpan di public/storage/receipts
        $filePath = public_path('storage/receipts/' . $fileName);
        file_put_contents($filePath, $image_base64);

        return response()->json([
            'url' => asset('storage/receipts/' . $fileName),
        ]);
    }

    /**
     * Keeps the PNG of a nota so the public cek-nota page can show it as its link preview (og:image) when the link is shared on WhatsApp.
     * One file per payment (or per draft transaction), replaced on every share.
     */
    public function storeNotaShareImage(Request $request)
    {
        if ($denied = $this->requireAccess('pos.printNota')) {
            return $denied;
        }

        $data = $request->validate([
            'image'        => ['required', 'file', 'mimes:png', 'max:4096'],
            'payment_uuid' => ['nullable', 'string', 'max:64', 'required_without:pos_uuid'],
            'pos_uuid'     => ['nullable', 'string', 'max:64', 'required_without:payment_uuid'],
        ]);

        $branches = array_map('intval', UserBranch::getUserBranch());
        if (! empty($data['payment_uuid'])) {
            $payment = Payment::where('uuid', $data['payment_uuid'])->first();
            $pos     = $payment ? PosModel::find($payment->pos_id) : null;
            $key     = $payment?->uuid;
            $url     = $payment ? url('/cek-nota/' . $payment->uuid) : null;
        } else {
            $pos = PosModel::where('uuid', $data['pos_uuid'])->first();
            $key = $pos ? 'draft-' . $pos->uuid : null;
            $url = $pos ? url('/cek-nota/draft/' . $pos->uuid) : null;
        }
        abort_unless($pos && $key && in_array((int) $pos->branch_id, $branches, true), 404);

        $directory = public_path('nota-share');
        if (! is_dir($directory)) {
            mkdir($directory, 0775, true);
        }
        $request->file('image')->move($directory, $key . '.png');

        return response()->json(['url' => $url]);
    }

    public function paymentNotification($id)
    {
        if ($denied = $this->requireAccess('pos.paymentNotification')) {
            return $denied;
        }

        // A payment of another branch answers 404, like the other POS detail endpoints.
        $data['data']         = Payment::with('paymentMethod', 'pos')
            ->whereHas('pos', fn ($pos) => $pos->whereIn('branch_id', UserBranch::getUserBranch()))
            ->findOrFail($id);
        $data['totalPayment'] = Payment::where('pos_id', $data['data']->pos_id)->sum('total');
        return view('pos::pos.payment-success2', $data);
    }

    public function printNota($id)
    {
        if ($denied = $this->requireAccess('pos.printNota')) {
            return $denied;
        }

        $data['payment'] = Payment::find($id);
        if (!$data['payment']) {
            return view('pos::pos.deleted-nota');
        }
        
        // A nota of another branch looks exactly like a missing one, so it does not reveal that it exists.
        $data['data']    = PosModel::with('customer', 'user')
            ->whereIn('branch_id', UserBranch::getUserBranch())
            ->find($data['payment']->pos_id);
        if (!$data['data']) {
            return view('pos::pos.deleted-nota');
        }

        $data['setting'] = SettingNota::where('branch_id', $data['data']->branch_id)->first() ?? SettingNota::first();
        $data['detail']  = PosDetailModel::with('product')->where('pos_id', $data['payment']->pos_id)->get();
        $data['tier']    = CustomerTier::where('customer_id', $data['data']->customer_id)->first();
        if (request()->query('preview') === 'mobile') {
            abort_unless(in_array((int) $data['data']->branch_id, array_map('intval', UserBranch::getUserBranch()), true), 403);
            $data['data']->load(['paymentDetails', 'courier']);
            $data['detail']->load('product.unit');
            $data['parcelDetail'] = ProductionParcelDetail::with('product.unit')->where('pos_id', $data['data']->id)->get();
            $data['receiptPreview'] = true;
            $data['receiptBackUrl'] = route('pos.paymentNotification', $data['payment']->id);
            $data['receiptShareUrl'] = url('/cek-nota/' . $data['payment']->uuid);
            return view('pos::pos.receipt', $data);
        }
        // dd($data);
        return view('pos::pos.print2', $data);
    }

    public function cekNota($id)
    {
        $data['payment'] = Payment::where('uuid', $id)->first();
        if (isset($data['payment'])) {
            $data['data']    = PosModel::with('customer', 'user')->find($data['payment']->pos_id);
            if (!$data['data']) {
                return view('pos::pos.deleted-nota');
            }
            $data['setting'] = SettingNota::where('branch_id', $data['data']->branch_id)->first() ?? SettingNota::first();
            $data['detail']  = PosDetailModel::with('product')->where('pos_id', $data['payment']->pos_id)->get();
            $data['tier']    = CustomerTier::where('customer_id', $data['data']->customer_id)->first();
            // dd($data);
            return view('pos::pos.print2', $data);
        } else {
            return view('pos::pos.deleted-nota');
        }
    }

    public function cekNotaDraft($id)
    {
        $data['data'] = PosModel::with('customer', 'user')->where('uuid', $id)->first();
        if (! isset($data['data'])) {
            return view('pos::pos.deleted-nota');
        }
        $data['listPayment'] = Payment::with('paymentMethod', 'pos')->where('pos_id', $data['data']->id)->get();
        $data['setting']     = SettingNota::where('branch_id', $data['data']->branch_id)->first() ?? SettingNota::first();
        $data['detail']      = PosDetailModel::with('product')->where('pos_id', $data['data']->id)->get();
        $data['tier']        = CustomerTier::where('customer_id', $data['data']->customer_id)->first();
        // dd($data);
        return view('pos::pos.print2', $data);
    }

    public function get_data(Request $request)
    {
        $this->authorizeAccess('pos.index');
        if ($request->has('detail_id')) {
            $request->validate(['detail_id' => ['required', 'string', 'regex:/\A[1-9][0-9]{0,18}\z/']]);
        }
        $userId = auth()->id();
        // details.product:id keeps the parcel icon check from querying products per row.
        $query  = PosModel::with('customer', 'paymentDetails', 'details.product:id', 'branch', 'user')
            ->whereIn('branch_id', UserBranch::getUserBranch());

        $query->where(function ($q) use ($userId) {
            $q->where('status', '!=', 'temp')
                ->orWhere('created_by', $userId);
        });

        // Deep links reuse the list payload and all of its visibility restrictions.
        if ($request->has('detail_id')) {
            $query->whereKey($request->input('detail_id'));
        }

        if ($request->has('status_filter') && $request->status_filter !== 'all') {
            $paidSum = '(select coalesce(sum(pos_payment.total), 0) from pos_payment where pos_payment.pos_id = pos_transaction.id and pos_payment.deleted_at is null)';
            $query = match ($request->status_filter) {
                'draft' => $query->whereIn('status', ['draft', 'temp']), // both render as "Pending"
                'unpaid' => $query->where('status', 'debt')->whereRaw("{$paidSum} <= 0"),
                'partial' => $query->where('status', 'debt')->whereRaw("{$paidSum} > 0"),
                default => $query->where('status', $request->status_filter),
            };
        }
        // if ($request->has('cabang_filter') && $request->cabang_filter !== 'all') {
        //     $query->whereHas('paymentDetails', function ($q) use ($request) {
        //         $q->where('branch_id', $request->cabang_filter);
        //     });
        // }
        if ($request->has('cabang_filter') && $request->cabang_filter !== 'all') {
            $query = $query->where('branch_id', $request->cabang_filter);
        }
        if ($request->start_date && $request->end_date) {
            $query->whereBetween('date', [$request->start_date, $request->end_date]);
        }
        $data = $query->orderBy('date', 'DESC')->orderBy('created_at', 'DESC');
        // dd($data);
        return DataTables::of($data)
            ->filter(function ($q) use ($request) {
                $search = trim($request->input('search.value'));

                if (! empty($search)) {
                    $q->where(function ($sub) use ($search) {
                        $sub->whereHas('customer', function ($customerQuery) use ($search) {
                            $customerQuery->where('name', 'LIKE', "%{$search}%")
                                ->orWhere('whatsapp', 'LIKE', "%{$search}%");
                        });
                        $possibleDates = [];
                        $formats       = ['d/m/Y', 'd-m-Y', 'Y-m-d', 'd M Y', 'd F Y', 'd/m/Y H:i', 'd-m-Y H:i'];
                        foreach ($formats as $format) {
                            $date = \DateTime::createFromFormat($format, $search);
                            if ($date) {
                                $possibleDates[] = $date->format('Y-m-d');
                                break;
                            }
                        }
                        if (! empty($possibleDates)) {
                            foreach ($possibleDates as $dateStr) {
                                $sub->orWhereDate('date', $dateStr);
                            }
                        }
                        $sub->orWhere('status', 'LIKE', "%{$search}%");
                    });
                }
            }, true)
            ->addIndexColumn()
            ->addColumn('name', function ($item) {
                $hasParcel = $item->details->contains(fn($detail) => isset($detail->product) && $detail->type === 'parcel');
                $iconHtml  = $hasParcel ? '<i class="ph ph-gift pos-list-parcel" title="Ada Parcel" aria-label="Ada Parcel"></i>' : '';
                if (isset($item->customer->name)) {
                    $waLast4  = ! empty($item->customer->whatsapp) ? ' (' . substr($item->customer->whatsapp, -4) . ')' : '';
                    $customer = e($item->customer->name . $waLast4);
                } else {
                    $customer = 'Pelanggan Umum';
                }
                $when = $this->listWhen($item->date, $item->created_at);

                $isOwner = Session('role')['id_role'] == 1;
                $status  = $this->listStatus($item);
                // created_at of a susulan is when it happened, so "changed" is measured from when it was typed in.
                $enteredAt = $item->backdated_input_at ? \Carbon\Carbon::parse($item->backdated_input_at) : $item->created_at;
                $edited  = $item->updated_at && $enteredAt && $item->updated_at->diffInSeconds($enteredAt, true) > 60;
                $detail  = [
                    'id'           => $item->id,
                    'customer'     => $item->customer->name ?? 'Pelanggan Umum',
                    'phone'        => $item->customer->whatsapp ?? '',
                    'phone_last4'  => ! empty($item->customer->whatsapp) ? substr($item->customer->whatsapp, -4) : '',
                    'date_label'   => $when,
                    'branch'       => $item->branch ? ucwords($item->branch->name) : '',
                    'created_by'   => $item->user ? ucwords(strtolower($item->user->nm_user)) : '',
                    // updated_at also moves when a payment is recorded, so this is "last changed", not "edited by".
                    'edited_label' => $edited ? $this->listWhen($item->updated_at->toDateString(), $item->updated_at->toDateTimeString()) : '',
                    'status_key'   => $status['class'],
                    'status_label' => $status['label'],
                    'show_url'     => url('pos/show/' . $item->id),
                    'pay_url'      => $item->status === 'paid' ? null : route('pos.payment', $item->id),
                    'edit_url'     => in_array($item->status, ['temp', 'draft'], true) ? route('pos.edit', $item->id) : null,
                    'can_delete'   => config('features.pos_trial_full_delete') || (! in_array($item->status, ['paid', 'debt'], true) || $isOwner),
                    'trial_delete' => (bool) config('features.pos_trial_full_delete'),
                ];

                return '<div class="pos-list-row">
                            <span class="pos-list-avatar" aria-hidden="true"><i class="ph ph-receipt"></i></span>
                            <a href="' . url('pos') . '/show/' . $item->id . '" class="pos-list-copy" data-detail="' . e(json_encode($detail, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . '">
                                <span class="pos-list-customer">' . $iconHtml . '<span>' . $customer . '</span></span>
                                <span class="pos-list-sub">' . $when . ($item->backdated_input_at ? ' <span class="pos-list-backdated">Susulan</span>' : '') . '</span>
                            </a>
                        </div>';
            })
            ->addColumn('total_price', function ($item) {
                return 'Rp. ' . number_format($item->total_price, 0, ',', '.');
            })
            ->addColumn('total_quantity', function ($item) {
                return $item->total_quantity;
            })
            ->addColumn('date', function ($item) {
                $paid       = (float) $item->total_payment;
                $statusInfo = $this->listStatus($item);
                // Reference amount line: the total alone once settled, otherwise paid / total.
                $money = fn ($value) => number_format(round((float) $value), 0, ',', '.');
                $amount = in_array($item->status, ['draft', 'temp', 'debt'], true)
                    ? '<span class="pos-list-total"><span class="pos-list-paid">Rp ' . $money($paid) . '</span><span class="pos-list-sep">/</span><strong>' . $money($item->total) . '</strong></span>'
                    : '<span class="pos-list-total"><strong>Rp ' . $money($item->total) . '</strong></span>';
                $meta = [];
                if ($item->branch) {
                    $meta[] = e($item->branch->name);
                }
                if ($item->user) {
                    $meta[] = e(ucwords(strtolower($item->user->nm_user)));
                }
                $metaLine = $meta ? '<span class="pos-list-meta">' . implode(' · ', $meta) . '</span>' : '';

                return '<div class="pos-list-status-cell">
                            <span class="pos-list-status is-' . $statusInfo['class'] . '">' . $statusInfo['label'] . '</span>
                            ' . $amount . $metaLine . '
                        </div>';
            })
            ->addColumn('action', function ($item) {
                $html  = '';
                $html .= '
                    <div class="dropstart">
                        <button class="btn btn-sm btn-light-primary dropdown-toggle" type="button" data-bs-toggle="dropdown" data-bs-boundary="window" aria-expanded="false" title="Aksi">
                            <i class="bi bi-three-dots-vertical"></i>
                        </button>
                        <ul class="dropdown-menu p-2 text-center" style="min-width: 40px; z-index: 1050;">';
                $html .= '
                            <li>
                                <a class="dropdown-item px-2 py-2" href="' . route('pos.show', $item->id) . '" title="Lihat">
                                    <i class="bi bi-eye fs-5 text-info"></i>
                                </a>
                            </li>';
                $isRecent = false;
                $timeRef = isset($item->updated_at) ? $item->updated_at : (isset($item->created_at) ? $item->created_at : null);
                if ($timeRef && \Carbon\Carbon::parse($timeRef)->diffInMinutes(now()) <= 30) {
                    $isRecent = true;
                }

                if (in_array($item->status, ['temp', 'draft']) || ($isRecent && $item->status !== 'paid')) {
                    $html .= '
                            <li>
                                <a class="dropdown-item px-2 py-2" href="' . route('pos.edit', $item->id) . '" title="Edit">
                                    <i class="bi bi-pencil fs-5 text-primary"></i>
                                </a>
                            </li>';
                }
                if (! in_array($item->status, ['paid'])) {
                    $html .= '
                            <li>
                                <a class="dropdown-item px-2 py-2" href="' . route('pos.payment', $item->id) . '" title="Bayar">
                                    <i class="bi bi-cash-stack fs-5 text-success"></i>
                                </a>
                            </li>';
                }
                $html .= '
                            <li>
                                <a class="dropdown-item px-2 py-2" href="' . route('pos.printPayment', $item->id) . '" title="Cetak">
                                    <i class="fa fa-receipt fs-5 text-warning"></i>
                                </a>
                            </li>';
                if (! in_array($item->status, ['paid', 'debt']) || Session('role')['id_role'] == 1) {
                    $html .= '
                            <li>
                                <a class="dropdown-item px-2 py-2" href="javascript:void(0)" onclick="deleteProduct(' . $item->id . ')" title="Hapus">
                                    <i class="bi bi-trash fs-5 text-danger"></i>
                                </a>
                            </li>';
                }

                $html .= '
                        </ul>
                    </div>
                    ';
                return $html;
            })
            ->rawColumns(['name', 'action', 'date'])
            ->make(true);
    }

    /** Label and CSS key of a list row, shared by the status cell and the detail popup data. */
    private function listStatus(PosModel $item): array
    {
        return match ($item->status) {
            'paid' => ['label' => 'Lunas', 'class' => 'paid'],
            'draft', 'temp' => ['label' => 'Pending', 'class' => 'pending'],
            'debt' => (float) $item->total_payment > 0
                ? ['label' => 'Kurang Bayar', 'class' => 'partial']
                : ['label' => 'Belum Bayar', 'class' => 'unpaid'],
            'canceled' => ['label' => 'Dihapus', 'class' => 'canceled'],
            default => ['label' => ucfirst($item->status), 'class' => 'other'],
        };
    }

    /** Indonesian "27 Okt 2026, 09:05" used by the list rows and the detail popup. */
    private function listWhen(string $date, string $time): string
    {
        $months = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
        $day    = strtotime($date);

        return date('j', $day) . ' ' . $months[(int) date('n', $day) - 1] . ' ' . date('Y', $day) . ', ' . date('H:i', strtotime($time));
    }

    private function sumTotalPrice(array $items): int
    {
        return collect($items)->sum(function ($item) {
            return $item['total_input'] ?? ($item['price'] * $item['qty']);
        });
    }
}
