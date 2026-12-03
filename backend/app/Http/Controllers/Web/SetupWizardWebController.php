<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Services\PermissionCatalog;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\View\View;

/**
 * First-time browser Setup Wizard (/setup) for initializing a newly sold school instance
 * before entering the operational Admin Dashboard (/admin).
 */
class SetupWizardWebController extends Controller
{
    public function show(Request $request): View|RedirectResponse
    {
        PermissionCatalog::ensureDefaultsSeeded();
        $settings = DB::table('institution_settings')->first();
        $hasBranches = DB::table('branches')->exists();

        if (!empty($settings?->setup_completed) && $hasBranches && !$request->boolean('force')) {
            return redirect('/admin');
        }

        $firstBranch = DB::table('branches')->orderBy('id')->first();

        return view('setup', [
            'settings' => $settings,
            'firstBranch' => $firstBranch,
            'hasBranches' => $hasBranches,
            'isAuthenticated' => (bool) $request->session()->get('admin_user_id'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        PermissionCatalog::ensureDefaultsSeeded();

        $validated = $request->validate([
            'admin_email' => ['nullable', 'email'],
            'admin_password' => ['nullable', 'string'],
            'institution_name' => ['required', 'string', 'min:3', 'max:180'],
            'exam_header_subtitle' => ['nullable', 'string', 'max:180'],
            'logo_url' => ['nullable', 'string', 'max:500000'],
            'branch_name' => ['nullable', 'string', 'max:150'],
            'branch_code' => ['nullable', 'string', 'max:20'],
            'branch_city' => ['nullable', 'string', 'max:100'],
            'branch_country' => ['nullable', 'string', 'max:100'],
            'currency_code' => ['nullable', 'string', 'size:3'],
        ]);

        // Authenticate either via existing admin session or initial super_admin credentials
        $adminUserId = $request->session()->get('admin_user_id');
        $user = $adminUserId ? DB::table('users')->where('id', $adminUserId)->first() : null;

        if (!$user) {
            $email = strtolower(trim((string) ($validated['admin_email'] ?? '')));
            $password = (string) ($validated['admin_password'] ?? '');
            $candidate = DB::table('users')->where('email', $email)->where('is_active', true)->first();

            if (!$candidate || !Hash::check($password, $candidate->password) || $candidate->role !== 'super_admin') {
                return back()->withInput()->with('error_msg', 'يرجى إدخال بيانات مدير النظام (Super Admin) بشكل صحيح لإتمام التهيئة.');
            }
            $user = $candidate;
            $request->session()->put('admin_user_id', (int) $user->id);
        } elseif ($user->role !== 'super_admin') {
            return back()->with('error_msg', 'صلاحية التهيئة الأولى متاحة لمدير النظام فقط.');
        }

        $logoUrl = $validated['logo_url'] ?? null;
        if ($request->hasFile('logo_file')) {
            $file = $request->file('logo_file');
            if ($file && $file->isValid()) {
                $mime = $file->getMimeType() ?: 'image/png';
                $raw = file_get_contents($file->getRealPath());
                if ($raw !== false) {
                    $logoUrl = 'data:' . $mime . ';base64,' . base64_encode($raw);
                }
            }
        }

        DB::table('institution_settings')->update([
            'institution_name' => $validated['institution_name'],
            'exam_header_subtitle' => $validated['exam_header_subtitle'] ?? null,
            'logo_url' => $logoUrl ?: null,
            'setup_completed' => true,
            'updated_at' => now(),
        ]);

        if (!DB::table('branches')->exists() && !empty($validated['branch_name'])) {
            $branchId = DB::table('branches')->insertGetId([
                'name' => $validated['branch_name'],
                'code' => strtoupper(trim((string) ($validated['branch_code'] ?: 'MAIN-01'))),
                'city' => $validated['branch_city'] ?: 'الخرطوم',
                'country' => $validated['branch_country'] ?: 'السودان',
                'currency_code' => strtoupper((string) ($validated['currency_code'] ?: 'SDG')),
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $request->session()->put('admin_branch_id', $branchId);
        }

        PermissionCatalog::clearCache();

        return redirect('/admin')->with('status_msg', 'تم إتمام تهيئة المؤسسة بنجاح! مرحباً بك في لوحة التحكم.');
    }
}
