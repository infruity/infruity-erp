<?php

namespace App\Http\Middleware;

use App\Models\RoleMenu;
use Closure;
use Illuminate\Http\Request;

/**
 * Every DELETE request (a real DELETE or a form/ajax _method=DELETE) is refused for a signed-in account that is neither
 * the master account nor acting as an Administrator. The buttons are hidden through RoleMenu::checkAccess; this keeps a
 * hand-made request out too.
 */
class DeleteOnlyForMaster
{
    public function handle(Request $request, Closure $next)
    {
        // Trial mode opens deleting a sale, and only that, to other accounts (see config/features.php).
        $trialSale = config('features.pos_trial_full_delete') && $request->routeIs('pos.destroy');

        if (! $trialSale && $request->isMethod('DELETE') && $request->user() && ! RoleMenu::mayDelete()) {
            $message = 'Hanya akun master atau Administrator yang dapat menghapus data.';

            if ($request->expectsJson() || $request->ajax()) {
                return response()->json(['success' => false, 'message' => $message], 403);
            }

            return back()->with('error', $message);
        }

        return $next($request);
    }
}
