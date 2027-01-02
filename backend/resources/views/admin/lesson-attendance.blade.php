@extends('admin.layout')
@push('styles')@include('admin.partials.teacher-ui')@endpush
@section('title', 'كشف حضور اليوم')
@section('brand', 'شؤون المدرسة')
@section('header-tools')
    @if($dutyView)<a href="{{ route('admin.attendance-duty.index') }}" class="button">فصول التحضير</a>@else
    <a href="{{ route('admin.academic-schedule.index',['branch'=>$ctx->branch_id,'year'=>$ctx->branch_year_id,'section'=>$ctx->section_id]) }}" class="button">جدول الفصل</a>@endif
@endsection
@section('content')
    <section class="hero"><h1>كشف حضور اليوم</h1><p>{{ $ctx->grade }} · {{ $ctx->section }} · {{ $ctx->branch }}</p>
        <p><bdi>{{ $date }}</bdi> · تسجيل واحد للطالب في اليوم.</p>
        @if($correctionsOnly && $writable)<p>دور الإدارة المراجعة والتصحيح بعد ما المكلّف يسجّل الحضور.</p>@endif
        @unless($writable)<p>الكشف للعرض فقط. السنة الدراسية ما مفعّلة الآن.</p>@endunless
    </section>
    @if(session('teacher_notice'))<p class="notice" role="status">{{ session('teacher_notice') }}</p>@endif
    @include('admin.teacher-tool-feedback')
    <section class="card">
        <h2>الطلاب المقيدون في الفصل في التاريخ ده</h2>
        @if($students->isEmpty())<p>ما في طلاب مقيدين في التاريخ ده.</p>@else
            @php($url = route($dutyView ? 'admin.attendance-duty.record' : 'admin.academic-schedule.record',compact('section','date')))
            <form class="stack lesson-marks" method="post" action="{{ $url }}">@csrf
                <input type="hidden" name="revision" value="{{ $revision }}">
                <ul class="people lesson-people">
                    @foreach($students as $student)
                        <li><div><strong>{{ $student->full_name }}</strong><br><bdi>{{ $student->academic_code }}</bdi></div>
                            @if($writable && $student->editable)
                                <select aria-label="حضور {{ $student->full_name }}" name="statuses[{{ $student->id }}]" data-original="{{ $student->status ?? '' }}">
                                    @if(!$student->status)<option value="">ما اتسجل</option>@endif
                                    @foreach(\App\Services\Academics\AcademicSchedule::STATUSES as $key=>$label)<option value="{{ $key }}" @selected($student->status === $key)>{{ $label }}</option>@endforeach
                                </select>
                            @else<p>{{ \App\Services\Academics\AcademicSchedule::STATUSES[$student->status] ?? 'ما اتسجل' }}@if($student->locked_mark) · محفوظ مسبقاً@endif</p>@endif
                        </li>
                    @endforeach
                </ul>
                @if($writable && $students->contains(fn ($student) => $student->editable))<p>ما بنسجل حالة لأي طالب تلقائياً، وما بنرسل إشعارات من الشاشة دي.</p><button class="button primary" type="submit">حفظ الحضور</button>@endif
            </form>
            <script>
                document.querySelector('.lesson-marks')?.addEventListener('submit', (event) => {
                    const fields = [...event.target.querySelectorAll('[data-original]')];
                    const changed = fields.filter((field) => field.value !== field.dataset.original);
                    if (!changed.length) { event.preventDefault(); return; }
                    fields.filter((field) => !changed.includes(field)).forEach((field) => { field.disabled = true; });
                });
            </script>
        @endif
    </section>
@endsection
