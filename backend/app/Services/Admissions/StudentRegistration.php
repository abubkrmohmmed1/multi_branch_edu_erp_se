<?php

namespace App\Services\Admissions;

use App\Services\PermissionCatalog;
use App\Services\Academics\Enrollment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class StudentRegistration
{
    public const MISSING_PARENT_REASONS = ['deceased' => 'متوفي', 'separated' => 'منفصلين', 'other' => 'أخرى'];

    public function __construct(private GuardianDirectory $guardians) {}

    public static function rules(): array
    {
        $rules = [
            'branch_id' => ['required', 'integer', 'exists:branches,id'],
            'full_name' => ['required', 'string', 'min:4', 'max:180'],
            'student_national_id' => ['nullable', 'string', 'min:6', 'max:32'],
            'grade_level' => ['required', 'string', 'max:80'],
            'request_key' => ['required', 'uuid'],
            'academic_section_id' => ['nullable', 'integer', 'min:1'],
            'parents' => ['required', 'array:father,mother'],
        ];
        foreach (['father', 'mother'] as $parent) {
            $key = 'parents.'.$parent;
            $rules[$key] = ['required', 'array:mode,token,name,national_id,phone,email,country,complete_phone,reason_choice,reason'];
            $rules[$key.'.mode'] = ['required', 'in:existing,new,unavailable'];
            $rules[$key.'.token'] = ['nullable', 'required_if:'.$key.'.mode,existing', 'string', 'max:1200'];
            $rules[$key.'.name'] = ['nullable', 'required_if:'.$key.'.mode,new', 'string', 'max:180'];
            $rules[$key.'.national_id'] = ['nullable', 'string', 'max:32'];
            $rules[$key.'.phone'] = ['nullable', 'string', 'max:30'];
            $rules[$key.'.email'] = ['nullable', 'email', 'max:150'];
            $rules[$key.'.country'] = ['nullable', 'regex:/\A[A-Z]{2}\z/'];
            $rules[$key.'.complete_phone'] = ['nullable', 'boolean'];
            $rules[$key.'.reason_choice'] = ['exclude_unless:'.$key.'.mode,unavailable', 'required', 'in:'.implode(',', array_keys(self::MISSING_PARENT_REASONS))];
            $rules[$key.'.reason'] = ['exclude_unless:'.$key.'.reason_choice,other', 'required', 'string', 'min:2', 'max:180'];
        }
        return $rules;
    }

    public static function searchRules(): array
    {
        return ['branch_id' => ['required', 'integer', 'exists:branches,id'], 'query' => ['required', 'string', 'max:180'],
            'kind' => ['required', 'in:name,email,identity,phone'], 'country' => ['nullable', 'regex:/\A[A-Z]{2}\z/']];
    }

    public function register(array $input, int $actor): array
    {
        $branch = (int) $input['branch_id'];
        $key = strtolower($input['request_key']);
        $work = fn () => $this->guardians->locked(function () use ($input, $actor, $branch, $key) {
            $studentNationalId = GuardianDirectory::identity($input['student_national_id'] ?? null);
            $fingerprint = $input['parents'];
            ksort($fingerprint);
            foreach ($fingerprint as &$fields) { ksort($fields); }
            unset($fields);
            $values = [$branch, $input['full_name'], $studentNationalId, $input['grade_level'], $fingerprint];
            if (isset($input['academic_section_id'])) $values[] = (int) $input['academic_section_id'];
            $hash = hash('sha256', json_encode($values, JSON_THROW_ON_ERROR));
            $prior = DB::table('student_admission_requests')->where(['actor_id' => $actor, 'request_key' => $key])->first();
            if ($prior) {
                if ($prior->payload_hash !== $hash) {
                    $this->invalid('request_key', 'تم استعمال مفتاح التسجيل لبيانات مختلفة. افتح نموذجاً جديداً قبل تسجيل طالب آخر.');
                }
                abort_unless(DB::table('students')->where(['id' => $prior->student_id, 'branch_id' => $branch])->exists(), 409, 'انتقل الطالب إلى فرع آخر بعد التسجيل. لا يُنشأ تسجيل جديد عند إعادة المحاولة.');
                return $this->result((int) $prior->student_id, false);
            }
            $plans = [];
            foreach (['father', 'mother'] as $role) {
                $value = $input['parents'][$role];
                $plan = ['mode' => $value['mode']];
                if ($value['mode'] === 'existing') {
                    $plan['guardian'] = $this->guardians->selected($value['token'], $actor, $branch);
                    $plan['phone'] = ! empty($value['complete_phone']) ? ($value['phone'] ?? '') : null;
                } elseif ($value['mode'] === 'new') {
                    foreach (['name', 'national_id', 'phone', 'email', 'country'] as $field) {
                        $plan[$field] = $value[$field] ?? null;
                    }
                } else {
                    $plan['reason_choice'] = $value['reason_choice'];
                    $plan['reason'] = $value['reason_choice'] === 'other' ? $value['reason'] : self::MISSING_PARENT_REASONS[$value['reason_choice']];
                }
                $plans[$role] = $plan;
            }
            abort_unless(DB::table('branches')->where(['id' => $branch, 'is_active' => true])->exists(), 422, 'اختر فرعاً نشطاً للتسجيل.');
            if (collect($plans)->every(fn ($plan) => $plan['mode'] === 'unavailable')) {
                $this->invalid('parents', 'يجب تسجيل أحد الوالدين على الأقل قبل حفظ التسجيل.');
            }
            if ($error = PermissionCatalog::checkStudentQuotaError()) {
                abort(403, $error);
            }
            if ($studentNationalId !== null && DB::table('students')->where('student_national_id', $studentNationalId)->exists()) {
                $this->invalid('student_national_id', 'الرقم الوطني للطالب موجود بالفعل. راجع التسجيل السابق.');
            }
            $now = now();
            $id = DB::table('students')->insertGetId(['branch_id' => $branch, 'guardian_id' => null,
                'academic_code' => 'STU-'.$now->format('y').'-'.strtoupper(Str::random(12)), 'full_name' => $input['full_name'],
                'student_national_id' => $studentNationalId, 'grade_level' => $input['grade_level'], 'status' => 'active',
                'sibling_discount_percent' => 0, 'created_at' => $now, 'updated_at' => $now]);
            $linked = [];
            foreach ($plans as $role => $plan) {
                if ($plan['mode'] === 'unavailable') {
                    DB::table('student_parent_exceptions')->insert(['student_id' => $id, 'relationship' => $role, 'reason_code' => $plan['reason_choice'], 'reason' => $plan['reason'], 'recorded_by' => $actor]);
                    continue;
                }
                $guardian = $plan['guardian'] ?? $this->guardians->create($plan);
                if (in_array((int) $guardian->id, $linked, true)) {
                    $this->invalid('parents', 'لا يمكن اختيار الملف نفسه للأب والأم. راجع الصلتين.');
                }
                if ($plan['mode'] === 'existing' && isset($plan['phone'])) {
                    $this->guardians->completePhone($guardian, $plan['phone']);
                    $this->audit($branch, $actor, 'guardian_phone_completion_confirmed', $id, ['relationship' => $role, 'guardian_id' => $guardian->id]);
                }
                $linked[] = (int) $guardian->id;
                DB::table('student_guardian_links')->insert(['student_id' => $id, 'guardian_id' => $guardian->id, 'relationship' => $role,
                    'verified' => true, 'created_at' => $now, 'updated_at' => $now]);
            }
            DB::table('student_admission_requests')->insert(['actor_id' => $actor, 'request_key' => $key, 'payload_hash' => $hash, 'student_id' => $id]);
            if (isset($input['academic_section_id'])) {
                app(Enrollment::class)->place($branch, $id, (int) $input['academic_section_id'], Enrollment::today(), $actor);
            }
            $this->audit($branch, $actor, 'student_registered_with_parent_links', $id, ['parent_count' => count($linked), 'exception_count' => 2 - count($linked)]);
            return $this->result($id, true);
        });
        return isset($input['academic_section_id']) ? app(Enrollment::class)->atomic($work) : $work();
    }

    public function verifyLegacy(int $id, int $branch, int $actor, string $role): void
    {
        $this->guardians->locked(function () use ($id, $branch, $actor, $role) {
            $student = DB::table('students')->where(['id' => $id, 'branch_id' => $branch])->lockForUpdate()->first();
            abort_unless($student, 404);
            $link = DB::table('student_guardian_links')->where(['student_id' => $id, 'relationship' => 'legacy'])->first();
            if (! $link || DB::table('student_guardian_links')->where(['student_id' => $id, 'relationship' => $role])->exists()) {
                $this->invalid('relationship', 'لا يوجد رابط قديم قابل للتأكيد بهذه الصلة.');
            }
            $guardian = DB::table('guardians')->find($link->guardian_id);
            if ($this->guardians->hasConflictingIdentity($guardian)) {
                $this->invalid('relationship', 'لا يمكن تأكيد هذا الرابط قبل مراجعة تكرار الرقم الوطني.');
            }
            DB::table('student_guardian_links')->where(['student_id' => $id, 'relationship' => 'legacy'])->update(['relationship' => $role, 'verified' => true, 'updated_at' => now()]);
            $this->audit($branch, $actor, 'legacy_guardian_relationship_verified', $id, ['relationship' => $role, 'guardian_id' => $guardian->id]);
        });
    }

    private function result(int $student, bool $created): array
    {
        return ['student_id' => $student, 'created' => $created, 'academic_code' => DB::table('students')->where('id', $student)->value('academic_code'),
            'has_siblings' => app(SiblingPresence::class)->forStudent($student)];
    }

    private function audit(int $branch, int $actor, string $action, int $student, array $payload): void
    {
        DB::table('audit_logs')->insert(['branch_id' => $branch, 'user_id' => $actor, 'action' => $action, 'entity_type' => 'student', 'entity_id' => $student,
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR), 'created_at' => now()]);
    }

    private function invalid(string $key, string $message): never
    {
        throw ValidationException::withMessages([$key => $message]);
    }
}
