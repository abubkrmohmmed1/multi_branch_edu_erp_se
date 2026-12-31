@extends('admin.layout')
@push('styles')@include('admin.partials.teacher-ui')@endpush
@php
    $label = \App\Services\Academics\TeacherTools::LABELS[$kind];
    $types = ['essay'=>'مقالي', 'mcq'=>'اختيار من متعدد', 'true_false'=>'صح أو خطأ'];
    $difficulties = ['easy'=>'سهل', 'medium'=>'متوسط', 'hard'=>'صعب'];
@endphp
@section('title', $label)
@section('header-tools')
    <a class="button" href="{{ route('admin.teacher.home') }}">مساحة المعلم</a>
@endsection
@section('content')
    <section class="hero">
        <h1>{{ $label }}</h1>
        <p>{{ $pair->grade }} · {{ $pair->section }} · {{ $pair->subject }} · {{ $pair->branch }}</p>
        @if($kind !== 'bank')<p>دي مسودات تجهيز للفصل والمادة ديل. ما بتظهر للطلاب.</p>@endif
    </section>
    @if(session('teacher_notice'))<p class="notice" role="status">{{ session('teacher_notice') }}</p>@endif
    <div class="tool-grid">
        <section class="card">
            <h2>{{ ['bank'=>'إضافة سؤال', 'homework'=>'مسودة واجب جديدة', 'exams'=>'مسودة امتحان جديدة'][$kind] }}</h2>
            @include('admin.teacher-tool-feedback')
            <form method="post" class="stack" action="{{ route('admin.teacher.tools.store', compact('section', 'subject', 'kind')) }}">
                @csrf
                @if($kind === 'bank')
                    <label>نص السؤال<textarea name="body" maxlength="4000" required>{{ old('body') }}</textarea></label>
                    <p>للأسئلة متعددة الخيارات، اكتب الاختيارات مع نص السؤال.</p>
                    <div class="form-row">
                        <label>نوع السؤال<select name="question_type">@foreach($types as $key => $text)<option value="{{ $key }}" @selected(old('question_type') === $key)>{{ $text }}</option>@endforeach</select></label>
                        <label>الصعوبة<select name="difficulty">@foreach($difficulties as $key => $text)<option value="{{ $key }}" @selected(old('difficulty', 'medium') === $key)>{{ $text }}</option>@endforeach</select></label>
                    </div>
                    <label>الإجابة النموذجية (اختياري)<textarea name="answer_key" maxlength="1000">{{ old('answer_key') }}</textarea></label>
                @else
                    <label>العنوان<input name="title" value="{{ old('title') }}" maxlength="150" required></label>
                    <label>{{ $kind === 'homework' ? 'تعليمات الواجب' : 'ملاحظات الامتحان' }}<textarea name="body" maxlength="4000">{{ old('body') }}</textarea></label>
                    <div class="form-row">
                        <label>{{ $kind === 'homework' ? 'موعد التسليم' : 'موعد الامتحان (اختياري)' }}<input type="date" name="scheduled_on" value="{{ old('scheduled_on') }}" min="{{ \App\Services\Academics\Enrollment::today() }}" max="{{ $pair->year_ends }}" @required($kind === 'homework')></label>
                        <label>الدرجة الكلية<input type="number" name="max_score" min="1" max="1000" step="0.01" value="{{ old('max_score', $kind === 'homework' ? 20 : 100) }}" required></label>
                    </div>
                    @if($kind === 'exams')<label>المدة (دقيقة)<input type="number" name="duration_minutes" value="{{ old('duration_minutes', 90) }}" min="15" max="360" required></label>@endif
                @endif
                <button class="button primary" type="submit">{{ $kind === 'bank' ? 'حفظ السؤال' : 'حفظ المسودة' }}</button>
            </form>
        </section>
        <section class="card">
            <h2>{{ $kind === 'bank' ? 'الأسئلة المحفوظة' : 'المسودات المحفوظة' }}</h2>
            @forelse($items as $item)
                <article class="saved-item">
                    <h3>{{ $item->title ?: \Illuminate\Support\Str::limit($item->body, 110) }}</h3>
                    @if($item->scheduled_on)<p><bdi>{{ $item->scheduled_on }}</bdi> · الدرجة {{ $item->max_score + 0 }}</p>@endif
                    @if($kind === 'bank')
                        <p>{{ $types[$item->question_type] }} · {{ $difficulties[$item->difficulty] }}</p>
                        <details><summary>عرض السؤال والإجابة</summary><p class="preline">{{ $item->body }}</p>@if($item->answer_key)<p class="preline">الإجابة: {{ $item->answer_key }}</p>@endif</details>
                    @elseif($kind === 'exams')
                        <a href="{{ route('admin.teacher.tools.exam', ['section' => $section, 'subject' => $subject, 'exam' => $item->id]) }}">فتح مسودة الامتحان</a>
                    @elseif($item->body)
                        <details><summary>عرض التعليمات</summary><p class="preline">{{ $item->body }}</p></details>
                    @endif
                </article>
            @empty
                <p>لسه ما في سجلات للفصل والمادة ديل.</p>
            @endforelse
            @include('admin.teacher-tool-feedback', ['pages' => $items])
        </section>
    </div>
@endsection
