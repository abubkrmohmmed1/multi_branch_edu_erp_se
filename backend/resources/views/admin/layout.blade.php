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
    </style>
</head>
<body>
<div class="shell">
    <aside class="sidebar">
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

        <nav class="nav">
            <a href="/admin" class="{{ $activeNav === 'overview' ? 'active' : '' }}">نظرة عامة (KPIs)</a>
            @if(!empty($navVisibility['branches']))
                <a href="/admin/branches" class="{{ $activeNav === 'branches' ? 'active' : '' }}">الأفرع والقبول والطلاب</a>
            @endif
            @if(!empty($navVisibility['finance']))
                <a href="/admin/finance" class="{{ $activeNav === 'finance' ? 'active' : '' }}">المالية وإشعارات بنكك</a>
            @endif
            @if(!empty($navVisibility['hr']))
                <a href="/admin/hr" class="{{ $activeNav === 'hr' ? 'active' : '' }}">الموارد البشرية والباركود</a>
            @endif
            @if(!empty($navVisibility['courses']))
                <a href="/admin/courses" class="{{ $activeNav === 'courses' ? 'active' : '' }}">المقررات والمرئيات و AI</a>
            @endif
            @if(!empty($navVisibility['reports']))
                <a href="/admin/reports" class="{{ $activeNav === 'reports' ? 'active' : '' }}">التقارير والمستشار الذكي</a>
            @endif
            @if(!empty($navVisibility['audit_logs']))
                <a href="/admin/audit-logs" class="{{ $activeNav === 'audit_logs' ? 'active' : '' }}">سجل المراجعة والتدقيق</a>
            @endif
            @if(!empty($navVisibility['institution']))
                <a href="/admin/institution" class="{{ $activeNav === 'institution' ? 'active' : '' }}">المؤسسة والأدوار</a>
            @endif
        </nav>
    </aside>

    <div class="main">
        <header class="topbar">
            <div class="topbar-right">
                <span class="pill pill-green">{{ $adminUser->name }}</span>
                <span class="pill pill-gold">{{ $adminUser->role }}</span>
                <span class="pill">النطاق: {{ $selectedBranchName }}</span>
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
                @if($isGlobal)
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
</body>
</html>
