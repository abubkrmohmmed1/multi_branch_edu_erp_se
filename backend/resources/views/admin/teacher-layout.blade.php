<!doctype html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title', 'مساحة المعلم')</title>
    <style>
        /* نفس هوية شاشات الإدارة: نفس الألوان والخط والحدود. */
        :root {
            color-scheme: light;
            --bg-cream: #F5F4ED;
            --bg-card: #FFFFFF;
            --green: #1B4332;
            --green-dark: #133024;
            --green-soft: #E9F0EC;
            --gold: #C8963E;
            --gold-soft: #FBF4E6;
            --border: #E2E3D8;
            --text: #202B25;
            --text-muted: #4C5E53;
            --danger: #9B2226;
            --danger-soft: #FDECEC;
            /* أسماء قديمة مستخدمة في صفحات المعلم */
            --ink: var(--text);
            --muted: var(--text-muted);
            --line: var(--border);
            --blue: var(--green);
            --paper: var(--bg-card);
            --bg: var(--bg-cream);
        }
        * { box-sizing: border-box; }
        body { margin: 0; background: var(--bg-cream); color: var(--text); font: 1rem/1.65 Tahoma, "Segoe UI", Arial, sans-serif; }
        .bar { background: var(--bg-card); border-bottom: 1px solid var(--border); }
        .wrap { width: min(calc(100% - 2rem), 1120px); margin-inline: auto; }
        .bar-inner { min-height: 62px; display: flex; align-items: center; justify-content: space-between; gap: 12px; padding-block: 10px; flex-wrap: wrap; }
        .bar-inner strong { font-size: 1.02rem; color: var(--green); }
        .bar-account { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; color: var(--text-muted); font-size: 12px; }
        .bar-account .account-name { color: var(--text); font-weight: 700; font-size: 13px; }
        .tools { display: flex; align-items: center; flex-wrap: wrap; gap: 8px; }
        .tools select { padding: 7px 10px; border: 1px solid var(--border); border-radius: 8px; font: inherit; font-size: 12px; background: #fff; color: var(--text); }
        main { padding-block: clamp(18px, 3vw, 30px); }
        h1,h2,h3,p { margin: 0; overflow-wrap: anywhere; }
        h1 { font-size: clamp(1.5rem, 3vw, 2rem); line-height: 1.35; color: var(--green); }
        h2 { font-size: 1.25rem; color: var(--green); }
        h3 { font-size: 1.05rem; color: var(--green); }
        p { color: var(--text-muted); }
        a { color: var(--green); text-underline-offset: 3px; }
        a:hover { text-decoration: underline; }
        .hero { padding: clamp(16px, 2.4vw, 24px); background: var(--green-soft); border: 1px solid #B7D1C2; border-radius: 14px; margin-bottom: 16px; }
        .hero p { margin-top: 5px; }
        .stats { margin-top: 14px; display: flex; flex-wrap: wrap; gap: 10px; }
        .stat { min-width: min(130px, 100%); border-radius: 10px; background: var(--bg-card); border: 1px solid var(--border); padding: 8px 14px; }
        .stat strong { font-size: 1.2rem; color: var(--green); display: block; }
        .section-grid { display: grid; grid-template-columns: repeat(2,minmax(0,1fr)); gap: 14px; margin-top: 12px; }
        .card { background: var(--bg-card); border: 1px solid var(--border); border-radius: 14px; padding: 18px; min-width: 0; }
        .subject-grid { display: grid; grid-template-columns: repeat(2,minmax(0,1fr)); gap: 9px; margin-top: 12px; }
        .subject { background: var(--bg-cream); border: 1px solid var(--border); border-radius: 10px; padding: 10px; min-width: 0; }
        .subject a { display: inline-block; margin-top: 4px; }
        .button {
            display: inline-flex; align-items: center; justify-content: center; gap: 6px;
            padding: 7px 13px; border-radius: 9px; border: 1px solid var(--border);
            background: var(--bg-card); color: var(--green); font: inherit; font-size: 13px; font-weight: 600;
            text-decoration: none; cursor: pointer;
        }
        .button:hover { background: var(--bg-cream); text-decoration: none; }
        .primary { background: var(--green); border-color: var(--green); color: #fff; }
        .primary:hover { background: var(--green-dark); }
        :focus-visible { outline: 3px solid var(--gold); outline-offset: 3px; }
        @include('admin.work-card-style')
        .teacher-home-hero { padding:clamp(16px, 2vw, 22px); }
        .teacher-home-hero .stats { margin-top:10px; }
        .teacher-home-sections { grid-template-columns:repeat(auto-fit,minmax(min(100%,430px),1fr)); }
        .teacher-home-sections .subject-grid { grid-template-columns:repeat(auto-fit,minmax(min(100%,230px),1fr)); }
        .teacher-tools { display:grid; grid-template-columns:repeat(auto-fit,minmax(min(100%,185px),1fr)); gap:7px; margin-block-start:10px; }
        .teacher-tools .work-card { padding:8px 10px; min-height:43px; }
        .teacher-agenda { display:grid; grid-template-columns:repeat(auto-fit,minmax(min(100%,240px),1fr)); gap:10px; margin-block:10px 0; }
        .teacher-agenda article p { margin-block:6px 10px; }
        @media (max-width:520px) { .teacher-agenda, .subject-grid { grid-template-columns:1fr; } }
        .password { max-width: 460px; margin: auto; }
        form.stack { display: grid; gap: 12px; margin-top: 12px; }
        label { display: grid; gap: 4px; font-size: 13px; font-weight: 600; color: var(--text-muted); }
        input { width: 100%; padding: 8px 11px; border: 1px solid var(--border); border-radius: 8px; font: inherit; background: #fff; color: var(--text); }
        .errors { color: var(--danger); background: var(--danger-soft); border: 1px solid #F5B7B1; border-radius: 10px; padding: 10px 14px; list-style: none; }
        .people { list-style: none; margin: 0; padding: 0; }
        .people li { display: flex; justify-content: space-between; gap: 16px; padding: 8px 0; border-bottom: 1px solid var(--border); }
        .lesson-form { display: flex; flex-wrap: wrap; align-items: end; gap: 8px; margin-block: 8px; }
        .lesson-people select { width: min(100%, 165px); }
        .lesson-people li { align-items: center; }
        @media (max-width: 480px) { .lesson-people li { flex-wrap: wrap; } .lesson-people select { width: 100%; } }
        .roster-links { display: flex; flex-wrap: wrap; gap: 12px; margin-top: 12px; }
        .tool-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 14px; align-items: start; }
        .form-row { display: grid; grid-template-columns: repeat(2,minmax(0,1fr)); gap: 10px; }
        select, textarea { min-width: 0; width: 100%; padding: 8px 11px; border: 1px solid var(--border); border-radius: 8px; font: inherit; background: #fff; color: var(--text); }
        textarea { min-height: 70px; resize: vertical; }
        .notice { margin-block: 10px; font-weight: 600; color: var(--green); background: var(--green-soft); border: 1px solid #B7D1C2; border-radius: 10px; padding: 10px 14px; }
        .saved-item { padding: 10px 0; border-bottom: 1px solid var(--border); }
        .preline { white-space: pre-line; }
        summary { cursor: pointer; color: var(--green); }
        @media (max-width: 690px) { .tool-grid { grid-template-columns: 1fr; } }
        @media (max-width: 690px) { .section-grid { grid-template-columns: 1fr; } }
        @media (max-width: 385px) { .bar-inner { align-items: flex-start; flex-direction: column; } .subject-grid { grid-template-columns: 1fr; } }
    </style>
    <script>
        window.addEventListener('pageshow', (event) => { if (event.persisted) window.location.reload(); });
    </script>
</head>
<body>
<header class="bar"><div class="wrap bar-inner">
    <strong>@yield('brand', 'مساحة المعلم')</strong>
    @if(isset($adminUser) || isset($switchableRoles))
        <div class="bar-account">
            @isset($adminUser)<span class="account-name">{{ $adminUser->name }}</span>@endisset
            @isset($switchableRoles)
                @if(count($switchableRoles) > 1)
                    <form method="POST" action="{{ route('admin.active-role') }}" style="margin:0;">@csrf
                        <select name="role" onchange="this.form.submit()" aria-label="تبديل الواجهة">
                            @foreach($switchableRoles as $code => $label)
                                <option value="{{ $code }}" @selected(($activeRole ?? null) === $code)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </form>
                @endif
            @endisset
        </div>
    @endif
    <div class="tools">
        @yield('header-tools')
        <form method="post" action="{{ route('admin.staff.logout') }}">@csrf<button class="button" type="submit">خروج</button></form>
    </div>
</div></header>
<main class="wrap">@yield('content')</main>
</body>
</html>
