@extends('admin.layout')
@section('title', 'ملف الطالب')
@section('content')
<style>
.student-profile{max-width:1050px;margin-inline:auto;min-width:0}
.student-profile h1,.student-profile h2{margin:0 0 8px}
.profile-head{display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:12px;margin-bottom:16px}
.profile-head h1{font-size:clamp(1.45rem,4vw,2.08rem)}
.profile-meta{display:flex;flex-wrap:wrap;gap:7px;margin-top:10px}
.profile-columns{display:grid;grid-template-columns:minmax(0,.9fr) minmax(0,1.1fr);gap:14px;align-items:start}
.profile-columns .card{min-width:0;margin:0}
.profile-fields{display:grid;gap:10px;margin:12px 0}
.profile-fields label{display:grid;gap:3px}
.profile-fields input,.activation-link{width:100%;max-width:100%;min-height:42px;padding:8px 10px;border:1px solid var(--border);border-radius:8px;color:inherit;background:var(--surface,#fff);font:inherit}
.profile-columns button{min-height:42px;white-space:normal}
.profile-note{color:var(--text-muted);margin:2px 0 10px}
.portal-row{border-top:1px solid var(--border);padding:12px 0}
.portal-row:last-child{padding-bottom:0}
.portal-row-head{display:flex;flex-wrap:wrap;gap:8px;justify-content:space-between;align-items:center}
.portal-row form [type=checkbox]{width:18px;height:18px;flex:none}
.portal-row label{display:flex;align-items:center;gap:8px;margin-block:8px;font-size:.9rem}
.portal-actions{display:flex;flex-wrap:wrap;gap:7px}
.invite-result:not([hidden]){display:grid;gap:9px;border:1px solid var(--border);border-radius:9px;background:var(--surface-2,#f1f8f6);padding:11px;margin-top:9px}
.profile-feedback:not(:empty){padding:8px 10px;border-inline-start:3px solid var(--primary,#187c69)}
@media(max-width:850px){.profile-columns{grid-template-columns:1fr}}
</style>
<div class="student-profile">
    <div class="section-tag">الأفرع والطلاب / ملف الطالب</div>
    <header class="profile-head">
        <div>
            <h1>ملف الطالب: {{ $student->full_name }}</h1>
            <div class="profile-meta">
                <span class="pill">الرقم الأكاديمي: <bdi>{{ $student->academic_code }}</bdi></span>
                <span class="pill">{{ $student->branch_name }}</span>
                <span class="pill">{{ $student->grade_level }}</span>
            </div>
        </div>
        <a class="btn btn-outline" href="{{ url('/admin/branches') }}">الأفرع والطلاب</a>
    </header>
    @if(session('status_msg'))<p class="profile-feedback" role="status">{{ session('status_msg') }}</p>@endif
    @if($canEdit)
    <div class="profile-columns">
        <section class="card" aria-labelledby="profile-edit">
            <h2 id="profile-edit">تعديل البيانات</h2>
            <p class="profile-note">هنا بتصحّح الاسم والرقم الوطني فقط. الرقم الأكاديمي والفواتير ما بتتغيّر.</p>
            @if($errors->any())<div class="profile-feedback" role="alert">{{ $errors->first() }}</div>@endif
            <form method="post" action="{{ route('admin.students.update', ['student' => $student->id]) }}">
                @csrf
                <input type="hidden" name="profile_version" value="{{ $student->profile_version }}">
                <div class="profile-fields">
                    <label>اسم الطالب <input name="full_name" value="{{ $errors->has('profile_version') ? $student->full_name : old('full_name', $student->full_name) }}" required minlength="4" maxlength="180" autocomplete="off"></label>
                    <label>الرقم الوطني (اختياري) <input name="student_national_id" value="{{ $errors->has('profile_version') ? $student->student_national_id : old('student_national_id', $student->student_national_id) }}" maxlength="32" dir="auto" autocomplete="off"></label>
                </div>
                <button type="submit" class="btn btn-primary">حفظ البيانات</button>
            </form>
            <p class="profile-note" style="margin-top:12px">تعديل الصف والفصل أو النقل من القيد السنوي. صلة ولي الأمر بتتراجع بشكل منفصل.</p>
        </section>
        <section class="card" aria-labelledby="profile-portal">
            <h2 id="profile-portal">حسابات البوابة</h2>
            <p class="profile-note">إتاحة البوابة هنا بتخص الطالب ده فقط. النظام ما برسّل أي رسائل.</p>
            @if($legacyPortal)<p class="profile-feedback">في وصول مسجّل بالطريقة القديمة. ما اتغيّر.</p>@endif
            @php($labels = ['unverified' => 'الصلة غير مؤكدة', 'enabled' => 'مفعّل', 'ambiguous' => 'يحتاج مراجعة الحسابات', 'pending' => 'في انتظار التفعيل', 'existing' => 'في حساب موجود', 'none' => 'غير مفعّل'])
            @foreach($portalRows as $recipient => $row)
                <div class="portal-row" data-recipient="{{ $recipient }}">
                    <div class="portal-row-head">
                        <strong>{{ $row['label'] }}@if($row['name'] && $recipient !== 'student'): {{ $row['name'] }}@endif</strong>
                        <span data-status class="pill {{ $row['state'] === 'enabled' ? 'pill-green' : '' }}">{{ $labels[$row['state']] }}</span>
                    </div>
                    @if(!$row['effective'])<small>البوابة غير مفعّلة في الباقة الحالية.</small>@endif
                    @if(in_array($row['state'], ['none','existing','pending']) || $row['revocable'])
                        <form data-portal-form method="post" action="{{ route('admin.students.portal', ['student' => $student->id, 'recipient' => $recipient]) }}">
                            @csrf
                            @if($row['guardianId'])<input type="hidden" name="guardian_id" value="{{ $row['guardianId'] }}">@endif
                            <label><input type="checkbox" name="confirmed" value="1" required> {{ $recipient === 'student' ? 'تأكدت من هوية الطالب' : 'راجعت الصلة وأؤكد هذا الإجراء' }}</label>
                            <div class="portal-actions">
                                @if($row['effective'] && !$row['revocable'])
                                    <button type="submit" class="btn btn-primary" value="prepare">{{ $row['state'] === 'existing' ? 'إتاحة لهذا الطالب' : ($row['state'] === 'pending' ? 'توليد رابط بديل' : 'توليد رابط تفعيل') }}</button>
                                @endif
                                @if($row['state'] === 'pending')<button type="submit" class="btn btn-outline" value="cancel">إلغاء الرابط</button>@endif
                                @if($row['revocable'])<button type="submit" class="btn btn-outline" value="revoke">إيقاف الوصول لهذا الطالب</button>@endif
                            </div>
                        </form>
                    @endif
                    <div class="profile-feedback" data-feedback role="status"></div>
                    <div class="invite-result" data-invite hidden>
                        <small>الرابط صالح ٤٨ ساعة ولمرة واحدة. أرسله بنفسك للشخص الصحيح في واتساب. الرابط البديل يلغي الرابط السابق.</small>
                        <input class="activation-link" data-url readonly type="text" dir="ltr" aria-label="رابط التفعيل">
                        <div class="portal-actions">
                            <button class="btn btn-outline" type="button" data-copy>نسخ الرابط</button>
                            <button class="btn btn-outline" type="button" data-share hidden>مشاركة</button>
                        </div>
                    </div>
                </div>
            @endforeach
        </section>
    </div>
    @endif
</div>
<script src="{{ asset('js/student-profile.js') }}" defer></script>
@endsection
