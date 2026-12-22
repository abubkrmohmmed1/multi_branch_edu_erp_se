<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title>@yield('title', 'لوحة الإدارة') — {{ $institution->institution_name ?? 'المؤسسة التعليمية' }}</title>
    <style>
        :root {
            --bg-cream: #FAF7F0;
            --bg-card: #FFFFFF;
            --green: #1B4332;
            --green-dark: #133024;
            --green-soft: #E9F0EC;
            --gold: #C8963E;
            --gold-soft: #FBF4E6;
            --border: #E6E0D3;
            --text: #1D2923;
            --text-muted: #5A6B62;
            --danger: #9B2226;
            --danger-soft: #FDECEC;
            --success: #1B4332;
            --success-soft: #E8F5E9;
        }
        * { box-sizing: border-box; }
        body {
            margin: 0;
            font-family: Tahoma, "Segoe UI", Arial, sans-serif;
            background: var(--bg-cream);
            color: var(--text);
            line-height: 1.6;
        }
        a { color: var(--green); text-decoration: none; }
        a:hover { text-decoration: underline; }
        .shell { display: flex; min-height: 100vh; }
        .sidebar {
            width: 260px;
            background: var(--bg-card);
            border-left: 1px solid var(--border);
            padding: 20px 16px;
            display: flex;
            flex-direction: column;
            gap: 16px;
            flex-shrink: 0;
        }
        .brand {
            display: flex;
            align-items: center;
            gap: 10px;
            padding-bottom: 14px;
            border-bottom: 1px solid var(--border);
        }
        .brand-logo {
            width: 42px;
            height: 42px;
            border-radius: 10px;
            background: var(--green);
            color: #fff;
            display: flex;
            align-items: center;
            justify-content: center;
            font-weight: 700;
            font-size: 18px;
            overflow: hidden;
            flex-shrink: 0;
        }
        .brand-logo img { width: 100%; height: 100%; object-fit: cover; }
        .brand-title { font-size: 15px; font-weight: 700; color: var(--green); }
        .brand-sub { font-size: 12px; color: var(--text-muted); }
        .nav { display: flex; flex-direction: column; gap: 6px; }
        .nav a {
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 10px 12px;
            border-radius: 10px;
            color: var(--text);
            font-size: 14px;
            font-weight: 600;
            border: 1px solid transparent;
        }
        .nav a:hover { background: var(--bg-cream); text-decoration: none; }
        .nav a.active {
            background: var(--green);
            color: #fff;
            border-color: var(--green);
        }
        .main { flex: 1; display: flex; flex-direction: column; min-width: 0; }
        .topbar {
            background: var(--bg-card);
            border-bottom: 1px solid var(--border);
            padding: 14px 24px;
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
        }
        .topbar-right { display: flex; align-items: center; gap: 12px; flex-wrap: wrap; }
        .topbar-left { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
        .pill {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 5px 11px;
            border-radius: 999px;
            font-size: 12px;
            font-weight: 600;
            background: var(--bg-cream);
            border: 1px solid var(--border);
            color: var(--text);
        }
        .pill-gold { background: var(--gold-soft); border-color: var(--gold); color: #7C5819; }
        .pill-green { background: var(--green-soft); border-color: #B7D1C2; color: var(--green); }
        .pill-danger { background: var(--danger-soft); border-color: #F5B7B1; color: var(--danger); }
        .content { padding: 24px; max-width: 1360px; width: 100%; margin: 0 auto; }
        .page-head { margin-bottom: 18px; display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 12px; }
        .page-head h1 { margin: 0; font-size: 22px; color: var(--green); }
        .page-head p { margin: 4px 0 0; font-size: 13px; color: var(--text-muted); }
        .grid { display: grid; gap: 16px; }
        .grid-4 { grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); }
        .grid-3 { grid-template-columns: repeat(auto-fit, minmax(280px, 1fr)); }
        .grid-2 { grid-template-columns: repeat(auto-fit, minmax(380px, 1fr)); }
        .card {
            background: var(--bg-card);
            border: 1px solid var(--border);
            border-radius: 14px;
            padding: 18px;
        }
        .card-title { margin: 0 0 12px; font-size: 16px; color: var(--green); display: flex; align-items: center; justify-content: space-between; gap: 8px; }
        .kpi-label { font-size: 12px; color: var(--text-muted); font-weight: 600; }
        .kpi-value { font-size: 26px; font-weight: 700; color: var(--green); margin: 4px 0; }
        .kpi-sub { font-size: 12px; color: var(--text-muted); }
        .kpi-accent { border-top: 3px solid var(--gold); }
        .btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 6px;
            padding: 8px 14px;
            border-radius: 9px;
            border: 1px solid var(--green);
            background: var(--green);
            color: #fff;
            font-family: inherit;
            font-size: 13px;
            font-weight: 600;
            cursor: pointer;
            text-decoration: none;
        }
        .btn:hover { background: var(--green-dark); text-decoration: none; }
        .btn-gold { background: var(--gold); border-color: var(--gold); color: #fff; }
        .btn-gold:hover { opacity: 0.92; }
        .btn-outline { background: var(--bg-card); color: var(--green); border-color: var(--border); }
        .btn-outline:hover { background: var(--bg-cream); }
        .btn-danger { background: var(--danger); border-color: var(--danger); color: #fff; }
        .btn-sm { padding: 5px 10px; font-size: 12px; border-radius: 7px; }
        input[type="text"], input[type="email"], input[type="password"], input[type="number"], select, textarea {
            padding: 8px 11px;
            border: 1px solid var(--border);
            border-radius: 8px;
            font-family: inherit;
            font-size: 13px;
            background: #fff;
            color: var(--text);
        }
        .form-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 12px; }
        .field { display: flex; flex-direction: column; gap: 4px; }
        .field label { font-size: 12px; font-weight: 600; color: var(--text-muted); }
        table { width: 100%; border-collapse: collapse; font-size: 13px; }
        th, td { padding: 10px 10px; border-bottom: 1px solid var(--border); text-align: right; vertical-align: top; }
        th { background: var(--bg-cream); color: var(--green); font-weight: 700; white-space: nowrap; }
        .table-wrap { overflow-x: auto; }
        .alert {
            padding: 12px 16px;
            border-radius: 10px;
            margin-bottom: 16px;
            font-size: 13px;
            font-weight: 600;
            border: 1px solid;
        }
        .alert-success { background: var(--success-soft); border-color: #B7D1C2; color: var(--green); }
        .alert-danger { background: var(--danger-soft); border-color: #F5B7B1; color: var(--danger); }
        .receipt-thumb {
            max-width: 140px;
            max-height: 95px;
            border-radius: 8px;
            border: 1px solid var(--border);
            display: block;
            margin-top: 6px;
        }
        @media (max-width: 900px) {
            .shell { flex-direction: column; }
            .sidebar { width: 100%; border-left: none; border-bottom: 1px solid var(--border); }
            .nav { flex-direction: row; flex-wrap: wrap; }
        }
        /* Private design prototype. No permission or route changes. */
        :root { --bg-cream:#F5F4ED; --border:#E2E3D8; --text:#202B25; --text-muted:#4C5E53; }
        .sidebar { width:248px; padding:24px 18px; gap:22px; }
        .brand { padding-bottom:18px; min-width:0; }
        .brand-logo { border-radius:12px; }
        .brand-title { overflow-wrap:anywhere; }
        .nav { gap:18px; }
        .nav-group { display:grid; gap:3px; min-width:0; }
        .nav-label { margin:0 0 3px; padding-inline:12px; color:var(--text-muted); font-size:11px; font-weight:700; }
        .nav a { padding:9px 12px; min-height:40px; border-radius:8px; }
        .nav a.active { background:var(--green-soft); color:var(--green-dark); border-color:transparent; border-inline-start:3px solid var(--green); }
        .mobile-menu { display:none; }
        :focus-visible { outline:3px solid #976621; outline-offset:3px; }
        .topbar { padding:14px clamp(16px,2.5vw,36px); gap:12px; }
        .topbar-right,.topbar-left { gap:10px; }
        .scope { display:inline-flex; gap:6px; align-items:center; flex-wrap:wrap; font-size:13px; }
        .scope strong { color:var(--green); }
        .account-label { color:var(--text-muted); font-size:12px; }
        .account-name { font-size:13px; font-weight:700; }
        .content { padding:28px clamp(16px,2.5vw,36px); }
        .section-tag { margin:0 0 5px; color:var(--green); font-weight:700; font-size:12px; }
        .page-head { margin-bottom:20px; }
        .page-head h1 { font-size:clamp(22px,2.5vw,32px); line-height:1.38; }
        .page-head p { color:var(--text-muted); font-size:14px; }
        .grid { gap:14px; }
        .grid-4 { grid-template-columns:repeat(auto-fit,minmax(min(100%,195px),1fr)); }
        .grid-3 { grid-template-columns:repeat(auto-fit,minmax(min(100%,275px),1fr)); }
        .grid-2 { grid-template-columns:repeat(auto-fit,minmax(min(100%,330px),1fr)); }
        .card { min-width:0; box-shadow:0 1px 2px #2235280a; }
        .card-title { flex-wrap:wrap; }
        .kpi-accent { border-top:1px solid var(--border); }
        .kpi-label { font-size:13px; }
        .kpi-value { font-size:30px; font-variant-numeric:tabular-nums; }
        .kpi-sub a { text-decoration:underline; text-underline-offset:3px; }
        .section-heading { margin:0 0 9px; font-size:16px; color:var(--green); }
        .overview-shortcuts { margin-block:18px; border-inline-start:3px solid var(--green); }
        .overview-shortcuts .card-title { margin-bottom:8px; }
        .action-row, .page-jumps { display:flex; gap:8px; flex-wrap:wrap; }
        .page-jumps { margin-bottom:14px; }
        .page-jumps a { min-height:42px; }
        .finance-card { scroll-margin-top:14px; padding:0; overflow:hidden; }
        .finance-head { display:flex; gap:10px; align-items:flex-start; justify-content:space-between; padding:16px 18px 12px; flex-wrap:wrap; }
        .finance-head h2 { margin:0; font-size:17px; color:var(--green); }
        .finance-head p { margin:3px 0 0; color:var(--text-muted); font-size:12px; }
        .finance-head select { min-height:40px; max-width:100%; }
        .finance-table td:last-child { min-width:100px; }
        .state-label { display:inline-flex; width:fit-content; }
        .finance-table .display-amount { white-space:nowrap; }
        @media (max-width:900px) {
            .sidebar { width:100%; padding:10px 16px; gap:0; }
            .brand { border:0; padding:0; }
            .brand-logo { height:36px;width:36px; }
            .brand-sub { display:none; }
            .side-title { display:flex; justify-content:space-between; align-items:center; gap:8px; }
            .mobile-menu { display:inline-flex; white-space:nowrap; min-height:44px; }
            .nav { display:grid; grid-template-columns:repeat(auto-fit,minmax(min(100%,144px),1fr)); padding-block:12px 4px; gap:12px; }
            .nav[hidden] { display:none; }
            .nav-label { padding-inline:8px; }
            .nav a { padding:8px; min-height:44px; }
            .topbar { padding-block:9px; }
            .content { padding-top:20px; }
            .account-label { display:none; }
        }
        @media (max-width:560px) {
            .topbar { align-items:flex-start; }
            .topbar-right { display:grid; gap:2px; }
            .topbar-left .btn { min-height:38px; }
            .page-head { margin-bottom:13px; }
            .page-jumps .btn { font-size:12px; padding-inline:9px; }
            .finance-head { padding:12px 14px 10px; }
            .finance-head form, .finance-head select { width:100%; }
            .finance-table,.finance-table tbody { display:block; }
            .finance-table thead { position:absolute; height:1px; width:1px; overflow:hidden; clip-path:inset(50%); }
            .finance-table tr { display:block; padding:9px 14px 12px; border-top:1px solid var(--border); }
            .finance-table td { display:grid; grid-template-columns:minmax(0, .9fr) minmax(0, 1.15fr); gap:8px; padding:6px 0; border:0; min-width:0; overflow-wrap:anywhere; }
            .finance-table td::before { content:attr(data-label); color:var(--text-muted); font-weight:700; font-size:11px; }
            .finance-table td > div { min-width:0; }
            .finance-table td:last-child { display:block; padding-top:8px; border-top:1px solid var(--border); }
            .finance-table td:last-child::before { display:block; margin-bottom:4px; }
            .finance-table td[colspan] { display:block; border:0; text-align:start!important; }
            .finance-table td[colspan]::before { display:none; }
            .finance-table .display-amount { white-space:normal; }
            .finance-table .notice-action { padding-top:8px; }
        }
    </style>
</head>
<body>
<div class="shell">
    <aside class="sidebar">
        <div class="side-title">
            <div class="brand">
            <div class="brand-logo">
                @php
                    $logoUrl = trim((string) ($institution->logo_url ?? ''));
                    $validLogo = $logoUrl !== '' && preg_match('/^(https?:\/\/|data:image\/(png|jpeg|jpg|webp|gif);base64,)/i', $logoUrl);
                @endphp
                @if($validLogo)
                    <img src="{{ $logoUrl }}" alt="شعار المؤسسة" />
                @else
                    م
                @endif
            </div>
            <div>
                <div class="brand-title">{{ $institution->institution_name ?? 'المؤسسة التعليمية' }}</div>
                <div class="brand-sub">لوحة الإدارة المركزية</div>
            </div>
        </div>

        <button type="button" class="btn btn-outline mobile-menu" aria-controls="admin-nav" aria-expanded="true" id="admin-menu-toggle">القائمة</button>
        </div>
        <nav class="nav" id="admin-nav" aria-label="أقسام لوحة الإدارة">
            @php
                $groups = [
                    'البداية' => ['overview' => ['/admin', 'نظرة عامة']],
                    'شؤون المدرسة' => [
                        'branches' => ['/admin/branches', 'الأفرع والطلاب'],
                        'admissions' => ['/admin/admissions', 'التسجيل وأولياء الأمور'],
                        'academic_enrollment' => ['/admin/academic-enrollment?step=stages', 'القيد والفصول'],
                        'academic_schedule' => ['/admin/academic-schedule', 'الجدول والحضور'],
                        'academic_results' => ['/admin/academic-results', 'دورات الامتحانات والنتائج'],
                        'academic_learning' => ['/admin/academic-learning/log', 'سجل نشر الدروس والواجبات'],
                        'academic_cover' => ['/admin/academic-cover', 'تغطية وتبديل الحصص'],
                        'attendance_duty' => ['/admin/attendance-duty', 'فصول التحضير المكلّف بيها'],
                        'courses' => ['/admin/courses', 'المقررات والمحتوى'],
                        'hr' => ['/admin/hr', 'الموارد البشرية'],
                    ],
                    'المالية والتقارير' => [
                        'finance' => ['/admin/finance', 'المالية وبنكك'],
                        'reports' => ['/admin/reports', 'التقارير'],
                    ],
                    'إدارة النظام' => [
                        'institution' => ['/admin/institution', 'المؤسسة والأدوار'],
                        'audit_logs' => ['/admin/audit-logs', 'سجل التدقيق'],
                    ],
                ];
            @endphp
            @foreach($groups as $group => $links)
                @php($visibleLinks = array_filter($links, fn ($key) => $key === 'overview' || !empty($navVisibility[$key]), ARRAY_FILTER_USE_KEY))
                @if(count($visibleLinks))
                    <section class="nav-group" aria-label="{{ $group }}">
                        <p class="nav-label">{{ $group }}</p>
                        @foreach($visibleLinks as $key => [$path, $label])
                            <a href="{{ $path }}" @if($activeNav === $key) class="active" aria-current="page" @endif>{{ $label }}</a>
                        @endforeach
                    </section>
                @endif
            @endforeach
        </nav>
    </aside>

    <div class="main">
        <header class="topbar">
            <div class="topbar-right">
                <span class="scope"><strong>نطاق العمل:</strong> {{ $selectedBranchName }}</span>
                <span class="account-name">{{ $adminUser->name }}</span>
                <span class="account-label">{{ [
                    'super_admin'=>'مدير النظام', 'branch_director'=>'مدير الفرع', 'vice_principal'=>'الوكيل',
                    'finance_manager'=>'المدير المالي', 'accountant'=>'المحاسب', 'teacher'=>'المعلم',
                ][$adminUser->role] ?? $adminUser->role }}</span>
                @if(request()->attributes->get('is_demo_workspace'))
                    <span class="pill pill-gold">وضع الديمو المستقل (حد: فرعين / 30 طالب)</span>
                @endif
            </div>
            <div class="topbar-left">
                @if(request()->attributes->get('is_demo_workspace'))
                    <form method="POST" action="/demo/exit" style="margin:0;">
                        @csrf
                        <button type="submit" class="btn btn-gold btn-sm">إنهاء الديمو</button>
                    </form>
                @endif
                @if($isGlobal && request()->routeIs('admin.financial-ledger', 'admin.invoice-tax'))
                    <form method="GET" action="{{ route(request()->route()->getName()) }}" style="display:flex;align-items:center;gap:6px;">
                        <select name="branch_id" onchange="this.form.submit()" aria-label="{{ request()->routeIs('admin.financial-ledger') ? 'تبديل فرع التقرير' : 'تبديل فرع ضريبة الفواتير' }}">
                            <option value="" disabled @selected($selectedBranchId === null)>اختر فرعاً</option>
                            @foreach($switcherBranches as $b)
                                <option value="{{ $b->id }}" @selected($selectedBranchId === (int) $b->id)>{{ $b->name }} ({{ $b->currency_code }})</option>
                            @endforeach
                        </select>
                    </form>
                @elseif($isGlobal)
                    <form method="POST" action="/admin/branch-switch" style="display:flex;align-items:center;gap:6px;">
                        @csrf
                        <select name="branch_id" onchange="this.form.submit()" aria-label="تبديل الفرع">
                            <option value="all" {{ $selectedBranchId === null ? 'selected' : '' }}>جميع الأفرع</option>
                            @foreach($switcherBranches as $b)
                                <option value="{{ $b->id }}" {{ $selectedBranchId === (int) $b->id ? 'selected' : '' }}>
                                    {{ $b->name }} ({{ $b->currency_code }})
                                </option>
                            @endforeach
                        </select>
                    </form>
                @endif

                <form method="POST" action="/admin/logout" style="margin:0;">
                    @csrf
                    <button type="submit" class="btn btn-outline btn-sm">تسجيل الخروج</button>
                </form>
            </div>
        </header>

        <main class="content">
            @if(session('status_msg'))
                <div class="alert alert-success">{{ session('status_msg') }}</div>
            @endif
            @if(session('error_msg'))
                <div class="alert alert-danger">{{ session('error_msg') }}</div>
            @endif
            @if($errors->any())
                <div class="alert alert-danger">
                    @foreach($errors->all() as $err)
                        <div>{{ $err }}</div>
                    @endforeach
                </div>
            @endif

            @yield('content')
        </main>
    </div>
</div>
<script>
    (() => {
        const menu = document.getElementById('admin-nav');
        const control = document.getElementById('admin-menu-toggle');
        const mobile = window.matchMedia('(max-width: 900px)');
        const setOpen = (open) => { menu.hidden = !open; control.setAttribute('aria-expanded', String(open)); };
        const sync = () => setOpen(!mobile.matches);
        sync(); mobile.addEventListener('change', sync);
        control.addEventListener('click', () => setOpen(menu.hidden));
        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape' && mobile.matches && !menu.hidden) { setOpen(false); control.focus(); }
        });
    })();
</script>
</body>
</html>
