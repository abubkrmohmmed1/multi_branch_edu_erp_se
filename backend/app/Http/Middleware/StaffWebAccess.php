<?php

namespace App\Http\Middleware;

use App\Services\StaffCredentials;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

final class StaffWebAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        $id = $request->session()->get('admin_user_id');
        $user = $id ? DB::table('users')->where('id', $id)->first() : null;
        if (! $user) {
            return $next($request);
        }
        if ((int) $request->session()->get('admin_auth_version', 1) !== (int) $user->auth_version || StaffCredentials::expired($user)) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect('/admin/login');
        }
        $staffRoles = app(\App\Services\StaffRoles::class);
        $activeRole = $staffRoles->activeRole($user, $request->session()->get('admin_active_role'));
        if ($request->session()->get('admin_active_role') !== $activeRole) {
            $request->session()->put('admin_active_role', $activeRole);
        }
        $route = $request->route();
        if (StaffCredentials::resetRequired($user) && ! $route->named('admin.staff.password', 'admin.staff.password.store', 'admin.staff.logout')) {
            return redirect()->route('admin.staff.password')->header('Cache-Control', 'private, no-store');
        }
        if ($activeRole === 'teacher' && ! $route->named('admin.teacher.home', 'admin.teacher.roster', 'admin.teacher.tools.*', 'admin.teacher.schedule.*', 'admin.teacher.results.*', 'admin.teacher.learning.*', 'admin.teacher.cover.*', 'admin.attendance-duty.*', 'admin.active-role', 'admin.staff.password', 'admin.staff.password.store', 'admin.staff.logout', 'admin.staff.login', 'admin.staff.login.store')) {
            abort(403);
        }

        return $next($request);
    }
}
