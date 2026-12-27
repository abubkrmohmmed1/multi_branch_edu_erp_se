<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Services\PermissionCatalog;
use App\Services\StaffRoles;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/** تغطية الأدوار الأساسية وإسنادها المسمّى لكل فرع. */
class AdminStaffRolesController extends Controller
{
    public function index(Request $request, StaffRoles $roles): View|RedirectResponse
    {
        $user = $this->staffUser($request);
        if (! $user) {
            return redirect('/admin/login');
        }
        PermissionCatalog::ensureDefaultsSeeded();

        $isGlobal = (string) $user->role === 'super_admin';
        $branches = DB::table('branches')
            ->when(! $isGlobal && $user->branch_id !== null, fn ($q) => $q->where('id', $user->branch_id))
            ->orderBy('id')
            ->get(['id', 'name']);

        $branchId = (int) ($request->input('branch_id') ?? $user->branch_id ?? ($branches->first()->id ?? 0));
        $canAssign = $roles->canAssign($user, $branchId ?: null, 'exam_office');
        abort_unless($canAssign || $isGlobal, 403, 'شاشة الأدوار متاحة للمدير العام أو مدير الفرع.');

        $staff = DB::table('users')
            ->when($branchId > 0, fn ($q) => $q->where('branch_id', $branchId))
            ->whereNotIn('role', ['student', 'guardian'])
            ->orderBy('name')
            ->get(['id', 'name', 'email', 'role', 'branch_id']);

        $assignments = DB::table('staff_role_assignments as a')
            ->join('users as u', 'u.id', '=', 'a.user_id')
            ->leftJoin('branches as b', 'b.id', '=', 'a.branch_id')
            ->whereNull('a.revoked_at')
            ->when($branchId > 0, fn ($q) => $q->where('a.branch_id', $branchId))
            ->orderByDesc('a.id')
            ->get(['a.id', 'a.user_id', 'a.role_code', 'a.scope_type', 'a.branch_id', 'a.note', 'a.created_at', 'u.name as user_name', 'b.name as branch_name']);

        $scopeLabels = [];
        $scopeRows = DB::table('staff_role_assignment_scopes as s')
            ->leftJoin('academic_stages as st', 'st.id', '=', 's.stage_id')
            ->leftJoin('grade_levels as g', 'g.id', '=', 's.grade_id')
            ->whereIn('s.assignment_id', $assignments->pluck('id')->all() ?: [0])
            ->get(['s.assignment_id', 'st.name as stage_name', 'g.name as grade_name']);
        foreach ($scopeRows as $row) {
            $label = $row->stage_name ?? $row->grade_name;
            if ($label !== null) {
                $scopeLabels[(int) $row->assignment_id][] = (string) $label;
            }
        }

        $roleOptions = DB::table('erp_roles')
            ->where('scope', '!=', 'portal')
            ->orderBy('id')
            ->get(['code', 'display_name_ar']);

        return view('admin.staff-roles', [
            'adminUser' => $user,
            'branches' => $branches,
            'branchId' => $branchId,
            'staff' => $staff,
            'assignments' => $assignments,
            'scopeLabels' => $scopeLabels,
            'coverage' => $roles->coverage($branchId ?: null),
            'roleOptions' => $roleOptions,
            'coreRoles' => StaffRoles::CORE_ROLES,
            'scopeTypes' => StaffRoles::SCOPE_TYPES,
            'stages' => DB::table('academic_stages')->orderBy('id')->get(['id', 'name']),
            'grades' => DB::table('grade_levels')->orderBy('id')->limit(300)->get(['id', 'name']),
            'canAssign' => $canAssign,
        ])->with('activeNav', 'institution');
    }

    public function assign(Request $request, StaffRoles $roles): RedirectResponse
    {
        $user = $this->staffUser($request);
        if (! $user) {
            return redirect('/admin/login');
        }
        $data = $request->validate([
            'user_id' => ['required', 'integer'],
            'branch_id' => ['nullable', 'integer'],
            'role_code' => ['required', 'string', 'max:48'],
            'scope_type' => ['nullable', 'string', 'in:branch,stage,grade'],
            'scope_ids' => ['nullable', 'array'],
            'scope_ids.*' => ['integer'],
            'note' => ['nullable', 'string', 'max:190'],
        ]);

        $roles->assign(
            $request,
            $user,
            (int) $data['user_id'],
            isset($data['branch_id']) && $data['branch_id'] !== null ? (int) $data['branch_id'] : null,
            (string) $data['role_code'],
            (string) ($data['scope_type'] ?? 'branch'),
            $data['scope_ids'] ?? [],
            $data['note'] ?? null
        );

        return redirect()->back()->with('success_msg', 'تم إسناد الدور وتسجيله في سجل التدقيق.');
    }

    public function revoke(Request $request, int $assignment, StaffRoles $roles): RedirectResponse
    {
        $user = $this->staffUser($request);
        if (! $user) {
            return redirect('/admin/login');
        }
        $roles->revoke($request, $user, $assignment);

        return redirect()->back()->with('success_msg', 'تم سحب الإسناد وتسجيله في سجل التدقيق.');
    }

    private function staffUser(Request $request): ?object
    {
        $id = (int) $request->session()->get('admin_user_id', 0);
        if ($id <= 0) {
            return null;
        }

        return DB::table('users')->where('id', $id)->first();
    }
}
