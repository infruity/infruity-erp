<?php

namespace Modules\Master\Entities;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Modules\Master\Entities\Branch;
use App\Models\RoleMenu;

class UserBranch extends Model
{
    use HasFactory;

    protected $table = 'user_branch';
    protected $fillable = [
        'user_id',
        'branch_id',
    ];

    public function branch()
    {
        return $this->belongsTo(Branch::class, 'branch_id');
    }

    /** Branch ids the account is bound to in user_branch (any role, Administrator included). */
    public static function boundBranchIds(): array
    {
        $user = auth()->user();
        if (! $user) {
            return [];
        }

        return array_map('intval', self::where('user_id', $user->id_user)->pluck('branch_id')->toArray());
    }

    /**
     * An Administrator that is bound to no branch at all keeps seeing every branch,
     * so a half-configured account is not locked out. Everybody else sees only their own.
     */
    public static function isUnrestricted(): bool
    {
        return auth()->check()
            && RoleMenu::currentRoleId() === 1
            && self::boundBranchIds() === [];
    }

    /** True when the account may see every existing branch (unrestricted, or bound to all of them). */
    public static function seesAllBranches(): bool
    {
        if (! auth()->check()) {
            return false;
        }
        if (self::isUnrestricted()) {
            return true;
        }
        $all = Branch::query()->withoutGlobalScope('userBranch')->pluck('id')->map(fn ($id) => (int) $id)->all();

        return $all !== [] && array_diff($all, self::boundBranchIds()) === [];
    }

    public static function getUserBranch()
    {
        if (! auth()->check()) {
            return [];
        }

        if (self::isUnrestricted()) {
            return Branch::query()
                ->withoutGlobalScope('userBranch')
                ->pluck('id')
                ->toArray();
        }

        return self::boundBranchIds();
    }
}
