@extends('admin.layout')

@section('title', 'المؤسسة وصلاحيات الأدوار')

@section('content')
<div class="page-head">
    <div>
        <h1>هوية المؤسسة والميزات وصلاحيات الأدوار</h1>
        <p>عرض بيانات المؤسسة والباقات المفعلة من مقدم الخدمة، وإدارة مصفوفة الصلاحيات للأدوار.</p>
    </div>
    <a href="/provider/console" class="btn btn-outline">لوحة مقدم الخدمة (/provider/console)</a>
</div>

<div class="grid grid-2" style="margin-bottom:18px;">
    <div class="card">
        <h2 class="card-title">بيانات المؤسسة</h2>
        <table>
            <tbody>
                <tr><th>اسم المؤسسة</th><td><strong>{{ $institution->institution_name ?? 'المؤسسة التعليمية' }}</strong></td></tr>
                <tr><th>ترويسة الامتحانات</th><td>{{ $institution->exam_header_subtitle ?? '—' }}</td></tr>
                <tr><th>الحد الشهري لطلبات AI</th><td>{{ $institution->ai_monthly_request_limit ?? 100 }}</td></tr>
                <tr><th>الحد الشهري لرموز AI</th><td>{{ number_format((int) ($institution->ai_monthly_token_limit ?? 250000)) }}</td></tr>
            </tbody>
        </table>
        @if($adminUser->role === 'super_admin')
            <a href="{{ route('admin.invoice-print-contact', absolute: false) }}" class="btn btn-outline" style="margin-top:12px;">بيانات التواصل على الفواتير</a>
        @endif
    </div>

    <div class="card">
        <h2 class="card-title">
            <span>الميزات الإضافية (للقراءة فقط)</span>
            <span class="pill pill-gold">تُدار عبر مقدم الخدمة</span>
        </h2>
        <div style="display:flex;flex-wrap:wrap;gap:8px;">
            @foreach($addons as $key => $enabled)
                <span class="pill {{ $enabled ? 'pill-green' : 'pill-danger' }}">
                    {{ $key }}: {{ $enabled ? 'مفعل' : 'معطل' }}
                </span>
            @endforeach
        </div>
    </div>
</div>

<div class="card">
    <h2 class="card-title">صلاحيات الأدوار الوظيفية</h2>
    @foreach($roles as $role)
        <div style="border:1px solid var(--border);border-radius:12px;padding:14px;margin-bottom:14px;background:var(--bg-cream);">
            <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;margin-bottom:10px;">
                <div>
                    <strong style="color:var(--green);">{{ $role->display_name_ar }}</strong>
                    <code>({{ $role->code }})</code>
                </div>
                <span class="pill pill-gold">النطاق: {{ $role->scope }}</span>
            </div>

            <form method="POST" action="/admin/roles/{{ $role->code }}">
                @csrf
                <div style="display:flex;flex-wrap:wrap;gap:10px;margin-bottom:10px;">
                    @foreach($allPermissions as $perm)
                        <label style="display:inline-flex;align-items:center;gap:5px;font-size:12px;background:#fff;padding:4px 8px;border-radius:6px;border:1px solid var(--border);">
                            <input
                                type="checkbox"
                                name="permissions[]"
                                value="{{ $perm }}"
                                {{ in_array($perm, $role->permissions_list, true) ? 'checked' : '' }}
                                {{ $adminUser->role !== 'super_admin' ? 'disabled' : '' }}
                            />
                            <code>{{ $perm }}</code>
                        </label>
                    @endforeach
                </div>
                @if($adminUser->role === 'super_admin')
                    <button type="submit" class="btn btn-sm">حفظ صلاحيات {{ $role->code }}</button>
                @endif
            </form>
        </div>
    @endforeach
</div>
@endsection
