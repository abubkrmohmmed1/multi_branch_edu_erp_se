<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Services\PermissionCatalog;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/**
 * External Web Console exclusively for the Developer / Service Provider.
 * Manages licensed add-on features and AI EDoS quotas outside the school admin app.
 */
class ProviderConsoleController extends Controller
{
    private const SESSION_KEY = 'provider_console_authenticated';

    public function index(Request $request): Response
    {
        if (!$request->session()->get(self::SESSION_KEY, false)) {
            return response($this->renderLoginHtml(), 200, ['Content-Type' => 'text/html; charset=UTF-8']);
        }

        PermissionCatalog::ensureDefaultsSeeded();
        $settings = DB::table('institution_settings')->first();
        $addons = PermissionCatalog::addonFeatures();

        return response($this->renderConsoleHtml($settings, $addons, $request->session()->get('status_msg')), 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
        ]);
    }

    public function login(Request $request): RedirectResponse
    {
        $expected = (string) config('services.provider.master_key');
        $provided = (string) $request->input('provider_key', '');

        if ($expected === '' || $provided === '' || !hash_equals($expected, $provided)) {
            return redirect('/provider/console')->with('error_msg', 'مفتاح مقدم الخدمة غير صحيح.');
        }

        $request->session()->regenerate();
        $request->session()->put(self::SESSION_KEY, true);
        return redirect('/provider/console');
    }

    public function save(Request $request): RedirectResponse
    {
        if (!$request->session()->get(self::SESSION_KEY, false)) {
            return redirect('/provider/console');
        }

        PermissionCatalog::ensureDefaultsSeeded();
        $allowed = array_keys(PermissionCatalog::DEFAULT_ADDON_FEATURES);
        $submitted = (array) $request->input('addons', []);
        $updated = [];
        foreach ($allowed as $key) {
            $updated[$key] = in_array($key, $submitted, true);
        }

        $reqLimit = max(1, min(50000, (int) $request->input('ai_monthly_request_limit', 100)));
        $tokLimit = max(1000, min(50000000, (int) $request->input('ai_monthly_token_limit', 250000)));
        $maxChars = max(200, min(50000, (int) $request->input('ai_max_input_chars', 12000)));
        $studentReqLimit = max(1, min(100000, (int) $request->input('ai_student_monthly_request_limit', 200)));
        $studentTokLimit = max(1000, min(50000000, (int) $request->input('ai_student_monthly_token_limit', 250000)));
        $visualLimit = max(1, min(50000, (int) $request->input('ai_monthly_visual_limit', 100)));
        $enforceQuota = $request->boolean('ai_enforce_monthly_quota');

        DB::table('institution_settings')->update([
            'addon_features' => json_encode($updated),
            'ai_monthly_request_limit' => $reqLimit,
            'ai_monthly_token_limit' => $tokLimit,
            'ai_max_input_chars' => $maxChars,
            'ai_student_monthly_request_limit' => $studentReqLimit,
            'ai_student_monthly_token_limit' => $studentTokLimit,
            'ai_monthly_visual_limit' => $visualLimit,
            'ai_enforce_monthly_quota' => $enforceQuota,
            'updated_at' => now(),
        ]);

        PermissionCatalog::clearCache();

        DB::table('audit_logs')->insert([
            'action' => 'provider_console_updated',
            'entity_type' => 'institution_settings',
            'entity_id' => 1,
            'payload' => json_encode([
                'ai_monthly_request_limit' => $reqLimit,
                'ai_monthly_token_limit' => $tokLimit,
                'ai_max_input_chars' => $maxChars,
                'ai_student_monthly_request_limit' => $studentReqLimit,
                'ai_student_monthly_token_limit' => $studentTokLimit,
                'ai_monthly_visual_limit' => $visualLimit,
                'addons' => $updated,
            ], JSON_UNESCAPED_UNICODE),
            'created_at' => now(),
        ]);

        return redirect('/provider/console')->with('status_msg', 'تم حفظ إعدادات باقة الميزات وحدود AI للمؤسسة بنجاح.');
    }

    public function resetAiUsage(Request $request): RedirectResponse
    {
        if (!$request->session()->get(self::SESSION_KEY, false)) {
            return redirect('/provider/console');
        }

        $usageMonth = now()->format('Y-m');
        DB::table('ai_monthly_usages')->where('usage_month', $usageMonth)->update([
            'requests_used' => 0,
            'tokens_used' => 0,
            'visuals_used' => 0,
            'updated_at' => now(),
        ]);
        \Illuminate\Support\Facades\Cache::forget('ai_circuit_open_until');
        \Illuminate\Support\Facades\Cache::forget('ai_primary_cooldown_until');

        return redirect('/provider/console')->with('status_msg', "تم تصفير استهلاك الذكاء الاصطناعي لشهر ({$usageMonth}) ومسح وضع التهدئة بنجاح.");
    }

    public function logout(Request $request): RedirectResponse
    {
        $request->session()->forget(self::SESSION_KEY);
        return redirect('/provider/console');
    }

    private function renderLoginHtml(): string
    {
        $csrf = csrf_token();
        $err = session('error_msg') ? '<p style="color:#dc2626;font-size:14px;">' . htmlspecialchars((string) session('error_msg'), ENT_QUOTES, 'UTF-8') . '</p>' : '';

        return <<<HTML
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
<meta charset="UTF-8" />
<meta name="viewport" content="width=device-width,initial-scale=1.0" />
<title>لوحة مقدم الخدمة — تجهيز الميزات</title>
<style>
  body { font-family: Tahoma, Arial, sans-serif; background:#f8fafc; color:#0f172a; display:flex; align-items:center; justify-content:center; min-height:100vh; margin:0; }
  .card { background:#fff; border:1px solid #e2e8f0; border-radius:12px; padding:28px; width:100%; max-width:420px; box-shadow:0 4px 16px rgba(15,23,42,.06); }
  h2 { margin:0 0 8px; color:#0284c7; }
  input { width:100%; padding:10px 12px; border:1px solid #cbd5e1; border-radius:8px; box-sizing:border-box; margin:12px 0; }
  button { width:100%; padding:11px; background:#0284c7; color:#fff; border:none; border-radius:8px; font-weight:700; cursor:pointer; }
</style>
</head>
<body>
  <div class="card">
    <h2>وحدة تحكم مقدم الخدمة (المطور)</h2>
    <p style="font-size:13px;color:#475569;">لوحة خارجية حصرية لتفعيل الميزات الإضافية وضبط حصص المؤسسة حسب الاتفاق.</p>
    {$err}
    <form method="POST" action="/provider/console/login">
      <input type="hidden" name="_token" value="{$csrf}" />
      <label style="font-size:13px;">مفتاح مقدم الخدمة (PROVIDER_MASTER_KEY)</label>
      <input type="password" name="provider_key" required placeholder="أدخل مفتاح المطور السري" />
      <button type="submit">دخول للوحة التجهيز</button>
    </form>
  </div>
</body>
</html>
HTML;
    }

    private function renderConsoleHtml(?object $settings, array $addons, ?string $statusMsg): string
    {
        $csrf = csrf_token();
        $labels = [
            'courses' => 'المواد والمقررات والواجبات (PDF + دروس)',
            'behavior' => 'سجل السلوك وتنبيهات الأسرة',
            'question_bank' => 'بنك الأسئلة',
            'transport' => 'خطوط الترحيل والباصات',
            'inventory' => 'المخازن والعهد الشخصية',
            'hr_payroll' => 'شؤون الموظفين والحضور بالباركود ومسيرات الرواتب',
            'fiscal_closing' => 'إغلاق السنة المالية',
            'guardian_portal' => 'بوابة ولي الأمر',
            'student_portal' => 'بوابة الطالب',
            'ai_assistant' => 'المساعد التعليمي بالذكاء الاصطناعي (AI + PDF)',
        ];

        $checks = '';
        foreach ($addons as $key => $enabled) {
            $checked = $enabled ? 'checked' : '';
            $label = htmlspecialchars($labels[$key] ?? $key, ENT_QUOTES, 'UTF-8');
            $kSafe = htmlspecialchars($key, ENT_QUOTES, 'UTF-8');
            $checks .= "<label class=\"row\"><input type=\"checkbox\" name=\"addons[]\" value=\"{$kSafe}\" {$checked} /> <span><strong>{$label}</strong> (<code>{$kSafe}</code>)</span></label>";
        }

        $instName = htmlspecialchars((string) ($settings?->institution_name ?? 'المؤسسة'), ENT_QUOTES, 'UTF-8');
        $reqLimit = (int) ($settings?->ai_monthly_request_limit ?? 100);
        $tokLimit = (int) ($settings?->ai_monthly_token_limit ?? 250000);
        $maxChars = (int) ($settings?->ai_max_input_chars ?? 12000);
        $studentReqLimit = (int) ($settings?->ai_student_monthly_request_limit ?? 200);
        $studentTokLimit = (int) ($settings?->ai_student_monthly_token_limit ?? 250000);
        $visualLimit = (int) ($settings?->ai_monthly_visual_limit ?? 100);
        $enforceQuotaChecked = ((bool) ($settings?->ai_enforce_monthly_quota ?? true)) ? 'checked' : '';
        $alert = $statusMsg ? '<div style="background:#ecfdf5;border:1px solid #10b981;color:#065f46;padding:10px 14px;border-radius:8px;margin-bottom:14px;">' . htmlspecialchars($statusMsg, ENT_QUOTES, 'UTF-8') . '</div>' : '';

        return <<<HTML
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
<meta charset="UTF-8" />
<meta name="viewport" content="width=device-width,initial-scale=1.0" />
<title>تجهيز باقة المؤسسة — لوحة المطور</title>
<style>
  body { font-family: Tahoma, Arial, sans-serif; background:#f8fafc; color:#0f172a; margin:0; padding:24px; }
  .wrap { max-width:760px; margin:0 auto; background:#fff; border:1px solid #e2e8f0; border-radius:14px; padding:24px; }
  .top { display:flex; justify-content:space-between; align-items:center; border-bottom:1px solid #e2e8f0; padding-bottom:12px; margin-bottom:18px; }
  .row { display:flex; align-items:center; gap:10px; padding:10px; border:1px solid #e2e8f0; border-radius:8px; margin-bottom:8px; cursor:pointer; }
  .grid { display:grid; grid-template-columns:repeat(auto-fit,minmax(200px,1fr)); gap:12px; margin:16px 0; }
  input[type=number] { width:100%; padding:8px; border:1px solid #cbd5e1; border-radius:6px; box-sizing:border-box; margin-top:4px; }
  .btn { padding:10px 18px; background:#0284c7; color:#fff; border:none; border-radius:8px; cursor:pointer; font-weight:700; }
  .btn-out { padding:8px 14px; background:#fff; border:1px solid #cbd5e1; border-radius:8px; cursor:pointer; }
</style>
</head>
<body>
  <div class="wrap">
    <div class="top">
      <div>
        <h2 style="margin:0;color:#0284c7;">لوحة تجهيز الميزات — {$instName}</h2>
        <small style="color:#64748b;">الميزات غير المحددة لا تظهر نهائياً داخل تطبيق مدير المدرسة</small>
      </div>
      <form method="POST" action="/provider/console/logout">
        <input type="hidden" name="_token" value="{$csrf}" />
        <button class="btn-out" type="submit">خروج</button>
      </form>
    </div>
    {$alert}
    <form method="POST" action="/provider/console/save">
      <input type="hidden" name="_token" value="{$csrf}" />
      <h3>1. الميزات الإضافية المرخصة</h3>
      {$checks}
      <h3>2. حدود الحماية من الاستنزاف (EDoS Limits للـ AI)</h3>
      <div class="grid">
        <div><label>حد طلبات الموظفين الشهري</label><input type="number" name="ai_monthly_request_limit" value="{$reqLimit}" min="1" /></div>
        <div><label>حد توكنز الموظفين الشهري</label><input type="number" name="ai_monthly_token_limit" value="{$tokLimit}" min="1000" /></div>
        <div><label>حد طلبات الطلاب الشهري</label><input type="number" name="ai_student_monthly_request_limit" value="{$studentReqLimit}" min="1" /></div>
        <div><label>حد توكنز الطلاب الشهري</label><input type="number" name="ai_student_monthly_token_limit" value="{$studentTokLimit}" min="1000" /></div>
        <div><label>حد الوسائط البصرية الشهري</label><input type="number" name="ai_monthly_visual_limit" value="{$visualLimit}" min="1" /></div>
        <div><label>أقصى طول للنص (حرف)</label><input type="number" name="ai_max_input_chars" value="{$maxChars}" min="200" /></div>
      </div>
      <label class="row">
        <input type="checkbox" name="ai_enforce_monthly_quota" value="1" {$enforceQuotaChecked} />
        <span><strong>تفعيل فرض الحصة الشهرية للذكاء الاصطناعي</strong> (عند إلغاء التحديد يُحسب الاستهلاك دون حظر الطلبات)</span>
      </label>
      <button class="btn" type="submit">حفظ وتطبيق التجهيز</button>
    </form>
    <form method="POST" action="/provider/console/reset-ai-usage" style="margin-top:12px;">
      <input type="hidden" name="_token" value="{$csrf}" />
      <button class="btn-out" type="submit">تصفير استهلاك الشهر الحالي ومسح التهدئة</button>
    </form>
  </div>
</body>
</html>
HTML;
    }
}
