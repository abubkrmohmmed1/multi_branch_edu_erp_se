@extends('admin.layout')

@section('title', 'الأدوار الإلزامية والإسناد')

@section('content')
<div class="page-head">
    <div>
        <h1>الأدوار الإلزامية والإسناد</h1>
        <p>كل فرع لازم يكون فيه شخص مسمّى لكل دور أساسي. الموظف ممكن يحمل أكتر من دور، وكل إسناد أو سحب بيتسجل في سجل التدقيق.</p>
    </div>
    @if($branches->count() > 1)
        <form method="GET" action="{{ route('admin.staff-roles.index') }}" style="display:flex;align-items:center;gap:8px;">
            <select name="branch_id" onchange="this.form.submit()" aria-label="اختيار الفرع">
                @foreach($branches as $option)
                    <option value="{{ $option->id }}" @selected((int) $option->id === $branchId)>{{ $option->name }}</option>
                @endforeach
            </select>
        </form>
    @endif
</div>

@foreach($coverage as $branch)
    <div class="card" style="margin-bottom:16px;">
        <h2 class="card-title">
            <span>{{ $branch['branch_name'] }}</span>
            @if($branch['missing'] === [])
                <span class="pill pill-green">التغطية كاملة</span>
            @else
                <span class="pill pill-danger">{{ count($branch['missing']) }} دور ناقص</span>
            @endif
        </h2>
        @if($branch['missing'] !== [])
            <p style="color:var(--danger);font-size:13px;">ناقص: {{ implode('، ', $branch['missing']) }}. التغطية إلزامية: سير النتائج ما بيتشغّلش في الفرع قبل ما كل دور أساسي يكون ليه شخص مسمّى.</p>
        @endif
        <table>
            <thead><tr><th>الدور</th><th>الشخص المسمّى</th><th></th></tr></thead>
            <tbody>
                @foreach($branch['roles'] as $code => $role)
                    <tr>
                        <th>{{ $role['label'] }}</th>
                        <td>
                            @if($role['holders'] === [])
                                <span class="pill pill-danger">ما في شخص مسمّى</span>
                            @else
                                {{ implode('، ', $role['holders']) }}
                            @endif
                        </td>
                        <td style="width:180px;">
                            @if($canAssign && $role['holders'] === [])
                                <form method="post" action="{{ route('admin.staff-roles.assign-self') }}" style="margin:0;">@csrf
                                    <input type="hidden" name="branch_id" value="{{ $branch['branch_id'] }}">
                                    <input type="hidden" name="role_code" value="{{ $code }}">
                                    <button type="submit" class="btn btn-outline btn-sm">أنا بقوم بالدور</button>
                                </form>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
@endforeach

<div class="grid grid-2">
    <div class="card">
        <h2 class="card-title">الإسنادات الحالية</h2>
        @if($assignments->isEmpty())
            <p style="color:var(--text-muted);">ما في إسنادات في الفرع ده.</p>
        @else
            <table>
                <thead><tr><th>الموظف</th><th>الدور والنطاق</th><th></th></tr></thead>
                <tbody>
                    @foreach($assignments as $row)
                        <tr>
                            <th>{{ $row->user_name }}</th>
                            <td>
                                {{ $roleOptions->firstWhere('code', $row->role_code)?->display_name_ar ?? $row->role_code }}
                                · {{ $scopeTypes[$row->scope_type] ?? $row->scope_type }}
                                @if(!empty($scopeLabels[(int) $row->id])) ({{ implode('، ', $scopeLabels[(int) $row->id]) }}) @endif
                                @if($row->branch_name) · {{ $row->branch_name }} @endif
                                @if($row->note)<div style="color:var(--text-muted);font-size:12px;">{{ $row->note }}</div>@endif
                            </td>
                            <td style="width:110px;">
                                @if($canAssign)
                                    <form method="post" action="{{ route('admin.staff-roles.revoke', ['assignment' => $row->id]) }}" style="margin:0;">@csrf
                                        <button type="submit" class="btn btn-outline btn-sm" aria-label="سحب إسناد {{ $row->user_name }}">سحب</button>
                                    </form>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </div>

    @if($canAssign)
        <div class="card">
            <h2 class="card-title">إسناد دور لموظف موجود</h2>
            <form method="post" action="{{ route('admin.staff-roles.assign') }}" class="stack">@csrf
                <input type="hidden" name="branch_id" value="{{ $branchId }}">
                <label>الموظف<select name="user_id" required><option value="">اختار</option>@foreach($staff as $person)<option value="{{ $person->id }}">{{ $person->name }} ({{ $person->email }})</option>@endforeach</select></label>
                <label>الدور<select name="role_code" required><option value="">اختار</option>@foreach($roleOptions as $option)<option value="{{ $option->code }}">{{ $option->display_name_ar }}</option>@endforeach</select></label>
                <label>نطاق العمل<select name="scope_type"><option value="branch" @selected(old('scope_type', 'branch') === 'branch')>الفرع بالكامل</option><option value="stage" @selected(old('scope_type') === 'stage')>مرحلة</option><option value="grade" @selected(old('scope_type') === 'grade')>صفوف</option></select></label>
                <label>المرحلة<select name="scope_stage_id"><option value="">بدون</option>@foreach($stages as $stage)<option value="{{ $stage->id }}" @selected((string) old('scope_stage_id') === (string) $stage->id)>{{ $stage->name }}</option>@endforeach</select></label>
                <label>الصف<select name="scope_grade_id"><option value="">بدون</option>@foreach($grades as $grade)<option value="{{ $grade->id }}" @selected((string) old('scope_grade_id') === (string) $grade->id)>{{ $grade->name }}</option>@endforeach</select></label>
                <label>ملاحظة<input type="text" name="note" maxlength="190" placeholder="اختياري"></label>
                <button type="submit" class="btn">إسناد</button>
            </form>
            <p style="color:var(--text-muted);font-size:12px;">نطاق المرحلة أو الصف متاح للأدوار المالية (المحاسب والمدير المالي).</p>
        </div>
    @endif
</div>

@if($canAssign)
    <div class="card" style="margin-top:16px;">
        <h2 class="card-title">تغطية دور بشخص ما عندوش حساب</h2>
        <p style="color:var(--text-muted);font-size:13px;">لو اللي بيقوم بالدور ما عندوش حساب في النظام، أنشئه هنا وينسند ليه الدور في نفس الخطوة. الحساب بيتعمل بدعوة، وصاحب الحساب بيغيّر كلمة المرور من أول دخول.</p>
        <form method="post" action="{{ route('admin.staff-roles.assign-new') }}" class="stack">@csrf
            <input type="hidden" name="branch_id" value="{{ $branchId }}">
            <label>اسم الشخص<input type="text" name="name" required maxlength="150" placeholder="الاسم الكامل"></label>
            <label>البريد<input type="email" name="email" required maxlength="150" placeholder="name@school.edu"></label>
            <label>الدور<select name="role_code" required><option value="">اختار</option>@foreach($roleOptions as $option)<option value="{{ $option->code }}">{{ $option->display_name_ar }}</option>@endforeach</select></label>
            <label>ملاحظة<input type="text" name="note" maxlength="190" placeholder="اختياري"></label>
            <button type="submit" class="btn btn-gold">أنشئ الحساب وأسند الدور</button>
        </form>
    </div>
@endif
@endsection
