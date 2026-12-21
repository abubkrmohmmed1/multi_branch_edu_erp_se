<!doctype html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>تفعيل بوابة الأسرة والطالب</title>
    <style nonce="{{ $nonce }}">
        *{box-sizing:border-box}body{margin:0;background:#edf6f2;color:#143029;font:16px/1.65 system-ui,sans-serif}
        main{width:min(440px,calc(100% - 26px));margin:clamp(20px,9vh,90px) auto;background:white;border:1px solid #c7ddd5;border-radius:17px;padding:clamp(17px,5vw,30px)}
        h1{font-size:1.65rem;line-height:1.3;margin:5px 0 10px}p{margin:8px 0 14px}label{display:block;margin:10px 0;font-weight:650}
        input{font:inherit;width:100%;padding:9px;border:1px solid #729e90;border-radius:7px;min-height:45px}
        button{font:inherit;font-weight:700;padding:10px;border:0;border-radius:8px;color:white;background:#156951;width:100%;min-height:46px;margin:10px 0 0;cursor:pointer}
        button:disabled{opacity:.6;cursor:default}small{color:#396155}output{display:block;padding:12px;border-radius:8px;background:#edf6f2;text-align:center;letter-spacing:2px;font-weight:700}
        [role=alert]{color:#8c2d17;font-weight:650}
    </style>
</head>
<body>
<main>
    <small>بوابة الأسرة والطالب</small>
    @if($username)
        <h1>حسابك اتفعّل</h1>
        <p>افتح تطبيق البوابة وسجّل دخولك بالاسم ده وبكلمة المرور البتختارها. ما محتاج بريد إلكتروني.</p>
        <output aria-label="اسم الدخول"><bdi id="username">{{ $username }}</bdi></output>
        <button id="copy-username" type="button" hidden>نسخ اسم الدخول</button>
    @else
        <h1>فعّل حسابك</h1>
        <p>اختار كلمة مرور من ٨ أحرف على الأقل. الرابط بيشتغل مرة واحدة.</p>
        @if($error)<p role="alert">{{ $error }}</p>@endif
        <p id="missing-link" role="alert" hidden>افتح الرابط الكامل البعتته المدرسة في واتساب.</p>
        <form id="activation" method="post" action="{{ route('portal.activate', [], false) }}">
            @csrf
            <input type="hidden" name="token" value="{{ $token }}">
            <label>كلمة المرور <input name="password" type="password" dir="auto" autocomplete="new-password" minlength="8" maxlength="72" required></label>
            <label>اكتب كلمة المرور مرة تانية <input name="password_confirmation" type="password" dir="auto" autocomplete="new-password" minlength="8" maxlength="72" required></label>
            <button type="submit" disabled>تفعيل الحساب</button>
        </form>
    @endif
</main>
<script nonce="{{ $nonce }}">
    const form = document.getElementById('activation');
    if (form) {
        const fromLink = location.hash.slice(1);
        const token = form.elements.namedItem('token');
        if (/^[A-Za-z0-9]{64}$/.test(fromLink)) token.value = fromLink;
        if (location.hash) history.replaceState(null, '', location.pathname);
        if (/^[A-Za-z0-9]{64}$/.test(token.value)) form.querySelector('button').disabled = false;
        else {
            form.hidden = true;
            @if(!$error) document.getElementById('missing-link').hidden = false; @endif
        }
    }
    const copy = document.getElementById('copy-username');
    if (copy && navigator.clipboard) {
        copy.hidden = false;
        copy.addEventListener('click', async () => {
            try { await navigator.clipboard.writeText(document.getElementById('username').textContent); copy.textContent = 'تم النسخ'; }
            catch { copy.textContent = 'حدّد اسم الدخول وانسخه'; }
        });
    }
</script>
</body>
</html>
