@extends('admin.teacher-layout')
@section('brand', 'شؤون المدرسة')
@section('title', 'الأدوار الإلزامية والإسناد')
@section('header-tools')<a href="{{ route('admin.teacher.home') }}" class="button">لوحة الإدارة</a>@endsection
@section('content')
    <section class="hero"><h1>الأدوار الإلزامية والإسناد</h1><p>كل فرع لازم يكون فيه شخص مسمّى لكل دور أساسي. الموظف ممكن يحمل أكتر من دور، وكل إسناد أو سحب بيتسجل في سجل التدقيق.</p></section>
    @if(session('success_msg'))<p class="notice" role="status">{{ session('success_msg') }}</p>@endif
    @if($errors->any())<ul class="errors" role="alert">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>@endif

    @if($branches->count() > 1)<section class="card"><form action="{{ route('admin.staff-roles.index') }}" class="stack">
        <label>الفرع<select name="branch_id">@foreach($branches as $option)<option value="{{ $option->id }}" @selected((int)$option->id === $branchId)>{{ $option->name }}</option>@endforeach</select></label>
        <button class="button">عرض الفرع</button></form></section>@endif

    @foreach($coverage as $branch)
        <section class="card" style="margin-top:14px"><h2>{{ $branch['branch_name'] }}</h2>
            @if($branch['missing'] === [])<p class="notice">التغطية كاملة: كل الأدوار الأساسية ليها شخص مسمّى.</p>
            @else<p class="errors" role="alert">ناقص: {{ implode('، ', $branch['missing']) }}</p>@endif
            <ul class="people">
                @foreach($branch['roles'] as $code => $role)
                    <li><div><strong>{{ $role['label'] }}</strong>
                        @if($role['holders'] === [])<p><strong>ما في شخص مسمّى</strong></p>@else<p>{{ implode('، ', $role['holders']) }}</p>@endif
                    </div></li>
                @endforeach
            </ul>
        </section>
    @endforeach

    <section class="card" style="margin-top:14px"><h2>الإسنادات الحالية</h2>
        @if($assignments->isEmpty())<p class="notice">ما في إسنادات في الفرع ده.</p>@else
        <ul class="people">
            @foreach($assignments as $row)
                <li><div>
                    <strong>{{ $row->user_name }}</strong>
                    <p>{{ $roleOptions->firstWhere('code', $row->role_code)?->display_name_ar ?? $row->role_code }} · {{ $scopeTypes[$row->scope_type] ?? $row->scope_type }}
                        @if(!empty($scopeLabels[(int)$row->id])) ({{ implode('، ', $scopeLabels[(int)$row->id]) }}) @endif
                        @if($row->branch_name) · {{ $row->branch_name }} @endif</p>
                    @if($row->note)<p>{{ $row->note }}</p>@endif
                </div>
                @if($canAssign)<form method="post" action="{{ route('admin.staff-roles.revoke', ['assignment' => $row->id]) }}">@csrf
                    <button class="button" aria-label="سحب إسناد {{ $row->user_name }}">سحب</button></form>@endif
                </li>
            @endforeach
        </ul>
        @endif
    </section>

    @if($canAssign)<section class="card" style="margin-top:14px"><h2>إسناد دور</h2>
        <form method="post" action="{{ route('admin.staff-roles.assign') }}" class="stack">@csrf
            <input type="hidden" name="branch_id" value="{{ $branchId }}">
            <label>الموظف<select name="user_id" required><option value="">اختار</option>@foreach($staff as $person)<option value="{{ $person->id }}">{{ $person->name }} ({{ $person->email }})</option>@endforeach</select></label>
            <label>الدور<select name="role_code" required><option value="">اختار</option>@foreach($roleOptions as $option)<option value="{{ $option->code }}">{{ $option->display_name_ar }}</option>@endforeach</select></label>
            <label>نطاق العمل<select name="scope_type"><option value="branch">الفرع بالكامل</option><option value="stage">مرحلة</option><option value="grade">صفوف</option></select></label>
            <label>المرحلة<select name="scope_ids[]"><option value="">بدون</option>@foreach($stages as $stage)<option value="{{ $stage->id }}">{{ $stage->name }}</option>@endforeach</select></label>
            <label>الصف<select name="scope_ids[]"><option value="">بدون</option>@foreach($grades as $grade)<option value="{{ $grade->id }}">{{ $grade->name }}</option>@endforeach</select></label>
            <label>ملاحظة<input type="text" name="note" maxlength="190" placeholder="اختياري"></label>
            <button class="button primary">إسناد</button>
        </form>
        <p>نطاق المرحلة أو الصف متاح للأدوار المالية (المحاسب والمدير المالي).</p>
    </section>@else<p class="notice">الإسناد من المدير العام أو مدير الفرع.</p>@endif
@endsection
