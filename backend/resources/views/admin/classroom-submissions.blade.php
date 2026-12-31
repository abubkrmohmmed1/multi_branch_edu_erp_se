@extends('admin.layout')
@push('styles')@include('admin.partials.teacher-ui')@endpush
@section('title', 'تسليمات الواجب')
@php($item = ['section' => $pair->section_id, 'subject' => $pair->grade_subject_id, 'post' => $post->id])
@section('header-tools')<a href="{{ route('admin.teacher.learning.detail', $item) }}" class="button">رجوع للواجب</a>@endsection
@section('content')
    <section class="hero"><h1>تسليمات الواجب</h1><p>{{ $post->title }} · {{ $pair->subject }} · {{ $pair->grade }} · {{ $pair->section }}</p><p>الملاحظات تظهر للطالب فقط وما بتتحول لدرجات.</p></section>
    @if(session('teacher_notice'))<p class="notice" role="status">{{ session('teacher_notice') }}</p>@endif
    @if($errors->any())<ul class="errors" role="alert">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>@endif
    <div class="tool-grid">@forelse($submissions as $submission)
        @php($entry = $item + ['submission' => $submission->id])
        <article class="card"><h2>{{ $submission->full_name }}</h2><p><bdi>{{ $submission->academic_code }}</bdi> · {{ $submission->reviewed_at ? 'اتراجعت' : 'ما اتراجعت بعد' }}</p>
            <p style="white-space:pre-wrap;overflow-wrap:anywhere">{{ $submission->response }}</p>
            @if($submission->file_name)<p><a href="{{ route('admin.teacher.learning.submission-file', $entry) }}">تنزيل التسليم <bdi>{{ $submission->file_name }}</bdi></a></p>@endif
            <form action="{{ route('admin.teacher.learning.review', $entry) }}" method="post" class="stack">@csrf <input type="hidden" name="revision" value="{{ $submission->revision }}"><label>ملاحظة للطالب<textarea name="feedback" rows="4" maxlength="2000" required>{{ $submission->feedback }}</textarea></label><button class="button primary">حفظ الملاحظة</button></form>
        </article>
    @empty <p>ما في تسليمات للواجب ده لسه.</p> @endforelse</div>
    <p>@if($submissions->previousPageUrl())<a href="{{ $submissions->previousPageUrl() }}">السابق</a> @endif @if($submissions->nextPageUrl())<a href="{{ $submissions->nextPageUrl() }}">التالي</a>@endif</p>
@endsection
