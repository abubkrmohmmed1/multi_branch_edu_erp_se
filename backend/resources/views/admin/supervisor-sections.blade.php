@extends('admin.layout')
@push('styles')@include('admin.partials.teacher-ui')@endpush
@section('brand', 'شؤون المدرسة')
@section('title', 'فصول المشرفين')
@section('header-tools')<a href="{{ route('admin.teacher.home') }}" class="button">لوحة الإدارة</a>@endsection
@section('content')
    <section class="hero"><h1>فصول المشرفين</h1><p>حدد لكل مشرف الفصل أو مجموعة الفصول البيراجع ويعتمد نتائجها. التوزيع لكل سنة دراسية.</p></section>
    @if(session('teacher_notice'))<p class="notice" role="status">{{ session('teacher_notice') }}</p>@endif
    @if($errors->any())<ul class="errors" role="alert">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>@endif
    <section class="card">
        @if($branches->count() > 1)<form action="{{ route('admin.supervisor-sections.index') }}" class="stack">
            <label>الفرع<select name="branch">@foreach($branches as $option)<option value="{{ $option->id }}" @selected((int)$option->id === $branch)>{{ $option->name }}</option>@endforeach</select></label>
            <button class="button">عرض الفرع</button></form>@endif
        @if($years->count() > 1)<form action="{{ route('admin.supervisor-sections.index') }}" class="stack"><input type="hidden" name="branch" value="{{ $branch }}">
            <label>السنة الدراسية<select name="year">@foreach($years as $option)<option value="{{ $option->id }}" @selected($option->id === $year->id)>{{ $option->name }}</option>@endforeach</select></label>
            <button class="button">عرض السنة</button></form>@elseif($year)<p>السنة الدراسية: <bdi>{{ $year->name }}</bdi></p>@endif
    </section>
    @if($supervisors->isEmpty())<p class="notice">ما في حساب مشرف أكاديمي في الفرع ده.</p>@endif
    <section class="card" style="margin-top:14px"><h2>الفصول</h2><ul class="people">
        @forelse($sections as $item)<li><div>
            <strong>{{ $item['grade'] }} · {{ $item['name'] }}</strong>
            @if($item['supervisors'] === [])<p><strong>ما عنده مشرف</strong></p>@endif
            @foreach($item['supervisors'] as $person)<form method="post" action="{{ route('admin.supervisor-sections.remove', ['section' => $item['id'], 'user' => $person['id']]) }}">@csrf
                <span>{{ $person['name'] }}</span> <button class="button" aria-label="إزالة {{ $person['name'] }} من {{ $item['grade'] }} {{ $item['name'] }}">إزالة</button></form>@endforeach
        </div>
        @if($supervisors->isNotEmpty())<form method="post" action="{{ route('admin.supervisor-sections.assign', ['section' => $item['id']]) }}" class="stack">@csrf
            <label>إضافة مشرف<select name="supervisor" required><option value="">اختار</option>@foreach($supervisors as $person)<option value="{{ $person->id }}">{{ $person->name }}</option>@endforeach</select></label>
            <button class="button primary">إسناد</button></form>@endif
        </li>@empty <li>ما في فصول في السنة دي.</li>@endforelse
    </ul></section>
    <section class="card" style="margin-top:14px"><h2>تطبيق الحدود على النتائج</h2>
        <p>{{ $enforced ? 'مفعّل: كل مشرف يعتمد كشوف فصوله، ومكتب الامتحانات ينشئ الدورة وينشر.' : 'غير مفعّل: صلاحيات النتائج زي ما كانت.' }}</p>
        <p>التطبيق على دورة النتائج بس. باقي شاشات المشرف لسه على مستوى الفرع.</p>
        @if(!$enforced && $problems !== [])<ul class="errors">@foreach($problems as $problem)<li>{{ $problem }}</li>@endforeach</ul>@endif
        @if($canToggle && ($enforced || $problems === []))<form method="post" action="{{ route('admin.supervisor-sections.workflow') }}" class="stack">@csrf
            <input type="hidden" name="branch" value="{{ $branch }}"><input type="hidden" name="enabled" value="{{ $enforced ? 0 : 1 }}">
            <label><input type="checkbox" name="confirm" value="1" required style="width:auto"> {{ $enforced ? 'أرجّع الصلاحيات السابقة' : 'راجعت توزيع الفصول وعايز أفعّل' }}</label>
            <button class="button">{{ $enforced ? 'إيقاف التطبيق' : 'تفعيل' }}</button></form>
        @elseif(!$canToggle)<p>التفعيل من المدير العام.</p>@endif
    </section>
@endsection
