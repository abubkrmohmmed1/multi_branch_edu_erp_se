@extends('admin.layout')
@push('styles')@include('admin.partials.teacher-ui')@endpush
@section('title', 'كشف درجات الامتحان')
@section('brand', $teacher ? 'مساحة المعلم' : 'النتائج')
@section('header-tools')
    @php($routeScope = ['section' => $pair->section_id, 'subject' => $pair->subject_id])
    @if($teacher)<a href="{{ route('admin.teacher.results.index', $routeScope) }}" class="button">درجات المادة</a>
    @else<a href="{{ route('admin.academic-results.index', ['round' => $assessment->round_id, 'section' => $pair->section_id, 'branch' => $pair->branch_id, 'year' => $pair->branch_year_id]) }}" class="button">دورة الامتحانات</a>@endif
@endsection
@section('content')
    @php($scope = ['section' => $pair->section_id, 'subject' => $pair->subject_id, 'assessment' => $assessment->id])
    <section class="hero"><h1>{{ $assessment->title }}</h1><p>{{ $assessment->round }} · {{ $assessment->period }} · <bdi>{{ $pair->school_year }}</bdi></p>
        <p>{{ $pair->grade }} · {{ $pair->section }} · {{ $pair->subject }} · {{ $pair->branch }}</p>
        <p>تاريخ الامتحان: <bdi>{{ $assessment->assessed_on }}</bdi> · الدرجة العظمى: <bdi>{{ $assessment->max_score }}</bdi></p>
        <p><strong>{{ \App\Services\Academics\AcademicResults::STATES[$assessment->state] ?? $assessment->state }}</strong></p>
    </section>
    @if($assessment->review_note)<p class="notice">ملاحظة المراجعة: {{ $assessment->review_note }}</p>@endif
    @if(session('teacher_notice'))<p class="notice" role="status">{{ session('teacher_notice') }}</p>@endif
    @if($errors->any())<ul class="errors" role="alert">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>@endif
    <section class="card" aria-labelledby="marks-heading">
        <h2 id="marks-heading">كشف درجات الامتحان</h2>
        @if($teacher && $writable && $assessment->state === 'draft')
            <p>الدرجة صفر لازم تكتبها صراحة. لو الطالب غاب اختار «غائب». الخانة الفارغة ما بتتحسب صفر.</p>
            <form action="{{ route('admin.teacher.results.save', $scope) }}" method="post" class="stack">@csrf
                <input type="hidden" name="revision" value="{{ $assessment->revision }}">
                <ul class="people lesson-people">@forelse($students as $student)
                    <li><div><strong>{{ $student->full_name }}</strong><p><bdi>{{ $student->academic_code }}</bdi>@if($student->status === 'absent') · غائب @endif</p></div>
                        @if($student->outside_roster)
                            <label>القيد اتعدل بعد الرصد<select aria-label="تنظيف حالة {{ $student->full_name }}" name="rows[{{ $student->student_id }}][action]"><option value="">بدون تغيير</option><option value="clear">مسح من الكشف ده</option></select></label>
                        @else<div class="form-row">
                            <label>الدرجة<input aria-label="درجة {{ $student->full_name }}" inputmode="decimal" name="rows[{{ $student->student_id }}][score]" maxlength="20" value="{{ old('rows.'.$student->student_id.'.score', $student->score) }}"></label>
                            <label>الحالة<select aria-label="حالة {{ $student->full_name }}" name="rows[{{ $student->student_id }}][action]"><option value="">بدون تغيير الحالة</option><option value="absent" @selected(old('rows.'.$student->student_id.'.action') === 'absent')>غائب</option><option value="clear" @selected(old('rows.'.$student->student_id.'.action') === 'clear')>مسح الدرجة أو الغياب</option></select></label>
                        </div>@endif
                    </li>
                @empty <li>ما في طلاب مقيدين في الفصل في تاريخ الامتحان.</li> @endforelse</ul>
                @if($students->isNotEmpty())<button class="button primary">حفظ الدرجات كمسودة</button>@endif
            </form>
        @else
            <ul class="people">@forelse($students as $student)
                <li><div><strong>{{ $student->full_name }}</strong><p><bdi>{{ $student->academic_code }}</bdi></p></div><span>{{ $student->status === 'absent' ? 'غائب' : ($student->score ?? 'غير مرصود') }}</span></li>
            @empty <li>ما في درجات مرصودة.</li> @endforelse</ul>
        @endif
    </section>
    @if($teacher && $writable && $assessment->state === 'draft' && $students->isNotEmpty())
        <section class="card" style="margin-top:14px"><h2>إرسال للمراجعة</h2><p>احفظ الدرجات أول. بعد الإرسال ما بتقدر تعدّل إلا لو الإدارة رجّعت الكشف للتصحيح.</p>
            <form action="{{ route('admin.teacher.results.submit', $scope) }}" method="post" class="stack">@csrf
                <input type="hidden" name="revision" value="{{ $assessment->revision }}"><button class="button">إرسال الكشف للمراجعة</button></form>
        </section>
    @endif
    @if(!$teacher && ($canReview ?? false) && $writable && in_array($assessment->state, ['submitted', 'approved'], true))
        <div class="tool-grid" style="margin-top:14px">
            @if($assessment->state === 'submitted')<section class="card"><h2>اعتماد الكشف</h2><p>الاعتماد ما بنشر الدرجات. نشر الدورة كاملة خطوة منفصلة.</p>
                <form action="{{ route('admin.academic-results.review', $scope + ['decision' => 'approve']) }}" method="post" class="stack">@csrf
                    <input type="hidden" name="revision" value="{{ $assessment->revision }}"><button class="button primary">اعتماد بدون نشر</button></form></section>@endif
            <section class="card"><h2>إرجاع للتصحيح</h2>
                <form action="{{ route('admin.academic-results.review', $scope + ['decision' => 'return']) }}" method="post" class="stack">@csrf
                    <input type="hidden" name="revision" value="{{ $assessment->revision }}"><label>سبب الإرجاع<textarea name="note" maxlength="400" required></textarea></label><button class="button">إرجاع للمعلم</button></form></section>
        </div>
    @endif
@endsection
