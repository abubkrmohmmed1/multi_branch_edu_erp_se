<?php

use App\Services\AuditLogger;
use App\Services\StaffCredentials;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('staff:link-teacher {user_id} {employee_id}', function () {
    $user = DB::table('users')->find($this->argument('user_id'));
    $employee = DB::table('employees')->find($this->argument('employee_id'));
    $eligible = fn ($u, $e) => $u && $e && $u->role === 'teacher' && $e->role_code === 'teacher'
        && $e->status === 'active' && (int) $u->branch_id === (int) $e->branch_id
        && ! $u->employee_id && ! DB::table('users')->where('employee_id', $e->id)->exists();
    $link = false;
    if ($eligible($user, $employee)) {
        $this->line("Account: {$user->name} <{$user->email}> (ID {$user->id})");
        $this->line("Employee: {$employee->full_name} ({$employee->employee_code}, ID {$employee->id}), branch {$employee->branch_id}");
        if ($this->confirm('Have you verified both records are the same person? Link now?')) {
            $link = DB::transaction(function () use ($user, $employee, $eligible): bool {
                $currentUser = DB::table('users')->lockForUpdate()->find($user->id);
                $currentEmployee = DB::table('employees')->lockForUpdate()->find($employee->id);
                if (! $eligible($currentUser, $currentEmployee) || $currentUser->email !== $user->email
                    || $currentUser->name !== $user->name || $currentEmployee->employee_code !== $employee->employee_code
                    || $currentEmployee->full_name !== $employee->full_name || $currentEmployee->branch_id !== $employee->branch_id) {
                    return false;
                }
                DB::table('users')->where('id', $user->id)->update(['employee_id' => $employee->id, 'updated_at' => now()]);
                AuditLogger::logAction(null, 'staff_teacher_linked', 'employee', $employee->id, ['linked_user_id' => $user->id], $employee->branch_id);

                return true;
            });
        }
    }
    if (! $link) {
        $this->error('No change. Both eligible unlinked teacher records must be in the same branch and confirmed.');

        return 1;
    }
    $this->info('Teacher account linked.');

    return 0;
})->purpose('Link a verified existing teacher login to its employee file');

Artisan::command('staff:reissue-invite {user_id}', function () {
    $user = DB::table('users')->find($this->argument('user_id'));
    if (! $user || ! StaffCredentials::resetRequired($user)) {
        $this->error('No change. Select a staff user whose initial activation is still pending.');

        return 1;
    }
    $this->line("Account: {$user->name} <{$user->email}> (ID {$user->id})");
    if (! $this->confirm('Replace this pending invitation and revoke all its existing sessions?')) {
        return 1;
    }
    [$code, $expires, $invitation] = StaffCredentials::invitation();
    $issued = DB::transaction(function () use ($user, $invitation): bool {
        $version = (int) $user->auth_version + 1;
        $updated = DB::table('users')->where(['id' => $user->id, 'auth_version' => $user->auth_version, 'must_change_password' => true])
            ->update($invitation + ['auth_version' => $version, 'updated_at' => now()]);
        if (! $updated) {
            return false;
        }
        DB::table('api_tokens')->where('user_id', $user->id)->where('auth_version', '<', $version)->delete();
        AuditLogger::logAction(null, 'staff_invitation_reissued', 'user', $user->id, [], $user->branch_id);

        return true;
    });
    if (! $issued) {
        $this->error('No change. The account was updated while you were reviewing.');

        return 1;
    }
    $this->info('Expires: '.$expires->toIso8601String().'. Deliver privately; shown once.');
    $this->line($code);

    return 0;
})->purpose('Reissue an invitation for a staff account still pending activation');
