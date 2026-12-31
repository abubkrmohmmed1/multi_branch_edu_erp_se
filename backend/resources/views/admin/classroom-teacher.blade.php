@extends('admin.layout')
@push('styles')@include('admin.partials.teacher-ui')@endpush
@section('title', 'الدروس والواجبات')
@section('header-tools')<a href="{{ route('admin.teacher.home') }}" class="button">مساحة المعلم</a>@endsection
@section('content')
    @php($scope = ['section' => $pair->section_id, 'subject' => $pair->grade_subject_id])
    <section class="hero"><h1>الدروس والواجبات</h1><p>{{ $pair->grade }} · {{ $pair->section }} · {{ $pair->subject }} · {{ $pair->branch }} · <bdi>{{ $pair->school_year }}</bdi></p><p>المسودات ما بتظهر للطلاب. بعد المراجعة، انشر مباشرة للفصل.</p></section>
    <div class="tool-grid">
        <section class="card"><h2>محتوى الفصل</h2>
            @forelse($posts as $post)
                <article class="saved-item"><h3><a href="{{ route('admin.teacher.learning.detail', $scope + ['post' => $post->id]) }}">{{ $post->title }}</a></h3><p>{{ $post->kind === 'homework' ? 'واجب' : 'درس' }} · {{ $post->state === 'published' ? 'منشور' : 'مسودة' }} @if($post->due_on) · التسليم <bdi>{{ $post->due_on }}</bdi> @endif</p></article>
            @empty <p>لسه ما في محتوى للفصل ده.</p> @endforelse
            <p>@if($posts->previousPageUrl())<a href="{{ $posts->previousPageUrl() }}">السابق</a> @endif @if($posts->nextPageUrl())<a href="{{ $posts->nextPageUrl() }}">التالي</a>@endif</p>
        </section>
        <section class="card"><h2>مسودة جديدة</h2>
            @if($errors->any())<ul class="errors" role="alert">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>@endif
            <form action="{{ route('admin.teacher.learning.create', $scope) }}" method="post" enctype="multipart/form-data" class="stack">@csrf
                <label>النوع<select name="kind"><option value="lesson" @selected(old('kind') === 'lesson')>درس</option><option value="homework" @selected(old('kind') === 'homework')>واجب</option></select></label>
                <label>العنوان<input name="title" value="{{ old('title') }}" maxlength="160" required></label>
                <label>المحتوى<textarea name="body" rows="5" maxlength="8000" required>{{ old('body') }}</textarea></label>
                <label>موعد التسليم (للواجب فقط)<input type="date" name="due_on" value="{{ old('due_on') }}"></label>
                <label>مرفق اختياري، PDF أو صورة حتى 8 ميغابايت<input type="file" name="attachment" accept="application/pdf,image/png,image/jpeg,image/webp"></label>
                <button class="button primary">حفظ مسودة</button>
            </form>
            @if($sources->isNotEmpty())<hr><h3>نسخ واجب سابق إلى مسودة</h3><p>ينسخ العنوان والتعليمات والتاريخ من سجل المعلم، من غير نقل الدرجات أو تغيير الواجب القديم.</p>
                <form action="{{ route('admin.teacher.learning.create', $scope) }}" method="post" class="stack">@csrf<input type="hidden" name="kind" value="homework">
                    <label>الواجب السابق<select name="source_item_id" required><option value="">اختار واجب</option>@foreach($sources as $source)<option value="{{ $source->id }}">{{ $source->title }} · {{ $source->scheduled_on }}</option>@endforeach</select></label>
                    <button class="button">نسخ إلى مسودة</button>
                </form>
            @endif
        </section>
    </div>
@endsection
