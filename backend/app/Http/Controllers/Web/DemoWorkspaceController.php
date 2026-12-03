<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Services\PermissionCatalog;
use Database\Seeders\InitialErpSeeder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\View\View;
use Throwable;

class DemoWorkspaceController extends Controller
{
    public function landing(Request $request): View
    {
        $addons = PermissionCatalog::DEFAULT_ADDON_FEATURES;
        return view('welcome', [
            'addons' => $addons,
            'pendingEmail' => $request->session()->get('demo_pending_email'),
            'pendingSchool' => $request->session()->get('demo_pending_school'),
            'devOtp' => $request->session()->get('demo_dev_otp'),
            'activeDemoKey' => $request->cookie('demo_workspace'),
        ]);
    }

    public function requestOtp(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'gmail' => ['required', 'email', 'max:150'],
            'school_name' => ['nullable', 'string', 'max:120'],
        ]);

        $email = strtolower(trim($validated['gmail']));
        if (!str_ends_with($email, '@gmail.com')) {
            return back()->withInput()->with('error_msg', 'يرجى التسجيل باستخدام بريد إلكتروني ينتهي بـ @gmail.com لتفعيل بيئة الديمو المستقلة.');
        }

        $otp = (string) random_int(100000, 999999);
        $schoolName = trim((string) ($validated['school_name'] ?? '')) ?: 'مدرسة تجريبية';

        Cache::put("demo_otp:{$email}", [
            'otp' => $otp,
            'school_name' => $schoolName,
        ], now()->addMinutes(15));

        $devOtp = null;
        $mailer = (string) config('mail.default', 'log');
        try {
            if (!in_array($mailer, ['log', 'array'], true)) {
                Mail::raw(
                    "رمز التحقق لتفعيل بيئة الديمو المستقلة في نظام مدار التعليمي: {$otp}\nصالح لمدة 15 دقيقة.",
                    function ($msg) use ($email) {
                        $msg->to($email)->subject('رمز تفعيل الديمو التجريبي — نظام مدار');
                    }
                );
            } else {
                $devOtp = $otp;
            }
        } catch (Throwable) {
            $devOtp = $otp;
        }

        return redirect('/#demo-box')
            ->with('demo_pending_email', $email)
            ->with('demo_pending_school', $schoolName)
            ->with('demo_dev_otp', $devOtp)
            ->with('status_msg', $devOtp
                ? "تم تجهيز رمز التحقق لحساب ({$email})."
                : "تم إرسال رمز التحقق إلى بريدك ({$email}).");
    }

    public function verifyOtp(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'gmail' => ['required', 'email'],
            'otp' => ['required', 'string', 'size:6'],
        ]);

        $email = strtolower(trim($validated['gmail']));
        $cached = Cache::get("demo_otp:{$email}");

        if (!$cached || (string) ($cached['otp'] ?? '') !== trim($validated['otp'])) {
            return redirect('/#demo-box')
                ->with('demo_pending_email', $email)
                ->with('error_msg', 'رمز التحقق غير صحيح أو منتهي الصلاحية.');
        }

        Cache::forget("demo_otp:{$email}");

        $demoKey = substr(hash('sha256', $email . '|' . config('app.key')), 0, 24);
        $demoDir = storage_path('app/demos');
        if (!is_dir($demoDir)) {
            mkdir($demoDir, 0755, true);
        }
        $demoPath = "{$demoDir}/{$demoKey}.sqlite";
        $isNew = !is_file($demoPath);

        if ($isNew) {
            touch($demoPath);
        }

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => $demoPath,
        ]);
        DB::purge('sqlite');
        DB::reconnect('sqlite');

        if ($isNew) {
            Artisan::call('migrate', ['--force' => true]);
            Artisan::call('db:seed', ['--class' => InitialErpSeeder::class, '--force' => true]);

            $preset = PermissionCatalog::PLAN_PRESETS['demo'];
            DB::table('institution_settings')->update([
                'institution_name' => $cached['school_name'] ?? 'مدرسة ديمو تجريبية',
                'setup_completed' => true,
                'addon_features' => json_encode($preset['features']),
                'plan_name' => 'demo',
                'max_branches' => $preset['max_branches'],
                'max_students' => $preset['max_students'],
                'license_expires_at' => now()->addDays(7)->toDateString(),
                'updated_at' => now(),
            ]);
        }

        PermissionCatalog::clearCache();

        $adminUser = DB::table('users')->where('role', 'super_admin')->first()
            ?? DB::table('users')->first();

        $request->session()->regenerate();
        if ($adminUser) {
            $request->session()->put('admin_user_id', (int) $adminUser->id);
        }
        $request->session()->forget('admin_branch_id');

        return redirect('/admin')
            ->withCookie(cookie('demo_workspace', $demoKey, 60 * 24 * 7))
            ->with('status_msg', "مرحباً بك في بيئة الديمو المستقلة الخاصة بحساب ({$email}) — مقيدة بحد أقصى فرعين و30 طالب لمدة 7 أيام.");
    }

    public function exitDemo(Request $request): RedirectResponse
    {
        $request->session()->forget(['admin_user_id', 'admin_branch_id']);
        return redirect('/')
            ->withoutCookie('demo_workspace')
            ->with('status_msg', 'تم الخروج من بيئة الديمو بنجاح.');
    }
}
