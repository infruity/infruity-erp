<?php

namespace Modules\Pos\Http\Controllers;

use Illuminate\Contracts\Support\Renderable;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Modules\Pos\Entities\SettingNota;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Auth;

class SettingNotaController extends Controller
{
    use \App\Traits\HasAccessControl;

    /** The logo is served from the public disk, so only a real PNG or JPG may be stored. */
    private function validateLogo(Request $request): void
    {
        $request->validate(
            ['avatar' => 'nullable|file|mimes:png,jpg,jpeg|max:2048'],
            [
                'avatar.mimes' => 'Logo harus berupa gambar PNG atau JPG.',
                'avatar.max' => 'Ukuran logo maksimal 2 MB.',
            ]
        );
    }

    /**
     * Display a listing of the resource.
     * @return Renderable
     */
    public function index(Request $request)
    {
        if ($denied = $this->requireAccess('setting-nota.index')) {
            return $denied;
        }

        $userBranches = \Modules\Master\Entities\UserBranch::getUserBranch();
        
        $branch_id = $request->cabang_filter;
        if (!$branch_id) {
            // The reference opens on the list of branches; picking one opens its receipt settings.
            return view('pos::setting-nota.list', [
                'branches' => \Modules\Master\Entities\Branch::whereIn('id', $userBranches)->orderBy('name')->get(),
            ]);
        }

        $data['page_plugin_js'] = [
            'assets/plugins/custom/formrepeater/formrepeater.bundle.js',
        ];
        
        $data['branches'] = \Modules\Master\Entities\Branch::whereIn('id', $userBranches)->get();
        $data['selected_branch'] = $branch_id;
        
        if ($branch_id) {
            $data['data'] = SettingNota::firstOrCreate(['branch_id' => $branch_id]);
        } else {
            $data['data'] = SettingNota::first();
        }
        
        return view('pos::setting-nota.index', $data);
    }

    /**
     * Show the form for creating a new resource.
     * @return Renderable
     */
    public function create()
    {
        if ($denied = $this->requireAccess('setting-nota.create')) {
            return $denied;
        }

        return view('pos::create');
    }

    /**
     * Store a newly created resource in storage.
     * @param Request $request
     * @return Renderable
     */
    public function store(Request $request)
    {
        if ($denied = $this->requireAccess('setting-nota.store')) {
            return $denied;
        }

        $this->validateLogo($request);

        DB::beginTransaction();
        try {
            $settingNota = new SettingNota();
            $settingNota->branch_id = $request->branch_id;
            $settingNota->header = $request->header;
            $settingNota->footer = $request->footer;
            if ($request->hasFile('avatar')) {
                $settingNota->is_using_logo = true;
            }
            $settingNota->brand_name = $request->brand_name;
            $settingNota->brand_address = $request->brand_address;
            $settingNota->brand_social_media = $request->brand_social_media;
            $settingNota->brand_phone = preg_replace('/\D+/', '', (string) $request->brand_phone) ?: null;
            $settingNota->brand_greeting = $request->brand_greeting;
            $settingNota->note = $request->note;
            $settingNota->is_using_cashier = $request->is_using_cashier ? true : false;
            $settingNota->is_using_customer = $request->is_using_customer ? true : false;
            $settingNota->is_using_date = $request->is_using_date ? true : false;
            $settingNota->is_using_invoice_number = $request->is_using_invoice_number ? true : false;
            $settingNota->is_using_address = $request->boolean('is_using_address');
            $settingNota->is_using_payment_method = $request->boolean('is_using_payment_method');
            $settingNota->is_using_phone = $request->boolean('is_using_phone');
            $settingNota->is_using_social = $request->boolean('is_using_social');
            $settingNota->paper_width = in_array($request->paper_width, ['58', '80'], true) ? $request->paper_width : '80';
            $settingNota->created_by = Auth::id();
            
            if ($request->hasFile('avatar')) {
                $path = $request->file('avatar')->store('logo', 'public');
                $settingNota->logo = $path;
            }
            $settingNota->save();

            DB::commit();

            return redirect()->route('setting-nota.index', ['cabang_filter' => $request->branch_id])->with('success', 'Pembuatan Setting Nota berhasil');
        } catch (\Throwable $e) {
            report($e);
            DB::rollBack();
            return redirect()->back()->withInput($request->all())
                ->with('error', 'Pembuatan Setting Nota gagal: ' . $e->getMessage());
        }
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
        if ($denied = $this->requireAccess('setting-nota.edit')) {
            return $denied;
        }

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
        if ($denied = $this->requireAccess('setting-nota.update')) {
            return $denied;
        }

        $this->validateLogo($request);

        DB::beginTransaction();
        try {
            $settingNota = SettingNota::findOrFail($id);
            if ($request->has('branch_id')) {
                $settingNota->branch_id = $request->branch_id;
            }
            $settingNota->header = $request->header;
            $settingNota->footer = $request->footer;
            if ($request->hasFile('avatar')) {
                $settingNota->is_using_logo = true;
            }
            $settingNota->brand_name = $request->brand_name;
            $settingNota->brand_address = $request->brand_address;
            $settingNota->brand_social_media = $request->brand_social_media;
            $settingNota->brand_phone = preg_replace('/\D+/', '', (string) $request->brand_phone) ?: null;
            $settingNota->brand_greeting = $request->brand_greeting;
            $settingNota->note = $request->note;
            $settingNota->is_using_cashier = $request->is_using_cashier ? true : false;
            $settingNota->is_using_customer = $request->is_using_customer ? true : false;
            $settingNota->is_using_date = $request->is_using_date ? true : false;
            $settingNota->is_using_invoice_number = $request->is_using_invoice_number ? true : false;
            $settingNota->is_using_address = $request->boolean('is_using_address');
            $settingNota->is_using_payment_method = $request->boolean('is_using_payment_method');
            $settingNota->is_using_phone = $request->boolean('is_using_phone');
            $settingNota->is_using_social = $request->boolean('is_using_social');
            $settingNota->paper_width = in_array($request->paper_width, ['58', '80'], true) ? $request->paper_width : '80';
            $settingNota->updated_by = Auth::id();
            
            if ($request->hasFile('avatar')) {
                $path = $request->file('avatar')->store('logo', 'public');
                $settingNota->logo = $path;
            }
            $settingNota->save();

            DB::commit();

            return redirect()->route('setting-nota.index', ['cabang_filter' => $request->branch_id])->with('success', 'Update Setting Nota berhasil');
        } catch (\Throwable $e) {
            report($e);
            DB::rollBack();
            return redirect()->back()->withInput($request->all())
                ->with('error', 'Update Setting Nota gagal: ' . $e->getMessage());
        }
    }

    /**
     * Remove the specified resource from storage.
     * @param int $id
     * @return Renderable
     */
    public function destroy($id)
    {
        if ($denied = $this->requireAccess('setting-nota.destroy')) {
            return $denied;
        }

        //
    }

    /**
     * View the receipt template.
     * @return Renderable
     */
    public function viewReceipt(Request $request)
    {
        if ($denied = $this->requireAccess('setting-nota.view-receipt')) {
            return $denied;
        }

        $branch_id = $request->cabang_filter;
        if ($branch_id) {
            $data['setting'] = SettingNota::where('branch_id', $branch_id)->first();
        } else {
            $userBranches = \Modules\Master\Entities\UserBranch::getUserBranch();
            $data['setting'] = SettingNota::whereIn('branch_id', $userBranches)->first();
        }
        // A branch without its own nota settings prints with the first one, as the receipts do; with none at all, blank.
        $data['setting'] ??= SettingNota::first() ?? new SettingNota();

        return view('pos::setting-nota.view', $data);
    }
}
