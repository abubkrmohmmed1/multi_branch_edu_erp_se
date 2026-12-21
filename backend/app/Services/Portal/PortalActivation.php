<?php

namespace App\Services\Portal;

use App\Services\Admissions\GuardianDirectory;
use App\Services\AuditLogger;
use App\Services\PermissionCatalog;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class PortalActivation
{
    public const RECIPIENTS = ['student' => 'الطالب', 'father' => 'الأب', 'mother' => 'الأم'];

    public static function available(string $recipient): bool
    {
        $feature = $recipient === 'student' ? 'student_portal' : 'guardian_portal';

        return (PermissionCatalog::addonFeatures()[$feature] ?? true) === true;
    }

    public static function parent(int $student, string $recipient): ?object
    {
        return DB::table('student_guardian_links as l')->join('guardians as g', 'l.guardian_id', '=', 'g.id')
            ->where(['l.student_id' => $student, 'l.relationship' => $recipient, 'l.verified' => true])
            ->first(['g.id', 'g.full_name']);
    }

    public static function accounts(int $student, ?int $guardian): Collection
    {
        return DB::table('users')->where($guardian ? 'guardian_id' : 'student_id', $guardian ?: $student)
            ->limit(2)->get(['id', 'email', 'role']);
    }

    public function statuses(object $student): array
    {
        $rows = [];
        foreach (self::RECIPIENTS as $recipient => $label) {
            $isStudent = $recipient === 'student';
            $parent = $isStudent ? null : self::parent((int) $student->id, $recipient);
            $id = $parent?->id;
            $hasTarget = $isStudent || $id;
            $accounts = $hasTarget ? self::accounts((int) $student->id, $id) : collect();
            $conflict = $accounts->count() > 1 || ($accounts->count() === 1 && $accounts->first()->role !== ($isStudent ? 'student' : 'guardian'));
            $legacy = ! $conflict && $id && (int) $student->guardian_id === (int) $id && $accounts->isNotEmpty();
            $enabled = $legacy || (! $conflict && $accounts->count() === 1 && ($isStudent || DB::table('guardian_portal_grants')
                ->where(['student_id' => $student->id, 'guardian_id' => $id, 'user_id' => $accounts->first()->id])->exists()));
            $pending = ! $enabled && $accounts->isEmpty() && $hasTarget && DB::table('portal_activations')
                ->where(['student_id' => $student->id, 'recipient' => $recipient, 'guardian_id' => $id, 'branch_id' => $student->branch_id])
                ->where('expires_at', '>', now())->exists();
            $rows[$recipient] = [
                'label' => $label, 'name' => $isStudent ? $student->full_name : $parent?->full_name,
                'state' => ! $hasTarget ? 'unverified' : ($enabled ? 'enabled' : ($conflict ? 'ambiguous' : ($pending ? 'pending' : ($accounts->isNotEmpty() ? 'existing' : 'none')))),
                'effective' => self::available($recipient), 'revocable' => $enabled && ! $isStudent && ! $legacy,
                'guardianId' => $id,
            ];
        }

        return $rows;
    }

    /** Runs with directory and student locks held. */
    public function staffAction(Request $request, object $student, object $actor, string $recipient, string $action, ?int $expectedGuardian): ?string
    {
        $studentId = (int) $student->id;
        $branch = (int) $student->branch_id;
        $parent = $recipient === 'student' ? null : self::parent($studentId, $recipient);
        $guardian = $parent ? (int) $parent->id : null;
        abort_if($recipient !== 'student' && (! $guardian || $guardian !== $expectedGuardian), 409, 'اتغيّرت بيانات ولي الأمر. افتح الملف وراجع الصلة من جديد.');
        $pending = DB::table('portal_activations')->where(['student_id' => $studentId, 'recipient' => $recipient]);
        $grant = DB::table('guardian_portal_grants')->where(['student_id' => $studentId, 'guardian_id' => $guardian]);
        $payload = ['recipient' => $recipient, 'guardian_id' => $guardian];
        if ($action === 'cancel') {
            if ($pending->delete()) {
                AuditLogger::logAction($request, 'portal_activation_cancelled', 'student', $studentId, $payload, $branch);
            }

            return null;
        }
        if ($action === 'revoke') {
            abort_if(! $guardian || $guardian === (int) $student->guardian_id, 409, 'الوصول القديم لا يتغيّر من هنا.');
            if ($grant->delete()) {
                AuditLogger::logAction($request, 'guardian_portal_access_revoked', 'student', $studentId, $payload, $branch);
            }

            return null;
        }
        abort_unless(self::available($recipient), 403, 'البوابة غير مفعّلة في الباقة الحالية.');
        $accounts = self::accounts($studentId, $guardian);
        abort_if($accounts->count() > 1 || ($accounts->count() === 1 && $accounts->first()->role !== ($guardian ? 'guardian' : 'student')), 409, 'في أكتر من حساب لهذا الشخص. راجع الحسابات قبل المتابعة.');
        if ($account = $accounts->first()) {
            if ($guardian && $guardian !== (int) $student->guardian_id) {
                $this->grant($studentId, $guardian, (int) $account->id, (int) $actor->id);
                AuditLogger::logAction($request, 'guardian_portal_access_granted', 'student', $studentId, $payload, $branch);
            }
            $pending->delete();

            return null;
        }
        $token = Str::random(64);
        DB::table('portal_activations')->updateOrInsert(['student_id' => $studentId, 'recipient' => $recipient], [
            'guardian_id' => $guardian, 'branch_id' => $branch, 'token_hash' => hash('sha256', $token),
            'issued_by' => $actor->id, 'created_at' => now(), 'expires_at' => now()->addHours(48),
        ]);
        AuditLogger::logAction($request, 'portal_activation_issued', 'student', $studentId, $payload, $branch);

        return $token;
    }

    public function redeem(Request $request, GuardianDirectory $directory, string $token, string $password): ?string
    {
        $digest = hash('sha256', $token);
        if (! DB::table('portal_activations')->where('token_hash', $digest)->where('expires_at', '>', now())->exists()) {
            return null;
        }

        return $directory->locked(function () use ($request, $digest, $password) {
            $invite = DB::table('portal_activations')->where('token_hash', $digest)->where('expires_at', '>', now())->first();
            if (! $invite || ! self::available($invite->recipient)) {
                return null;
            }
            $student = DB::table('students')->lockForUpdate()->find($invite->student_id);
            if (! $student || (int) $student->branch_id !== (int) $invite->branch_id) {
                return null;
            }
            $isStudent = $invite->recipient === 'student';
            $parent = $isStudent ? null : self::parent((int) $student->id, $invite->recipient);
            $guardian = $parent ? (int) $parent->id : null;
            if ((! $isStudent && (! $guardian || $guardian !== (int) $invite->guardian_id)) || self::accounts((int) $student->id, $guardian)->isNotEmpty()) {
                return null; // Never use an activation link to reset an existing account.
            }
            if ($parent) {
                $username = PortalUsername::guardian($parent->full_name, random_int(1000, 9999));
                if ($username === null) {
                    return null;
                }
                $email = $username.PortalUsername::LOGIN_SUFFIX;
            } else {
                do {
                    $username = 'm'.random_int(10000000, 99999999);
                    $email = $username.PortalUsername::LOGIN_SUFFIX;
                } while (DB::table('users')->where('email', $email)->exists());
            }
            $user = DB::table('users')->insertGetId([
                'name' => $parent?->full_name ?? $student->full_name, 'email' => $email,
                'password' => Hash::make($password), 'role' => $isStudent ? 'student' : 'guardian',
                'branch_id' => $student->branch_id, 'student_id' => $isStudent ? $student->id : null, 'guardian_id' => $guardian,
                'must_change_password' => false, 'created_at' => now(), 'updated_at' => now(),
            ]);
            if ($guardian) {
                $this->grant((int) $student->id, $guardian, $user, (int) $invite->issued_by);
            }
            DB::table('portal_activations')->where('token_hash', $digest)->delete();
            AuditLogger::logAction($request, 'portal_activation_completed', 'student', (int) $student->id,
                ['recipient' => $invite->recipient, 'issued_by' => $invite->issued_by], (int) $student->branch_id,
                ['id' => $user, 'role' => $isStudent ? 'student' : 'guardian']);

            return $username;
        });
    }

    private function grant(int $student, int $guardian, int $user, int $actor): void
    {
        DB::table('guardian_portal_grants')->updateOrInsert(['student_id' => $student, 'guardian_id' => $guardian], [
            'user_id' => $user, 'granted_by' => $actor, 'created_at' => now(),
        ]);
    }
}
