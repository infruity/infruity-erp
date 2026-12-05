<?php
namespace Modules\Master\Http\Controllers;

use Exception;
use App\User;
use App\Models\Role;
use App\Models\RoleMenu;
use App\Support\Delegation;
use Illuminate\Contracts\Support\Renderable;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Modules\Master\Entities\Branch;
use Modules\Master\Entities\Position;
use Modules\Master\Entities\Staff;
use Yajra\DataTables\Facades\DataTables;

class StaffController extends Controller
{
    use \App\Traits\HasAccessControl;

    /**
     * Display a listing of the resource.
     * @return Renderable
     */
    public function index()
    {
        if ($denied = $this->requireAccess('staff.index')) {
            return $denied;
        }

        $records = $this->staffListRecords();

        return view('master::staff.index', array_merge(
            $this->staffFormData(),
            [
                'records' => $records,
                'initialCreateOpen' => request()->boolean('create'),
                'initialEditOpen' => false,
                'initialEditReturnUrl' => route('staff.index'),
            ]
        ));
    }

    /**
     * Show the form for creating a new resource.
     * @return Renderable
     */
    public function create()
    {
        if ($denied = $this->requireAccess('staff.create')) {
            return $denied;
        }

        return redirect()->route('staff.index', ['create' => 1]);
    }

    /**
     * Store a newly created resource in storage.
     * @param Request $request
     * @return Renderable
     */
    public function store(Request $request)
    {
        if ($denied = $this->requireAccess('staff.store')) {
            return $denied;
        }

        $rules = [
            'staff_name' => ['required', 'string', 'max:255'],
            'date_in' => ['required', 'date_format:Y-m-d'],
            'positions' => ['required', 'array', 'min:1'],
            'positions.*' => ['required', 'integer', 'distinct', 'exists:position,id'],
            'branch_id' => ['required', 'integer', Rule::in($this->availableBranchIds())],
            'role_ids' => ['required', 'array', 'min:1'],
            'role_ids.*' => ['required', 'integer', 'distinct', 'exists:role,id_role'],
        ];
        $validator = Validator::make($request->all(), $rules, $this->validationMessages());
        $this->guardAdministratorRole($validator, $request);
        $this->guardDelegation($validator, $request, null);

        if ($validator->fails()) {
            return redirect()->route('staff.index', ['create' => 1])
                ->withErrors($validator)
                ->withInput($request->except(['account_password', 'password']));
        }

        $positionIds = $this->positionIds($request);

        try {
            DB::beginTransaction();
            $staff = new Staff();
            $staff->name = $request->staff_name;
            $staff->date_in = $request->date_in;
            $staff->position_id = $positionIds[0];
            $staff->branch_id = $request->branch_id;
            $staff->status = 'aktif';
            $staff->created_by = Auth::user()->id_user;
            $staff->save();
            $this->syncPositions($staff->id, $positionIds);
            $this->syncPendingRoles($staff->id, $request->input('role_ids', []));

            DB::commit();
        } catch (Exception $e) {
            report($e);
            DB::rollback();
            report($e);
            return redirect()->route('staff.index', ['create' => 1])
                ->withInput($request->except(['account_password', 'password']))
                ->with('error', 'Karyawan gagal ditambahkan karena kesalahan sistem. Isian Anda belum dihapus, silakan coba simpan lagi.');
        }

        return redirect('staff')->with('success', 'Pembuatan Staff berhasil');
    }

    /**
     * Show the specified resource.
     * @param int $id
     * @return Renderable
     */
    public function show($id)
    {
        if ($denied = $this->requireAccess('staff.show')) {
            return $denied;
        }

        $data['data'] = Staff::findOrFail($id);
        return view('master::staff.show', $data);
    }

    /**
     * Show the form for editing the specified resource.
     * @param int $id
     * @return Renderable
     */
    public function edit(Request $request, $id)
    {
        if ($denied = $this->requireAccess('staff.edit')) {
            return $denied;
        }

        $editingStaff = Staff::with(['account', 'pendingRoles', 'positions'])->findOrFail($id);
        $formData = array_merge(['data' => $editingStaff], $this->staffFormData());

        if ($request->boolean('overlay')) {
            return view('master::staff.edit-form', $formData);
        }

        $records = check_access('staff.index')
            ? $this->staffListRecords()
            : $this->staffListRecords((int) $editingStaff->id);

        return view('master::staff.index', array_merge($this->staffFormData(), [
            'records' => $records,
            'initialCreateOpen' => false,
            'initialEditOpen' => true,
            'initialEditReturnUrl' => route('staff.index'),
            'editingStaff' => $editingStaff,
        ]));
    }

    /**
     * Update the specified resource in storage.
     * @param Request $request
     * @param int $id
     * @return Renderable
     */
    public function update(Request $request, $id)
    {
        if ($denied = $this->requireAccess('staff.update')) {
            return $denied;
        }

        $target = Staff::findOrFail($id);
        abort_if(
            ! RoleMenu::actingAsAdministrator() && $this->isAdministratorStaff($target),
            403,
            'Hanya Administrator yang dapat mengubah data karyawan Administrator.'
        );
        abort_if(
            ! RoleMenu::actingAsAdministrator()
                && collect($this->accountIdsOf($target))->contains(fn ($account) => Delegation::accountExceedsActor($account)),
            403,
            'Akun karyawan ini punya izin atau cabang yang tidak Anda miliki, jadi hanya Administrator yang dapat mengubahnya.'
        );
        // Nobody but an Administrator decides their own access, so their own record keeps it as it is.
        $ownAccessLocked = ! RoleMenu::actingAsAdministrator() && $this->isOwnStaff($target);

        $rules = [
            'staff_name' => ['required', 'string', 'max:255'],
            'date_in' => ['required', 'date_format:Y-m-d'],
            'positions' => ['required', 'array', 'min:1'],
            'positions.*' => ['required', 'integer', 'distinct', 'exists:position,id'],
            'branch_id' => ['required', 'integer', Rule::in($this->availableBranchIds())],
            'role_ids' => ['required', 'array', 'min:1'],
            'role_ids.*' => ['required', 'integer', 'distinct', 'exists:role,id_role'],
        ];
        $validator = Validator::make($request->all(), $rules, $this->validationMessages());
        $this->guardAdministratorRole($validator, $request);
        if ($ownAccessLocked) {
            $this->guardOwnAccess($validator, $request, $target);
        } else {
            $this->guardDelegation($validator, $request, $target);
        }

        if ($validator->fails()) {
            // The list shows no messages; the edit form does, so go back to it open.
            return redirect()->route('staff.edit', $id)
                ->withErrors($validator)
                ->withInput($request->except(['account_password', 'password']));
        }

        $positionIds = $this->positionIds($request);

        try {
            DB::beginTransaction();
            $staff = Staff::findOrFail($id);
            $staff->name = $request->staff_name;
            $staff->date_in = $request->date_in;
            $staff->position_id = $positionIds[0];
            $staff->branch_id = $request->branch_id;
            $staff->updated_by = Auth::user()->id_user;
            $staff->save();
            $this->syncPositions($staff->id, $positionIds);
            $this->syncPendingRoles($staff->id, $request->input('role_ids', []));

            $accountId = User::withoutGlobalScope('is_aktif')
                ->where('staff_id', $staff->id)
                ->value('id_user');
            if ($accountId) {
                User::withoutGlobalScope('is_aktif')
                    ->where('id_user', $accountId)
                    ->update(['nm_user' => $staff->name]);
                if (! $ownAccessLocked) {
                    $this->syncAccountRoles((int) $accountId, $request->input('role_ids', []));
                    $this->syncAccountBranch((int) $accountId, (int) $staff->branch_id);
                }
            }

            DB::commit();
        } catch (Exception $e) {
            report($e);
            DB::rollback();
            report($e);
            return redirect()->route('staff.edit', $id)->withInput($request->except(['account_password', 'password']))
                ->with('error', 'Perubahan karyawan gagal disimpan karena kesalahan sistem. Isian Anda belum dihapus, silakan coba simpan lagi.');
        }

        return redirect('staff')->with('success', 'Update Staff berhasil');
    }

    /**
     * Remove the specified resource from storage.
     * @param int $id
     * @return Renderable
     */
    public function destroy($id)
    {
        if ($denied = $this->requireAccess('staff.destroy')) {
            return $denied;
        }

        try {
            DB::beginTransaction();
            $staff = Staff::findOrFail($id);
            if ($staff->image) {
                Storage::disk('public')->delete($staff->image);
            }
            $staff->delete();
            DB::commit();
            return response()->json([
                'success' => true,
                'message' => 'Data berhasil dihapus.',
            ]);
        } catch (\Exception $e) {
            report($e);
            DB::rollback();
            return response()->json([
                'success' => false,
                'message' => 'Gagal menghapus data: ' . $e->getMessage(),
            ], 500);
        }
    }

    public function get_data(Request $request)
    {
        $this->authorizeAccess('staff.index');

        // eager load relations supaya lebih efisien
        $data = Staff::with(['position', 'department'])
            ->orderBy('name', 'asc');

        return DataTables::of($data)
            ->addIndexColumn()
            ->addColumn('name', function ($item) {
                $colors      = ['warning', 'success', 'info', 'primary'];
                $color       = $colors[$item->id % count($colors)];
                $initial     = strtoupper(substr($item->name ?? '', 0, 1));
                $displayName = $item->name ?? '-';
                $email       = $item->email ?? '-';
                $contact     = $item->contact ?? '-';

                $avatarInner = '<div class="symbol-label fs-3 bg-light-' . $color . ' text-' . $color . '">' . e($initial) . '</div>';
                if ($item->image) {
                    $imageUrl    = asset('storage/' . $item->image);
                    $avatarInner = '<img src="' . $imageUrl . '" alt="' . e($displayName) . '" style="width: 50px; height: 50px; object-fit: cover;">';
                }

                $linkUrl = $item->image ? asset('storage/' . $item->image) : 'javascript:void(0)';
                $target  = $item->image ? 'target="_blank"' : '';

                return '<div class="d-flex align-items-center">
                        <div class="symbol symbol-circle symbol-50px overflow-hidden me-3 border">
                            <a href="' . $linkUrl . '" ' . $target . ' class="d-block w-100 h-100">
                                ' . $avatarInner . '
                            </a>
                        </div>
                        <div class="ms-5">
                            <a href="javascript:void(0)" class="text-gray-800 text-hover-primary fs-5 fw-bold">' . e($displayName) . '</a><br>
                            <span class="fs-7">' . e($email) . '</span>
                            <span class="fs-7">' . e($contact) . '</span>
                        </div>
                    </div>';
            })
            ->addColumn('date_in', function ($item) {
                return dateindo($item->date_in);
            })
            ->addColumn('position', function ($item) {
                // safe guard: cek relasi sebelum akses ->name
                $positionLabel = '<span class="badge badge-light-danger">Belum ada jabatan</span>';
                if ($item->position && $item->position->name) {
                    $positionLabel = '<span class="badge badge-light-primary">' . e($item->position->name) . '</span>';
                }

                $departmentLabel = '<span class="badge badge-light-danger">Belum ada departemen</span>';
                if ($item->department && $item->department->name) {
                    $departmentLabel = '<span class="badge badge-light-primary">' . e($item->department->name) . '</span>';
                }

                return $positionLabel . ' ' . $departmentLabel;
            })
            ->addColumn('action', function ($item) {
                $html = '
                <div class="dropstart">
                    <button class="btn btn-sm btn-light-primary dropdown-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false" title="Aksi">
                        <i class="bi bi-three-dots-vertical"></i>
                    </button>
                    <ul class="dropdown-menu p-1" style="min-width: 40px; z-index: 1050;">
                        <li>
                            <a class="dropdown-item" href="' . route('staff.show', $item->id) . '">
                                <i class="bi bi-eye"></i>
                            </a>
                        </li>
                        <li>
                            <a class="dropdown-item" href="' . route('staff.edit', $item->id) . '">
                                <i class="bi bi-pencil"></i>
                            </a>
                        </li>
                        <li>
                            <a class="dropdown-item text-primary d-flex justify-content-center" href="javascript:void(0)" onclick="deleteProduct(' . $item->id . ')">
                                <i class="bi bi-trash"></i>
                            </a>
                        </li>
                    </ul>
                </div>
            ';
                return $html;
            })
            ->rawColumns(['name', 'action', 'position'])
            ->make(true);
    }

    private function guardAdministratorRole($validator, Request $request): void
    {
        $validator->after(function ($validator) use ($request) {
            $roleIds = array_map('intval', (array) $request->input('role_ids', []));
            if (! RoleMenu::actingAsAdministrator() && in_array(RoleMenu::ADMINISTRATOR_ROLE_ID, $roleIds, true)) {
                $validator->errors()->add('role_ids', 'Hanya Administrator yang dapat memberikan template akses Administrator.');
            }
        });
    }

    /** A role or branch newly given to an employee may not go beyond the giver's own. What they already had may stay. */
    private function guardDelegation($validator, Request $request, ?Staff $staff): void
    {
        $validator->after(function ($validator) use ($request, $staff) {
            if (RoleMenu::actingAsAdministrator()) {
                return;
            }
            $kept = $staff ? DB::table('staff_role')->where('staff_id', $staff->id)->pluck('id_role')->map(fn ($id) => (int) $id)->all() : [];
            $added = array_values(array_diff(array_map('intval', (array) $request->input('role_ids', [])), $kept));
            if (Delegation::beyondActor(Delegation::permissionsOfRoles($added)) !== []) {
                $validator->errors()->add('role_ids', 'Anda hanya dapat memberikan template akses yang izinnya Anda miliki sendiri.');
            }
            $branch = (int) $request->input('branch_id');
            if (! ($staff && (int) $staff->branch_id === $branch) && Delegation::branchesBeyondActor([$branch]) !== []) {
                $validator->errors()->add('branch_id', 'Anda hanya dapat menempatkan karyawan di cabang Anda sendiri.');
            }
        });
    }

    private function guardOwnAccess($validator, Request $request, Staff $staff): void
    {
        $validator->after(function ($validator) use ($request, $staff) {
            $requested = collect((array) $request->input('role_ids', []))->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();
            $held = DB::table('role_user')->where('id_user', Auth::id())->pluck('id_role')
                ->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();
            if ($requested !== $held) {
                $validator->errors()->add('role_ids', 'Template akses akun sendiri tidak dapat diubah.');
            }
            if ((int) $request->input('branch_id') !== (int) $staff->branch_id) {
                $validator->errors()->add('branch_id', 'Cabang akun sendiri tidak dapat diubah.');
            }
        });
    }

    /** The accounts an employee record writes to. */
    private function accountIdsOf(Staff $staff): array
    {
        return User::withoutGlobalScope('is_aktif')->where('staff_id', $staff->id)->pluck('id_user')
            ->push($staff->user_id)->filter()->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    private function isOwnStaff(Staff $staff): bool
    {
        return (int) Auth::user()->staff_id === (int) $staff->id
            || in_array((int) Auth::id(), $this->accountIdsOf($staff), true);
    }

    private function isAdministratorStaff(Staff $staff): bool
    {
        return DB::table('staff_role')->where('staff_id', $staff->id)->where('id_role', RoleMenu::ADMINISTRATOR_ROLE_ID)->exists()
            || collect($this->accountIdsOf($staff))->contains(fn ($id) => RoleMenu::isPrivilegedAccount($id));
    }

    private function syncPendingRoles(int $staffId, array $roleIds): void
    {
        $roleIds = array_values(array_unique(array_map('intval', $roleIds)));
        DB::table('staff_role')->where('staff_id', $staffId)->delete();

        $now = now();
        DB::table('staff_role')->insert(array_map(fn ($roleId) => [
            'staff_id' => $staffId,
            'id_role' => $roleId,
            'created_at' => $now,
            'updated_at' => $now,
        ], $roleIds));
    }

    private function syncAccountRoles(int $userId, array $roleIds): void
    {
        $roleIds = array_values(array_unique(array_map('intval', $roleIds)));
        DB::table('role_user')->where('id_user', $userId)->delete();

        $now = now();
        DB::table('role_user')->insert(array_map(fn ($roleId) => [
            'id_user' => $userId,
            'id_role' => $roleId,
            'created_at' => $now,
            'updated_at' => $now,
        ], $roleIds));
    }

    private function syncAccountBranch(int $userId, int $branchId): void
    {
        DB::table('user_branch')->where('user_id', $userId)->delete();
        DB::table('user_branch')->insert(['user_id' => $userId, 'branch_id' => $branchId]);
    }

    private function staffListRecords(?int $onlyId = null)
    {
        $query = Staff::query()
            ->with(['department:id,name', 'position:id,name', 'positions:id,name', 'branch:id,name'])
            ->leftJoin('users as editor', 'editor.id_user', '=', 'staff.updated_by')
            ->select('staff.id', 'staff.name', 'staff.department_id', 'staff.position_id', 'staff.branch_id', 'staff.status', 'staff.date_in', 'staff.created_at', 'staff.updated_at', 'editor.nm_user as updated_by_name')
            ->orderByDesc('staff.id');

        if ($onlyId !== null) {
            $query->where('staff.id', $onlyId);
        }

        return $query->get()->each(function ($staff) {
            $staff->position_label = $this->positionLabel($staff->positions->pluck('name')->all()) ?: ($staff->position?->name ?: 'Belum diatur');
            $staff->branch_label = $staff->branch?->name ?: 'Belum diatur';

            if (!$staff->date_in) {
                $staff->tenure_label = 'Belum diatur';
                return;
            }

            $tenure = Carbon::parse($staff->date_in)->diff(Carbon::now());
            $parts = [];
            if ($tenure->y > 0) $parts[] = $tenure->y . ' Thn';
            if ($tenure->m > 0) $parts[] = $tenure->m . ' Bln';
            $staff->tenure_label = $parts ? implode(' ', $parts) : 'Baru bergabung';
        });
    }

    /** "A", "A & B", "A, B & C" — the way the reference lists several positions. */
    private function positionLabel(array $names): string
    {
        $names = array_values(array_filter(array_map('trim', $names)));
        if (count($names) <= 1) {
            return $names[0] ?? '';
        }
        $last = array_pop($names);

        return implode(', ', $names) . ' & ' . $last;
    }

    private function validationMessages(): array
    {
        return [
            'staff_name.required' => 'Nama Karyawan wajib diisi.',
            'date_in.required' => 'Tanggal Masuk wajib diisi.',
            'date_in.date_format' => 'Tanggal Masuk tidak valid. Pilih ulang dari kalender.',
            'branch_id.required' => 'Pilih Cabang.',
            'branch_id.in' => 'Cabang yang dipilih tidak valid.',
            'role_ids.required' => 'Pilih minimal satu Template Akses.',
            'positions.required' => 'Pilih minimal satu Jabatan.',
            'positions.min' => 'Pilih minimal satu Jabatan.',
            'positions.*.exists' => 'Jabatan yang dipilih tidak valid.',
            'positions.*.distinct' => 'Jabatan yang dipilih tidak boleh sama.',
        ];
    }

    /** @return array<int, int> the chosen position ids, main (first) position first */
    private function positionIds(Request $request): array
    {
        return collect($request->input('positions', []))->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    private function syncPositions(int $staffId, array $positionIds): void
    {
        $now = now();
        DB::table('staff_position')->where('staff_id', $staffId)->whereNotIn('position_id', $positionIds)->delete();
        foreach ($positionIds as $positionId) {
            DB::table('staff_position')->updateOrInsert(
                ['staff_id' => $staffId, 'position_id' => $positionId],
                ['updated_at' => $now, 'created_at' => $now]
            );
        }
    }

    private function staffFormData(): array
    {
        return [
            'positions' => Position::orderBy('name')->get(['id', 'name']),
            'branches' => Branch::orderBy('name')->get(['id', 'name']),
            'roles' => Role::orderBy('nm_role')->get(['id_role', 'nm_role']),
            'initialCreateOpen' => false,
        ];
    }

    private function availableBranchIds(): array
    {
        return Branch::query()->pluck('id')->map(fn ($id) => (int) $id)->all();
    }


    public function getStaff(Request $request)
    {
        $search = $request->get('search');

        $data = Staff::where('name', 'like', '%' . $search . '%')
            ->select('id', 'name');

        if ($request->has('type') && $request->type == 'kurir') {
            $data = $data->where('is_kurir', 1);
        }

        $data = $data->limit(10)->get();

        return response()->json($data);
    }
}
