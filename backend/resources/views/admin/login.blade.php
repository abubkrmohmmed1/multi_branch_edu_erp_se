<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title>تسجيل دخول الإدارة — {{ $institution->institution_name ?? 'المؤسسة التعليمية' }}</title>
    <style>
        body {
            margin: 0;
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            background: #FAF7F0;
            color: #1D2923;
            font-family: Tahoma, "Segoe UI", Arial, sans-serif;
            padding: 16px;
        }
        .login-card {
            background: #FFFFFF;
            border: 1px solid #E6E0D3;
            border-top: 4px solid #C8963E;
            border-radius: 16px;
            padding: 28px;
            width: 100%;
            max-width: 420px;
            box-shadow: 0 8px 24px rgba(27, 67, 50, 0.06);
        }
        .logo-box {
            width: 56px;
            height: 56px;
            border-radius: 12px;
            background: #1B4332;
            color: #fff;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 22px;
            font-weight: 700;
            margin-bottom: 12px;
            overflow: hidden;
        }
        .logo-box img { width: 100%; height: 100%; object-fit: cover; }
        h1 { margin: 0 0 6px; font-size: 20px; color: #1B4332; }
        p { margin: 0 0 18px; font-size: 13px; color: #5A6B62; }
        label { display: block; font-size: 13px; font-weight: 600; margin-bottom: 6px; color: #1D2923; }
        input {
            width: 100%;
            box-sizing: border-box;
            padding: 10px 12px;
            border: 1px solid #E6E0D3;
            border-radius: 9px;
            margin-bottom: 14px;
            font-family: inherit;
            font-size: 14px;
        }
        button {
            width: 100%;
            padding: 11px;
            background: #1B4332;
            color: #fff;
            border: none;
            border-radius: 9px;
            font-family: inherit;
            font-size: 14px;
            font-weight: 700;
            cursor: pointer;
        }
        button:hover { background: #133024; }
        .alert {
            padding: 10px 12px;
            border-radius: 8px;
            font-size: 13px;
            margin-bottom: 14px;
            font-weight: 600;
        }
        .alert-danger { background: #FDECEC; color: #9B2226; border: 1px solid #F5B7B1; }
        .alert-success { background: #E8F5E9; color: #1B4332; border: 1px solid #B7D1C2; }
    </style>
</head>
<body>
<div class="login-card">
    <div class="logo-box">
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
    <h1>{{ $institution->institution_name ?? 'المؤسسة التعليمية' }}</h1>
    <p>بوابة الإدارة المدرسية الموحدة — دخول الموظفين والإداريين فقط</p>

    @if(session('error_msg'))
        <div class="alert alert-danger">{{ session('error_msg') }}</div>
    @endif
    @if(session('status_msg'))
        <div class="alert alert-success">{{ session('status_msg') }}</div>
    @endif
    @if($errors->any())
        <div class="alert alert-danger">{{ $errors->first() }}</div>
    @endif

    <form method="POST" action="/admin/login">
        @csrf
        <label for="email">البريد الإلكتروني</label>
        <input id="email" type="email" name="email" value="{{ old('email') }}" required autofocus placeholder="admin@madar.edu" />

        <label for="password">كلمة المرور</label>
        <input id="password" type="password" name="password" required placeholder="••••••••" />

        <button type="submit">دخول لوحة الإدارة</button>
    </form>
</div>
</body>
</html>
