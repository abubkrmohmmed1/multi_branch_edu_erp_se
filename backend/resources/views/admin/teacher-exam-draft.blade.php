@extends('admin.layout')
@push('styles')@include('admin.partials.teacher-ui')@endpush
@section('title', 'مسودة الامتحان')
@section('header-tools')
    <a class="button" href="{{ route('admin.teacher.tools.index', ['section' => $section, 'subject' => $subject, 'kind' => 'exams']) }}">الامتحانات</a>
@endsection
@section('content')
    <section class="hero">
        <p>مسودة امتحان · ما بتظهر للطلاب</p>
        <h1>{{ $record->title }}</h1>
        <p>{{ $pair->grade }} · {{ $pair->section }} · {{ $pair->subject }} · {{ $pair->branch }}</p>
        <p>الدرجة الكلية: {{ $record->max_score + 0 }} · المدة: {{ $record->duration_minutes }} دقيقة</p>
    </section>
    @if(session('teacher_notice'))<p class="notice" role="status">{{ session('teacher_notice') }}</p>@endif
    <div class="tool-grid">
        <section class="card">
            <h2>إضافة سؤال للامتحان</h2>
            @include('admin.teacher-tool-feedback')
            @php($target = route('admin.teacher.tools.add-question', ['section'=>$section, 'subject'=>$subject, 'exam'=>$record->id]))
            <form class="stack" method="post" action="{{ $target }}">
                @csrf
                <label>نص السؤال<textarea name="body" maxlength="4000" required>{{ old('body') }}</textarea></label>
                <p>للأسئلة متعددة الخيارات، اكتب الاختيارات مع نص السؤال.</p>
                <div class="form-row">
                    <label>نوع السؤال<select name="question_type">@foreach(['essay'=>'مقالي', 'mcq'=>'اختيار من متعدد', 'true_false'=>'صح أو خطأ', 'short_answer'=>'إجابة قصيرة'] as $key => $text)<option value="{{ $key }}" @selected(old('question_type') === $key)>{{ $text }}</option>@endforeach</select></label>
                    <label>درجة السؤال<input type="number" name="marks" min="0.5" max="{{ $record->max_score }}" step="0.01" value="{{ old('marks', 2) }}" required></label>
                </div>
                <label>الإجابة النموذجية (اختياري)<textarea name="answer_key" maxlength="1000">{{ old('answer_key') }}</textarea></label>
                <button class="button primary" type="submit">حفظ السؤال</button>
            </form>
            @if($bank->isNotEmpty())
                <details class="saved-item">
                    <summary>إضافة من بنك أسئلة المادة والفصل</summary>
                    <form class="stack" method="post" action="{{ $target }}">
                        @csrf
                        <label>السؤال<select name="bank_id" required><option value="">اختار سؤال</option>@foreach($bank as $item)<option value="{{ $item->id }}">{{ \Illuminate\Support\Str::limit($item->body, 95) }}</option>@endforeach</select></label>
                        <label>درجة السؤال<input type="number" name="marks" min="0.5" max="{{ $record->max_score }}" value="2" step="0.01" required></label>
                        <button class="button primary" type="submit">إضافة من البنك</button>
                    </form>
                </details>
            @endif
        </section>
        <section class="card">
            <h2>أسئلة المسودة</h2>
            @forelse($questions as $question)
                <article class="saved-item"><h3>{{ $question->marks + 0 }} درجة</h3><p class="preline">{{ $question->body }}</p>@if($question->answer_key)<p class="preline">الإجابة: {{ $question->answer_key }}</p>@endif</article>
            @empty
                <p>لسه ما في أسئلة في المسودة.</p>
            @endforelse
            @include('admin.teacher-tool-feedback', ['pages' => $questions])
        </section>
    </div>
@endsection
