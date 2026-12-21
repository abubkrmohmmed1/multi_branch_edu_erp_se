<?php

namespace App\Http\Controllers\Web;

use App\Services\Admissions\GuardianDirectory;
use App\Services\Admissions\StudentIdentity;
use App\Services\AuditLogger;
use App\Services\PermissionCatalog;
use App\Services\Portal\PortalActivation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

trait AdminStudentProfile
{
    public function showStudentProfile(Request $request, int $student, PortalActivation $portal): Response|RedirectResponse
    {
        if (! $user = $this->resolveAdminUser($request)) {
            return redirect('/admin/login');
        }
        $record = $this->profileRecord($user, $student);
        $canEdit = $this->mayManageStudentProfile($user);

        return response()->view('admin.student-profile', $this->viewData($request, $user, 'branches', [
            'student' => $record, 'canEdit' => $canEdit, 'portalRows' => $canEdit ? $portal->statuses($record) : [],
            'legacyPortal' => $canEdit && $record->guardian_id && PortalActivation::accounts((int) $record->id, (int) $record->guardian_id)->isNotEmpty(),
        ]))->header('Cache-Control', 'private, no-store');
    }

    public function updateStudentProfile(Request $request, int $student, GuardianDirectory $directory): RedirectResponse
    {
        if (! $user = $this->resolveAdminUser($request)) {
            return redirect('/admin/login');
        }
        $this->requireAdmission($user);
        $request->attributes->set('audit_logged', true); // Do not log raw national IDs from failed input.
        $this->profileRecord($user, $student);
        $input = $request->validate([
            'full_name' => ['required', 'string', 'min:4', 'max:180'],
            'student_national_id' => ['nullable', 'string', 'max:32'],
            'profile_version' => ['required', 'integer', 'min:0'],
        ]);
        $directory->locked(function () use ($user, $student, $request, $input) {
            $row = $this->profileRecord($user, $student, true);
            if ((int) $row->profile_version !== (int) $input['profile_version']) {
                throw ValidationException::withMessages(['profile_version' => 'في تعديل أحدث للسجل. افتح الملف من جديد قبل الحفظ.']);
            }
            $id = $row->student_national_id === ($input['student_national_id'] ?? null)
                ? $row->student_national_id : StudentIdentity::checked($input['student_national_id'] ?? null, $student);
            $fields = [];
            if ($row->full_name !== $input['full_name']) {
                $fields[] = 'full_name';
            }
            if ($row->student_national_id !== $id) {
                $fields[] = 'student_national_id';
            }
            if ($fields === []) {
                return;
            }
            DB::table('students')->where('id', $student)->update([
                'full_name' => $input['full_name'], 'student_national_id' => $id,
                'national_id_lookup' => GuardianDirectory::identity($id) ?: null,
                'updated_at' => now(), 'profile_version' => $row->profile_version + 1,
            ]);
            AuditLogger::logAction($request, 'student_profile_corrected', 'student', $student, ['fields' => $fields], (int) $row->branch_id);
        });

        return redirect()->route('admin.students.profile', ['student' => $student])->with('status_msg', 'تم حفظ بيانات الطالب.');
    }

    public function changeStudentPortal(Request $request, int $student, string $recipient, PortalActivation $portal, GuardianDirectory $directory): JsonResponse
    {
        $user = $this->resolveAdminUser($request);
        $this->requireAdmission($user);
        $request->attributes->set('audit_logged', true);
        $input = $request->validate([
            'action' => ['required', 'in:prepare,cancel,revoke'],
            'guardian_id' => ['nullable', 'integer', 'min:1'],
            'confirmed' => ['accepted'],
        ]);
        $linkBase = rtrim((string) config('app.url'), '/').route('portal.activate', [], false);
        abort_if(app()->isProduction() && parse_url($linkBase, PHP_URL_SCHEME) !== 'https', 503, 'رابط المؤسسة الآمن غير مهيأ.');
        $token = $directory->locked(function () use ($request, $portal, $user, $student, $recipient, $input) {
            return $portal->staffAction($request, $this->profileRecord($user, $student, true), $user, $recipient, $input['action'],
                isset($input['guardian_id']) ? (int) $input['guardian_id'] : null);
        });

        return response()->json($token ? ['activation_url' => $linkBase.'#'.$token] : ['updated' => true])
            ->header('Cache-Control', 'private, no-store');
    }

    private function mayManageStudentProfile(object $user): bool
    {
        return ($user->branch_id !== null || $user->role === 'super_admin')
            && in_array('students.admit', PermissionCatalog::permissionsForRole($user->role), true);
    }

    private function profileRecord(object $user, int $student, bool $lock = false): object
    {
        abort_unless($user->branch_id !== null || $this->isGlobalScope($user), 403);
        abort_unless($this->mayManageStudentProfile($user) || in_array('students.view', PermissionCatalog::permissionsForRole($user->role), true), 403);
        $record = DB::table('students')->when($lock, fn ($q) => $q->lockForUpdate())->find($student);
        abort_unless($record, 404);
        $this->assertBranchAccess($user, (int) $record->branch_id);
        $record->branch_name = DB::table('branches')->where('id', $record->branch_id)->value('name');

        return $record;
    }
}
