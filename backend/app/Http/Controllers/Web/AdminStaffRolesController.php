<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Services\StaffRoles;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** تغطية الأدوار الأساسية وإسنادها المسمّى لكل فرع. */
class AdminStaffRolesController extends Controller
{
    /** إسناد دور لموظف موجود. */
    public function assign(Request $request, StaffRoles $roles): RedirectResponse
    {
        $user = $this->staffUser($request);
        if (! $user) {
            return redirect('/admin/login');
        }
        // الاختيارين بيوصلوا فاضيين لما ما يتحددش نطاق، فبنشيل الفاضي قبل التحقق
        // بدل ما يرفضه integer، وبناخد نطاق النوع المختار بس (مرحلة أو صف) مش الاتنين مع بعض.
        $request->merge(['scope_ids' => $this->scopeIds($request)]);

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

        return redirect()->back()->with('status_msg', 'تم إسناد الدور وتسجيله في سجل التدقيق.');
    }

    /** تغطية دور بشخص ما عندوش حساب: إنشاء الحساب وإسناد الدور في خطوة واحدة. */
    public function assignNew(Request $request, StaffRoles $roles): RedirectResponse
    {
        $user = $this->staffUser($request);
        if (! $user) {
            return redirect('/admin/login');
        }
        $data = $request->validate([
            'branch_id' => ['required', 'integer'],
            'name' => ['required', 'string', 'min:3', 'max:150'],
            'email' => ['required', 'email', 'max:150'],
            'role_code' => ['required', 'string', 'max:48'],
            'note' => ['nullable', 'string', 'max:190'],
        ]);

        $roles->createHolder(
            $request,
            $user,
            (int) $data['branch_id'],
            (string) $data['name'],
            (string) $data['email'],
            (string) $data['role_code'],
            'branch',
            [],
            $data['note'] ?? null
        );

        return redirect()->back()->with('status_msg', 'اتعمل حساب جديد واتسند ليه الدور، واتسجل في سجل التدقيق.');
    }

    /** المدير نفسه بيغطي الدور مؤقتاً بدل ما يفضل ناقص. */
    public function assignSelf(Request $request, StaffRoles $roles): RedirectResponse
    {
        $user = $this->staffUser($request);
        if (! $user) {
            return redirect('/admin/login');
        }
        $data = $request->validate([
            'branch_id' => ['required', 'integer'],
            'role_code' => ['required', 'string', 'max:48'],
        ]);

        $roles->assign(
            $request,
            $user,
            (int) $user->id,
            (int) $data['branch_id'],
            (string) $data['role_code'],
            'branch',
            [],
            'تغطية مؤقتة: المدير بقوم بالدور لحد ما يتعيّن شخص متخصص.'
        );

        return redirect()->back()->with('status_msg', 'اتسند الدور ليك واتسجل في سجل التدقيق.');
    }

    public function revoke(Request $request, int $assignment, StaffRoles $roles): RedirectResponse
    {
        $user = $this->staffUser($request);
        if (! $user) {
            return redirect('/admin/login');
        }
        $roles->revoke($request, $user, $assignment);

        return redirect()->back()->with('status_msg', 'تم سحب الإسناد وتسجيله في سجل التدقيق.');
    }

    /**
     * نطاق الإسناد زي ما المستخدم اختاره: المرحلة لما النوع مرحلة، الصف لما النوع صف،
     * والفاضي بيتشال قبل التحقق.
     */
    private function scopeIds(Request $request): array
    {
        $scopeType = (string) $request->input('scope_type', 'branch');
        if ($scopeType !== 'stage' && $scopeType !== 'grade') {
            return [];
        }

        $field = $scopeType === 'stage' ? 'scope_stage_id' : 'scope_grade_id';
        $ids = array_key_exists($field, $request->all())
            ? [$request->input($field)]
            : (array) $request->input('scope_ids', []);

        return array_values(array_filter($ids, static fn ($id) => $id !== null && $id !== ''));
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
