<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>نظام مدار التعليمي (ERP) — إدارة المدارس متعددة الأفرع</title>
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
            line-height: 1.65;
        }
        a { text-decoration: none; }
        .nav {
            max-width: 1180px;
            margin: 0 auto;
            padding: 18px 24px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 14px;
        }
        .brand { font-size: 20px; font-weight: 800; color: var(--green); }
        .brand span { color: var(--gold); }
        .nav-actions { display: flex; gap: 10px; flex-wrap: wrap; }
        .btn {
            display: inline-block;
            padding: 10px 20px;
            border-radius: 10px;
            font-weight: 700;
            font-size: 14px;
            cursor: pointer;
            border: none;
            font-family: inherit;
        }
        .btn-green { background: var(--green); color: #fff; }
        .btn-green:hover { background: var(--green-dark); }
        .btn-gold { background: var(--gold); color: #fff; }
        .btn-out { background: #fff; color: var(--green); border: 1px solid var(--border); }
        .hero {
            max-width: 1180px;
            margin: 12px auto 36px;
            padding: 44px 28px;
            background: linear-gradient(135deg, #1E4D3B 0%, #143528 100%);
            color: #fff;
            border-radius: 24px;
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(300px, 1fr));
            gap: 28px;
            align-items: center;
            box-shadow: 0 18px 40px rgba(30, 77, 59, 0.18);
        }
        .hero-badge {
            display: inline-block;
            background: rgba(196, 154, 69, 0.22);
            border: 1px solid var(--gold);
            color: #FDE68A;
            padding: 5px 14px;
            border-radius: 999px;
            font-size: 12px;
            font-weight: 700;
            margin-bottom: 14px;
        }
        .hero h1 { margin: 0 0 12px; font-size: 32px; line-height: 1.35; }
        .hero p { margin: 0 0 22px; color: #E2E8F0; font-size: 15px; }
        .hero-metrics {
            background: rgba(255, 255, 255, 0.08);
            border: 1px solid rgba(255, 255, 255, 0.18);
            border-radius: 18px;
            padding: 20px;
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 12px;
        }
        .metric {
            background: rgba(255, 255, 255, 0.09);
            border-radius: 12px;
            padding: 14px;
        }
        .metric strong { display: block; font-size: 20px; color: #FDE68A; }
        .metric span { font-size: 12px; color: #E2E8F0; }
        .section { max-width: 1180px; margin: 0 auto 44px; padding: 0 24px; }
        .section-title { font-size: 24px; color: var(--green); margin: 0 0 8px; }
        .section-sub { color: var(--muted); margin: 0 0 22px; font-size: 14px; }
        .grid-3 {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(260px, 1fr));
            gap: 16px;
        }
        .card {
            background: var(--card);
            border: 1px solid var(--border);
            border-radius: 16px;
            padding: 20px;
            box-shadow: 0 4px 14px rgba(30, 77, 59, 0.04);
        }
        .card h3 { margin: 0 0 8px; color: var(--green); font-size: 16px; }
        .card p { margin: 0; color: var(--muted); font-size: 13px; }
        .tag {
            display: inline-block;
            font-size: 11px;
            font-weight: 700;
            padding: 3px 9px;
            border-radius: 999px;
            margin-bottom: 10px;
        }
        .tag-core { background: #ECFDF5; color: #065F46; border: 1px solid #A7F3D0; }
        .tag-addon { background: var(--gold-soft); color: #8A6820; border: 1px solid var(--gold); }
        .demo-box {
            background: var(--card);
            border: 2px solid var(--gold);
            border-radius: 22px;
            padding: 28px;
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(290px, 1fr));
            gap: 24px;
            align-items: start;
            box-shadow: 0 12px 32px rgba(196, 154, 69, 0.12);
        }
        input {
            width: 100%;
            padding: 11px 13px;
            border: 1px solid #CBD5E1;
            border-radius: 10px;
            margin-bottom: 12px;
            font-family: inherit;
        }
        label { display: block; font-size: 13px; font-weight: 700; margin-bottom: 5px; }
        .alert-ok {
            background: #ECFDF5; border: 1px solid #10B981; color: #065F46;
            padding: 10px 14px; border-radius: 10px; margin-bottom: 14px; font-size: 13px;
        }
        .alert-err {
            background: #FEF2F2; border: 1px solid #EF4444; color: #991B1B;
            padding: 10px 14px; border-radius: 10px; margin-bottom: 14px; font-size: 13px;
        }
        footer {
            text-align: center;
            padding: 24px;
            color: var(--muted);
            font-size: 12px;
            border-top: 1px solid var(--border);
        }
    </style>
</head>
<body>

<nav class="nav">
    <div class="brand">مدار <span>EDU ERP</span></div>
    <div class="nav-actions">
        @if(!empty($activeDemoKey))
            <a href="/admin" class="btn btn-gold">متابعة الديمو النشط</a>
        @endif
        <a href="#demo-box" class="btn btn-green">جرّب الديمو مجاناً</a>
        <a href="/admin/login" class="btn btn-out">دخول الإدارة</a>
    </div>
</nav>

<section class="section">
    <div class="hero">
        <div>
            <span class="hero-badge">مصمم للمدارس السودانية والعربية متعددة الأفرع</span>
            <h1>منظومة تعليمية ومالية متكاملة — ادفع فقط مقابل الميزات التي تحتاجها مدرستك</h1>
            <p>
                إدارة شاملة للأفرع، القبول، الفواتير والأقساط المستلهمة من Odoo 17، إشعارات الدفع البنكي (بنكك)،
                الامتحانات، وتطبيقات المعلمين وأولياء الأمور — مع وحدة ذكاء اصطناعي ومكتبة مرئيات للمناهج السودانية.
            </p>
            <div style="display:flex;gap:12px;flex-wrap:wrap;">
                <a href="#demo-box" class="btn btn-gold">ابدأ تجربة ديمو مستقلة عبر Gmail</a>
                <a href="#modules" class="btn btn-out" style="background:transparent;color:#fff;border-color:rgba(255,255,255,0.4);">استعرض الميزات</a>
            </div>
        </div>
        <div class="hero-metrics">
            <div class="metric"><strong>Odoo-Style</strong><span>فواتير، إشعارات دائن، ومطابقة بنكية</span></div>
            <div class="metric"><strong>Zero-PII AI</strong><span>مستشار أداء إداري + مرئيات تعليمية</span></div>
            <div class="metric"><strong>2 تطبيق Flutter</strong><span>تطبيق الإدارة/المعلمين + تطبيق الأسرة والطالب</span></div>
            <div class="metric"><strong>تخصيص مرن</strong><span>تفعيل الميزات المطلوبة لكل مدرسة</span></div>
        </div>
    </div>
</section>

<section id="modules" class="section">
    <h2 class="section-title">النظام الأساسي + الوحدات الإضافية (حسب طلب كل مدرسة)</h2>
    <p class="section-sub">تأتي كل نسخة بالمالية الكاملة وإغلاق السنة المالية والقبول والامتحانات، ويمكن إضافة أي وحدة أدناه حسب احتياج المؤسسة.</p>
    <div class="grid-3">
        <div class="card">
            <span class="tag tag-core">أساسي (Core)</span>
            <h3>المالية وإغلاق السنة المالية</h3>
            <p>هياكل الرسوم، الفواتير، إشعارات الدائن (Credit Notes)، المطابقة البنكية، وترحيل الأرصدة السنوية.</p>
        </div>
        <div class="card">
            <span class="tag tag-core">أساسي (Core)</span>
            <h3>الأفرع والقبول والجداول والامتحانات</h3>
            <p>عزل كامل بين الأفرع، مطابقة الإخوة، منع تعارض الحصص، ورصد الدرجات والشهادات.</p>
        </div>
        <div class="card">
            <span class="tag tag-addon">إضافة اختيارية</span>
            <h3>بوابة ولي الأمر والطالب + البصمة</h3>
            <p>متابعة الأقساط ورفع إيصالات بنكك، مع دخول آمن بالمقاييس الحيوية (بصمة/وجه) في التطبيقين.</p>
        </div>
        <div class="card">
            <span class="tag tag-addon">إضافة اختيارية</span>
            <h3>المقررات وPDF وبنك الأسئلة</h3>
            <p>رفع دروس وملفات PDF، واجبات، بطاقات مذاكرة، وبنك أسئلة معياري قابل لإعادة الاستخدام.</p>
        </div>
        <div class="card">
            <span class="tag tag-addon">إضافة اختيارية</span>
            <h3>الموارد البشرية والباركود والترحيل والمخازن</h3>
            <p>حضور الموظفين بالباركود، مسيرات الرواتب، خطوط الباصات، والمخازن والعهد الشخصية.</p>
        </div>
        <div class="card">
            <span class="tag tag-addon">إضافة اختيارية</span>
            <h3>الاستوديو البصري والمستشار الذكي</h3>
            <p>مخططات ومرئيات معدة مسبقاً للمناهج السودانية بدون تكلفة تشغيل، ومستشار أداء إداري ذكي.</p>
        </div>
    </div>
</section>

<section id="demo-box" class="section">
    <div class="demo-box">
        <div>
            <span class="tag tag-addon">ديمو تجريبي مستقل لكل مستخدم</span>
            <h2 class="section-title">جرّب النظام الآن ببياناتك المستقلة عبر Gmail</h2>
            <p class="section-sub">
                بمجرد تأكيد بريدك على Gmail، يتم إنشاء قاعدة بيانات معزولة تماماً لك وحدك لمدة <strong>7 أيام</strong>،
                مقيدة بحد أقصى <strong>فرعين (2)</strong> و<strong>30 طالب</strong> لتجربة جميع الميزات بأمان دون تداخل مع مستخدمين آخرين.
            </p>
            <ul style="padding-right:18px;color:var(--muted);font-size:13px;">
                <li>بيانات جاهزة تشمل الفروع، الفواتير، إشعارات بنكك، المقررات، والمرئيات.</li>
                <li>دخول تلقائي إلى لوحة الإدارة المركزية للتجربة المباشرة.</li>
                <li>تطبيق قيود الديمو تلقائياً على عدد الأفرع والطلاب.</li>
            </ul>
        </div>

        <div>
            @if(session('status_msg'))
                <div class="alert-ok">{{ session('status_msg') }}</div>
            @endif
            @if(session('error_msg'))
                <div class="alert-err">{{ session('error_msg') }}</div>
            @endif
            @if($errors->any())
                <div class="alert-err">{{ $errors->first() }}</div>
            @endif

            @if(!empty($pendingEmail))
                @if(!empty($devOtp))
                    <div class="alert-ok">
                        <strong>رمز التحقق التجريبي (وضع التطوير المحلي):</strong> <code>{{ $devOtp }}</code>
                    </div>
                @endif
                <form method="POST" action="/demo/verify-otp">
                    @csrf
                    <input type="hidden" name="gmail" value="{{ $pendingEmail }}">
                    <label>البريد الإلكتروني (Gmail)</label>
                    <input type="email" value="{{ $pendingEmail }}" disabled>
                    <label>رمز التحقق المكون من 6 أرقام</label>
                    <input type="text" name="otp" maxlength="6" required placeholder="أدخل الرمز هنا">
                    <button type="submit" class="btn btn-green" style="width:100%;">تأكيد وإنشاء بيئة الديمو المستقلة</button>
                </form>
                <form method="POST" action="/demo/request-otp" style="margin-top:8px;">
                    @csrf
                    <input type="hidden" name="gmail" value="{{ $pendingEmail }}">
                    <input type="hidden" name="school_name" value="{{ $pendingSchool }}">
                    <button type="submit" class="btn btn-out" style="width:100%;">إعادة إرسال الرمز</button>
                </form>
            @else
                <form method="POST" action="/demo/request-otp">
                    @csrf
                    <label>بريدك على Gmail</label>
                    <input type="email" name="gmail" value="{{ old('gmail') }}" required placeholder="example@gmail.com">
                    <label>اسم المدرسة التجريبية (اختياري)</label>
                    <input type="text" name="school_name" value="{{ old('school_name') }}" placeholder="مثال: مدارس النور التجريبية">
                    <button type="submit" class="btn btn-gold" style="width:100%;">إرسال رمز التحقق وتجهيز الديمو</button>
                </form>
            @endif
        </div>
    </div>
</section>

<footer>
    نظام مدار التعليمي (Multi-Branch Educational ERP) — جميع الحقوق محفوظة
</footer>

</body>
</html>
