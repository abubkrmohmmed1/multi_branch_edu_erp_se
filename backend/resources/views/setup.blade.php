<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>التهيئة الأولى للنظام — معالج إعداد المؤسسة</title>
    <style>
        :root {
            --bg: #FAF8F2;
            --card: #FFFFFF;
            --green: #1E4D3B;
            --green-dark: #15382A;
            --gold: #C49A45;
            --gold-soft: #FBF5E6;
            --border: #E5DEC9;
            --text: #1E293B;
            --muted: #64748B;
        }
        * { box-sizing: border-box; }
        body {
            margin: 0;
            font-family: Tahoma, Arial, sans-serif;
            background: var(--bg);
            color: var(--text);
            padding: 28px 16px;
        }
        .wrap {
            max-width: 780px;
            margin: 0 auto;
            background: var(--card);
            border: 1px solid var(--border);
            border-radius: 18px;
            padding: 28px;
            box-shadow: 0 8px 30px rgba(30, 77, 59, 0.08);
        }
        .head {
            display: flex;
            align-items: center;
            justify-content: space-between;
            border-bottom: 2px solid var(--border);
            padding-bottom: 16px;
            margin-bottom: 20px;
        }
        .badge {
            background: var(--gold-soft);
            color: #8A6820;
            border: 1px solid var(--gold);
            padding: 5px 12px;
            border-radius: 999px;
            font-size: 12px;
            font-weight: 700;
        }
        h1 { margin: 0 0 6px; font-size: 22px; color: var(--green); }
        p { margin: 0; color: var(--muted); font-size: 13px; }
        h3 { color: var(--green); margin: 22px 0 10px; font-size: 16px; }
        .grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
            gap: 12px;
        }
        label { display: block; font-size: 13px; font-weight: 700; margin-bottom: 5px; }
        input {
            width: 100%;
            padding: 10px 12px;
            border: 1px solid #CBD5E1;
            border-radius: 9px;
            font-family: inherit;
        }
        .alert-err {
            background: #FEF2F2;
            border: 1px solid #EF4444;
            color: #991B1B;
            padding: 10px 14px;
            border-radius: 10px;
            margin-bottom: 14px;
            font-size: 13px;
        }
        .btn {
            margin-top: 20px;
            width: 100%;
            padding: 13px;
            background: var(--green);
            color: #fff;
            border: none;
            border-radius: 10px;
            font-size: 15px;
            font-weight: 700;
            cursor: pointer;
        }
        .btn:hover { background: var(--green-dark); }
    </style>
</head>
<body>
<div class="wrap">
    <div class="head">
        <div>
            <h1>معالج التهيئة الأولى للنظام</h1>
            <p>إعداد هوية المدرسة والفرع الرئيسي قبل الدخول إلى لوحة الإدارة المركزية</p>
        </div>
        <span class="badge">الخطوة 1 من 1 — مرة واحدة</span>
    </div>

    @if(session('error_msg'))
        <div class="alert-err">{{ session('error_msg') }}</div>
    @endif
    @if($errors->any())
        <div class="alert-err">{{ $errors->first() }}</div>
    @endif

    <form method="POST" action="/setup" enctype="multipart/form-data">
        @csrf

        @if(!$isAuthenticated)
            <h3>1. التحقق من حساب مدير النظام (Super Admin)</h3>
            <div class="grid">
                <div>
                    <label>البريد الإلكتروني لمدير النظام</label>
                    <input type="email" name="admin_email" value="{{ old('admin_email') }}" required placeholder="admin@school.edu">
                </div>
                <div>
                    <label>كلمة المرور</label>
                    <input type="password" name="admin_password" required placeholder="••••••••">
                </div>
            </div>
        @endif

        <h3>{{ $isAuthenticated ? '1' : '2' }}. هوية المؤسسة التعليمية</h3>
        <div class="grid">
            <div>
                <label>اسم المؤسسة / المدرسة</label>
                <input type="text" name="institution_name" value="{{ old('institution_name', $settings->institution_name ?? '') }}" required placeholder="مثال: مدارس النور السودانية">
            </div>
            <div>
                <label>العنوان الفرعي لترويسة الامتحانات والشهادات</label>
                <input type="text" name="exam_header_subtitle" value="{{ old('exam_header_subtitle', $settings->exam_header_subtitle ?? '') }}" placeholder="إدارة الشؤون الأكاديمية والامتحانات">
            </div>
            <div>
                <label>شعار المؤسسة (رفع صورة)</label>
                <input type="file" name="logo_file" accept="image/*">
            </div>
            <div>
                <label>أو رابط الشعار (اختياري)</label>
                <input type="text" name="logo_url" value="{{ old('logo_url', $settings->logo_url ?? '') }}" placeholder="https://example.com/logo.png">
            </div>
        </div>

        @if(!$hasBranches)
            <h3>{{ $isAuthenticated ? '2' : '3' }}. بيانات الفرع الرئيسي الأول</h3>
            <div class="grid">
                <div>
                    <label>اسم الفرع الرئيسي</label>
                    <input type="text" name="branch_name" value="{{ old('branch_name', 'الفرع الرئيسي') }}" required>
                </div>
                <div>
                    <label>رمز الفرع</label>
                    <input type="text" name="branch_code" value="{{ old('branch_code', 'MAIN-01') }}" required>
                </div>
                <div>
                    <label>المدينة</label>
                    <input type="text" name="branch_city" value="{{ old('branch_city', 'الخرطوم') }}" required>
                </div>
                <div>
                    <label>الدولة</label>
                    <input type="text" name="branch_country" value="{{ old('branch_country', 'السودان') }}" required>
                </div>
                <div>
                    <label>العملة (3 أحرف)</label>
                    <input type="text" name="currency_code" value="{{ old('currency_code', 'SDG') }}" maxlength="3" required>
                </div>
            </div>
        @endif

        <button type="submit" class="btn">حفظ التهيئة والانتقال إلى لوحة التحكم</button>
    </form>
</div>
</body>
</html>
