<!doctype html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title', 'مساحة المعلم')</title>
    <style>
        :root { color-scheme: light; --ink: #10283c; --muted: #425e71; --line: #d4e1e8; --blue: #075d76; --paper: #fff; --bg: #f0f6f8; }
        * { box-sizing: border-box; }
        body { margin: 0; background: var(--bg); color: var(--ink); font: 1rem/1.65 system-ui, sans-serif; }
        .bar { background: #102e42; color: white; }
        .wrap { width: min(calc(100% - 2rem), 1040px); margin-inline: auto; }
        .bar-inner { min-height: 64px; display: flex; align-items: center; justify-content: space-between; gap: 12px; padding-block: 10px; }
        .bar-inner strong { font-size: 1.08rem; }
        .tools { display: flex; align-items: center; flex-wrap: wrap; gap: 8px; }
        main { padding-block: clamp(24px, 5vw, 54px); }
        h1,h2,h3,p { margin: 0; overflow-wrap: anywhere; }
        h1 { font-size: clamp(1.8rem, 4vw, 2.6rem); line-height: 1.3; }
        h2 { font-size: 1.4rem; }
        h3 { font-size: 1.12rem; }
        p { color: var(--muted); }
        .hero { padding: clamp(17px, 3vw, 30px); background: #e3f1f3; border: 1px solid #bfdce3; border-radius: 22px; margin-bottom: 22px; }
        .hero p { margin-top: 5px; }
        .stats { margin-top: 16px; display: flex; flex-wrap: wrap; gap: 10px; }
        .stat { min-width: min(130px, 100%); border-radius: 12px; background: white; padding: 8px 14px; }
        .stat strong { font-size: 1.25rem; color: var(--blue); display: block; }
        .section-grid { display: grid; grid-template-columns: repeat(2,minmax(0,1fr)); gap: 14px; margin-top: 12px; }
        .card { background: var(--paper); border: 1px solid var(--line); border-radius: 18px; padding: 18px; min-width: 0; }
        .subject-grid { display: grid; grid-template-columns: repeat(2,minmax(0,1fr)); gap: 9px; margin-top: 12px; }
        .subject { background: #f5f9fb; border: 1px solid var(--line); border-radius: 12px; padding: 10px; min-width: 0; }
        .subject a { display: inline-block; margin-top: 4px; }
        a { color: var(--blue); text-underline-offset: 3px; }
        .button { display: inline-block; padding: 7px 11px; border-radius: 9px; border: 1px solid currentColor; color: inherit; background: transparent; text-decoration: none; font: inherit; cursor: pointer; }
        :focus-visible { outline: 3px solid #d98d00; outline-offset: 3px; }
        :root { --bg-card:var(--paper); --green:var(--blue); --green-soft:#e3f1f3; --text:var(--ink); --text-muted:var(--muted); --border:var(--line); }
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
        label { display: grid; gap: 4px; }
        input { width: 100%; padding: 10px; border: 1px solid #8da8b6; border-radius: 8px; font: inherit; }
        .primary { background: var(--blue); color: white; }
        .errors { color: #871338; }
        .people { list-style: none; margin: 0; padding: 0; }
        .people li { display: flex; justify-content: space-between; gap: 16px; padding: 8px 0; border-bottom: 1px solid var(--line); }
        .lesson-form { display: flex; flex-wrap: wrap; align-items: end; gap: 8px; margin-block: 8px; }
        .lesson-people select { width: min(100%, 165px); }
        .lesson-people li { align-items: center; }
        @media (max-width: 480px) { .lesson-people li { flex-wrap: wrap; } .lesson-people select { width: 100%; } }
        .roster-links { display: flex; flex-wrap: wrap; gap: 12px; margin-top: 12px; }
        .tool-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 14px; align-items: start; }
        .form-row { display: grid; grid-template-columns: repeat(2,minmax(0,1fr)); gap: 10px; }
        select, textarea { min-width: 0; width: 100%; padding: 9px; border: 1px solid #8da8b6; border-radius: 8px; font: inherit; background: white; }
        textarea { min-height: 70px; resize: vertical; }
        .notice { margin-block: 10px; font-weight: bold; color: #215155; }
        .saved-item { padding: 10px 0; border-bottom: 1px solid var(--line); }
        .preline { white-space: pre-line; }
        summary { cursor: pointer; color: var(--blue); }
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
    <div class="tools">
        @yield('header-tools')
        <form method="post" action="{{ route('admin.staff.logout') }}">@csrf<button class="button" type="submit">خروج</button></form>
    </div>
</div></header>
<main class="wrap">@yield('content')</main>
</body>
</html>
