<?php

namespace Modules\Pos\Http\Controllers;

use App\Support\StockLock;
use App\Support\PosSettlement;
use App\Support\PosStockCheck;
use Illuminate\Contracts\Support\Renderable;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Modules\Pos\Entities\PosModel;
use Modules\Master\Entities\Staff;
use Modules\Master\Entities\Branch;
use Modules\Master\Entities\Customer;
use Modules\Master\Entities\UserBranch;
use Yajra\DataTables\Facades\DataTables;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Auth;
use Modules\Pos\Entities\Payment;
use Illuminate\Support\Str;

class DeliveryOrderController extends Controller
{
    use \App\Traits\HasAccessControl;

    /**
     * Display a listing of the resource.
     * @return Renderable
     */
    public function index()
    {
        if ($denied = $this->requireAccess('delivery-order.index')) {
            return $denied;
        }

        $branches = Branch::whereIn('id', UserBranch::getUserBranch())->get();
        return view('pos::delivery-order.index', compact('branches'));
    }

    /**
     * Show the form for creating a new resource.
     * @return Renderable
     */
    public function create()
    {
        return view('pos::create');
    }

    /**
     * Store a newly created resource in storage.
     * @param Request $request
     * @return Renderable
     */
    public function store(Request $request)
    {
        //
    }

    /**
     * Show the specified resource.
     * @param int $id
     * @return Renderable
     */
    public function show($id)
    {
        return view('pos::show');
    }

    /**
     * Show the form for editing the specified resource.
     * @param int $id
     * @return Renderable
     */
    public function edit($id)
    {
        return view('pos::edit');
    }

    /**
     * Update the specified resource in storage.
     * @param Request $request
     * @param int $id
     * @return Renderable
     */
    public function update(Request $request, $id)
    {
        //
    }

    /**
     * Remove the specified resource from storage.
     * @param int $id
     * @return Renderable
     */
    public function destroy($id)
    {
        //
    }

    public function setSelesai(Request $request, $id)
    {
        if ($denied = $this->requireAccess('delivery-order.set-selesai')) {
            return $denied;
        }

        // Whole rupiah, plain ("90000") or with thousands dots ("90.000"). Stripping every dot turned "90000.00" into 9 million.
        $typed = trim((string) $request->input('nominal', ''));
        if ($typed !== '' && (! preg_match('/^(\d+|\d{1,3}(\.\d{3})+)$/', $typed) || (float) str_replace('.', '', $typed) > 2000000000)) {
            return response()->json(['success' => false, 'message' => 'Nominal harus rupiah bulat, misalnya 90000.'], 422);
        }
        $nominal = (float) str_replace('.', '', $typed);
        $takesMoney = $nominal > 0;

        // Read outside the transaction: the first plain read inside it must come after the lock.
        $branchIds = UserBranch::getUserBranch();

        // Held from before the transaction until it ends; see App\Support\StockLock.
        StockLock::lock(PosModel::whereKey($id)->value('branch_id'));
        try {
            DB::beginTransaction();
            // Only a delivery of one of the user's own branches may be completed. The lock makes
            // two requests for the same sale run one after the other, here and against the payment page.
            $pos = PosModel::whereIn('branch_id', $branchIds)->lockForUpdate()->findOrFail($id);

            if ($takesMoney) {
                // Money is taken when the goods are handed over, once. What is still owed after that goes through POS.
                $paid = (float) Payment::where('pos_id', $pos->id)->sum('total')
                    - (float) Payment::where('pos_id', $pos->id)->sum('return');
                $due = max(0, round((float) $pos->total - (float) $pos->voucher - $paid));
                $refusal = match (true) {
                    $pos->ongkir_status === 'delivered' => 'Pengiriman ini sudah ditandai diterima. Pembayaran berikutnya lewat menu POS.',
                    ! in_array($pos->status, [...PosSettlement::UNPAID, 'debt'], true) || $due <= 0 => 'Nota ini sudah lunas atau tidak dapat dibayar lagi.',
                    default => null,
                };
                if ($refusal !== null) {
                    DB::rollBack();
                    return response()->json(['success' => false, 'message' => $refusal], 422);
                }

                // The first payment takes the stock, so it asks the same question as the payment page.
                if (in_array($pos->status, PosSettlement::UNPAID, true)) {
                    PosStockCheck::assertAvailable($pos);
                }

                $cash = DB::table('payment_method')->whereRaw('LOWER(name) IN (?, ?)', ['cash', 'tunai'])->orderBy('id')->first(['id', 'name']);
                $change = max(0, $nominal - $due);
                $remaining = max(0, $due - $nominal);
                $payment = new Payment([
                    'uuid' => Str::uuid(),
                    'date' => date('Y-m-d'),
                    'nota_number' => date('YmdHis'),
                    'pos_id' => $id,
                    'branch_id' => $pos->branch_id,
                    // 'account_id' => $data['account_id'],
                    'payment_method' => json_encode([$cash->name ?? 'cash']),
                    'payment_method_id' => json_encode([(int) ($cash->id ?? 1)]),
                    'payment_amount' => json_encode([(string) (int) $nominal]),
                    'total' => $nominal,
                    'created_by' => Auth::user()->id_user,
                ]);
                $payment->return = $change;
                $payment->remaining = $remaining;
                $payment->save();

                $pos->paid = $paid + $nominal - $change;
                // Same as the payment page: a first payment takes the stock, so it freezes the HPP.
                if (in_array($pos->status, PosSettlement::UNPAID, true)) {
                    PosSettlement::settle($pos);
                }
                $pos->status = $remaining > 0 ? 'debt' : 'paid';
            }

            $pos->ongkir_status = 'delivered';
            $pos->save();
            DB::commit();
            return response()->json(['success' => true]);
        } catch (\Throwable $th) {
            report($th);
            DB::rollBack();
            return response()->json(['success' => false, 'error' => false, 'message' => $th->getMessage()]);
        } finally {
            StockLock::release();
        }
    }

    public function getCourier(Request $request)
    {
        if ($denied = $this->requireAccess('delivery-order.get-courier')) {
            return $denied;
        }

        // Get ONLY staff that are registered in the kurir table (internal type)
        $staffs = Staff::join('kurir', 'staff.id', '=', 'kurir.staff_id')
            ->where('kurir.type', 'internal')
            ->where('staff.is_kurir', 1)
            ->select('staff.*')
            ->get();

        return view('pos::delivery-order.list-kurir', compact('staffs'));
    }

    public function updateCourier(Request $request)
    {
        if ($denied = $this->requireAccess('delivery-order.update-courier')) {
            return $denied;
        }

        $kurirIds = $request->input('kurir_ids', []);
        $staffs = Staff::all();
        foreach ($staffs as $staff) {
            $staff->is_kurir = in_array($staff->id, $kurirIds);
            $staff->save();
        }
        return response()->json(['success' => true]);
    }

    public function get_data(Request $request)
    {
        $this->authorizeAccess('delivery-order.index');

        $query = PosModel::with('customer', 'paymentDetails', 'details', 'branch', 'courier')
        ->whereIn('branch_id', UserBranch::getUserBranch())
        ->where('ongkir', '>', 0);
        if ($request->has('status_filter') && $request->status_filter !== 'all') {
            $query = $query->where('ongkir_status', $request->status_filter);
        }
        $deliveryStatusFilter = $request->input('delivery_status_filter', 'all');
        if ($deliveryStatusFilter === 'received') {
            $query->where('ongkir_status', 'delivered');
        } elseif ($deliveryStatusFilter === 'unreceived') {
            $query->where(function ($statusQuery) {
                $statusQuery->whereNull('ongkir_status')->orWhere('ongkir_status', '!=', 'delivered');
            });
        }

        $paymentStatusFilter = $request->input('payment_status_filter', 'all');
        if ($paymentStatusFilter === 'paid') {
            $query->where('status', 'paid');
        } elseif ($paymentStatusFilter === 'unpaid') {
            $query->where(function ($statusQuery) {
                $statusQuery->whereNull('status')->orWhere('status', '!=', 'paid');
            });
        }
        if ($request->has('cabang_filter') && $request->cabang_filter !== 'all') {
            $query = $query->where('branch_id', $request->cabang_filter);
        }
        if ($request->start_date && $request->end_date) {
            $query->whereBetween('ongkir_date', [$request->start_date, $request->end_date]);
        }
        $data = $query->orderBy('ongkir_status', 'asc')
        ->orderBy('created_at', 'desc');
        // dd($data);
        $kurirCache = [];
        $staffCache = [];

        return DataTables::of($data)
            ->addIndexColumn()
            ->filterColumn('name', function ($query, $keyword) {
                $term = trim($keyword);
                $digits = preg_replace('/\\D+/', '', $term);
                $phoneSearches = $digits === '' ? [] : [$digits];
                if (strlen($digits) >= 7) {
                    $normalizedPhone = Customer::normalizeWhatsapp($digits) ?? $digits;
                    $phoneSearches[] = $normalizedPhone;
                    if (strpos($normalizedPhone, '62') === 0) {
                        $phoneSearches[] = '0' . substr($normalizedPhone, 2);
                    }
                }
                $phoneSearches = array_values(array_unique($phoneSearches));
                $like = "%{$term}%";

                $query->where(function ($searchQuery) use ($like, $phoneSearches) {
                    $searchQuery->whereHas('customer', function ($customerQuery) use ($like, $phoneSearches) {
                        $customerQuery->where('name', 'like', $like);
                        if ($phoneSearches !== []) {
                            $phoneColumn = "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(whatsapp, ''), '+', ''), '-', ''), ' ', ''), '(', ''), ')', ''), '.', '')";
                            foreach ($phoneSearches as $phoneSearch) {
                                $customerQuery->orWhereRaw($phoneColumn . ' like ?', ["%{$phoneSearch}%"]);
                            }
                        }
                    })->orWhere('ongkir_address', 'like', $like);
                });
            })
            ->filterColumn('courier', function ($query, $keyword) {
                $like = '%' . trim($keyword) . '%';
                $query->where(function ($courierQuery) use ($like) {
                    $courierQuery->whereHas('courier', function ($kurirQuery) use ($like) {
                        $kurirQuery->where('name', 'like', $like);
                    })->orWhereExists(function ($staffQuery) use ($like) {
                        $staffQuery->selectRaw('1')
                            ->from('kurir')
                            ->join('staff', 'staff.id', '=', 'kurir.staff_id')
                            ->whereColumn('kurir.id', 'pos_transaction.courier_id')
                            ->where('staff.name', 'like', $like);
                    });
                });
            })
            ->addColumn('name', function ($item) {
                $customerName = e($item->customer->name ?? 'Pelanggan Umum');
                $customerPhone = e($item->customer->whatsapp ?? '');
                $address = e($item->ongkir_address ?? '');
                $orderId = e((string) $item->id);
                $html = '<div class="d-flex align-items-center">';
                $html .= '<div class="ms-5">';
                $html .= '<a href="' . route('pos.show', $item->id) . '" data-delivery-order-id="' . $orderId . '" data-delivery-order-phone="' . $customerPhone . '" data-delivery-order-address="' . $address . '" class="text-gray-800 text-hover-primary fs-5 fw-bold">' . $customerName . '</a>';
                $html .= '<br><span class="text-muted d-block fs-7">' . $address . '</span>';
                $html .= '</div>';
                $html .= '</div>';
                return $html;
            })
            ->addColumn('courier', function ($item) use (&$kurirCache, &$staffCache) {
                $courierName = '-';
                $courierType = null;
                $courierId = $item->courier_id;

                if (!$courierId) {
                    $courierName = '-';
                } else {
                    // Cek di tabel kurir untuk mendapatkan type (external atau internal)
                    // Few couriers serve many orders; look each one up once per request.
                    if (! array_key_exists($courierId, $kurirCache)) {
                        $kurirCache[$courierId] = \Modules\Master\Entities\Kurir::find($courierId);
                    }
                    $kurir = $kurirCache[$courierId];
                    if ($kurir) {
                        $courierType = $kurir->type;
                        // Jika internal, ambil nama dari staff
                        if ($courierType === 'internal' && $kurir->staff_id) {
                            if (! array_key_exists($kurir->staff_id, $staffCache)) {
                                $staffCache[$kurir->staff_id] = \Modules\Master\Entities\Staff::find($kurir->staff_id);
                            }
                            $staff = $staffCache[$kurir->staff_id];
                            $courierName = $staff ? $staff->name : 'Not found';
                        } else {
                            // External atau internal tanpa staff_id (edge case)
                            $courierName = $kurir->name;
                        }
                    } else {
                        // Fallback: cek di tabel staff (untuk legacy data yang tidak ada di kurir)
                        if (! array_key_exists($courierId, $staffCache)) {
                            $staffCache[$courierId] = \Modules\Master\Entities\Staff::find($courierId);
                        }
                        $staff = $staffCache[$courierId];
                        $courierName = $staff ? $staff->name : 'Not found';
                        $courierType = $staff && $staff->is_kurir ? 'internal' : 'unknown';
                    }
                }

                $typeLabel = match($courierType) {
                    'external' => 'External',
                    'internal' => 'Internal',
                    default => $courierType ? ucfirst($courierType) : 'Unknown'
                };
                $typeClass = match($courierType) {
                    'external' => 'badge-warning',
                    'internal' => 'badge-info',
                    default => 'badge-secondary'
                };

                $total = e(number_format((float) $item->total, 0, '.', ''));
                $shippingFee = e(number_format((float) $item->ongkir, 0, '.', ''));
                $html = '';
                $html .= '<span class="text-muted d-block fs-5" data-delivery-order-courier-name="">' . e($courierName) . '</span>';
                $html .= '<span class="badge ' . $typeClass . ' fs-8" data-delivery-order-courier-type="' . e($typeLabel) . '">' . e($typeLabel) . '</span>';
                $html .= '<span class="text-muted d-block fs-8" data-delivery-order-total="' . $total . '" data-delivery-order-shipping-fee="' . $shippingFee . '">Rp. ' . number_format($item->ongkir, 0, ',', '.') . '</span>';
                return $html;
            })
            ->editColumn('ongkir', function ($item) {
                $html = '';
                $html .= '<span class="text-muted d-block fs-8">Rp. ' . number_format($item->ongkir, 0, ',', '.') . '</span>';
                if ($item->ongkri_status == 'delivered' && $item->payment_status == 'paid') {
                    $html .= '<span class="badge badge-light-success">Selesai</span>';
                } else {
                    $html .= '<span class="badge badge-light-danger">Process</span>';
                }
                return $html;
            })
            ->addColumn('total_price', function ($item) {
                return 'Rp. ' . number_format($item->total_price, 0, ',', '.');
            })
            ->addColumn('total_quantity', function ($item) {
                return $item->total_quantity;
            })
            ->addColumn('date', function ($item) {
                $fallbackDateTime = now();
                $deliveryDate = !empty($item->ongkir_date)
                    ? date('Y-m-d', strtotime($item->ongkir_date))
                    : $fallbackDateTime->format('Y-m-d');
                $deliveryTime = !empty($item->ongkir_time)
                    ? date('H:i', strtotime($item->ongkir_time))
                    : $fallbackDateTime->format('H:i');

                $html = '<span class="text-muted d-block fs-8">' . $deliveryDate . '</span>';
                $html .= '<span class="text-muted d-block fs-8">' . $deliveryTime . '</span>';
                if ($item->branch) {
                    $html .= '<span class="badge badge-light-primary">' . e($item->branch->name) . '</span>';
                }
                return $html;
            })
            ->addColumn('status', function ($item) {
                $deliveryState = $item->ongkir_status === 'delivered' ? 'received' : 'unreceived';
                $paymentState = $item->status === 'paid' ? 'paid' : 'unpaid';
                $html = '';
                if ($item->ongkir_status == 'delivered') {
                    $html .= '<span class="badge badge-light-success" data-delivery-order-delivery-status="' . $deliveryState . '">Diterima</span>';
                } else if ($item->ongkir_status == 'draft') {
                    $html .= '<span class="badge badge-light-danger" data-delivery-order-delivery-status="' . $deliveryState . '">Belum Dikirm</span>';
                } else {
                    $html .= '<span class="badge badge-light-warning" data-delivery-order-delivery-status="' . $deliveryState . '">' . e($item->ongkir_status ?? 'Belum Diterima') . '</span>';
                }
                $html .= '<div class="d-flex"></div>';
                if ($item->status == 'paid') {
                    $html .= '<span class="badge badge-light-success" data-delivery-order-payment-status="' . $paymentState . '">Lunas</span>';
                } else if ($item->status == 'draft') {
                    $html .= '<span class="badge badge-light-danger" data-delivery-order-payment-status="' . $paymentState . '">Belum Lunas</span>';
                } else {
                    $html .= '<span class="badge badge-light-warning" data-delivery-order-payment-status="' . $paymentState . '">' . e(ucfirst($item->status ?? 'Belum Lunas')) . '</span>';
                }
                return $html;
            })
            ->addColumn('action', function ($item) {
                $html = '';
                $html .= '
                    <div class="dropstart">
                        <button class="btn btn-sm btn-light-primary dropdown-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false" title="Aksi">
                            <i class="bi bi-three-dots-vertical"></i>
                        </button>
                        <ul class="dropdown-menu p-1" style="min-width: 40px; z-index: 1050;">';
                $html .= '
                            <li>
                                <a class="dropdown-item" data-delivery-order-detail-trigger aria-label="Detail pengiriman" title="Detail pengiriman" href="' . route('pos.show', $item->id) . '">
                                    <i class="bi bi-eye"></i>
                                </a>
                            </li>';
                if (!in_array($item->status, ['paid'])) {
                    $html .= '
                            <li>
                                <a class="dropdown-item" href="' . route('pos.payment', $item->id) . '">
                                    <i class="bi bi-cash-stack"></i>
                                </a>
                            </li>';
                }
                if (!in_array($item->ongkir_status, ['delivered'])) {
                    if (!in_array($item->status, ['paid'])) {
                        $html .= '
                            <li>
                                <a class="dropdown-item text-primary d-flex justify-content-center" href="javascript:void(0)" onclick="setBayar(' . $item->id . ')">
                                    <i class="bi bi-check2-circle"></i>
                                </a>
                            </li>';
                    } else {
                        $html .= '
                            <li>
                                <a class="dropdown-item text-primary d-flex justify-content-center" href="javascript:void(0)" onclick="setSelesai(' . $item->id . ')">
                                    <i class="bi bi-check2-circle"></i>
                                </a>
                            </li>';
                    }
                }

                $customerWa = $item->customer->whatsapp ?? '';

                if (!empty($customerWa)) {
                    $phone = wa_phone($customerWa);
                    $waUrl = "https://wa.me/{$phone}";

                    $html .= '
                            <li>
                                <a class="dropdown-item text-success d-flex justify-content-center" href="' . $waUrl . '" target="_blank" title="Kirim WhatsApp">
                                    <i class="bi bi-whatsapp"></i>
                                </a>
                            </li>';
                }

                $html .= '
                        </ul>
                    </div>
                    ';
                return $html;
            })
            ->rawColumns(['name', 'action', 'date', 'ongkir', 'courier', 'status'])
            ->make(true);
    }
}
