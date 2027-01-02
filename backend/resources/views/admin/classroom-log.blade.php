@extends('admin.layout')
@push('styles')@include('admin.partials.teacher-ui')@endpush
@section('brand', 'شؤون المدرسة')
@section('header-tools')<a href="{{ route('admin.teacher.home') }}" class="button">لوحة الإدارة</a>@endsection
@section('title', 'سجل نشر الدروس والواجبات')
@section('content')
    <section class="hero"><h1>سجل نشر الدروس والواجبات</h1><p>عرض فقط. المعلم المكلّف بينشر مباشرة للفصل، من غير اعتماد من المشرف.</p>
        @if($branches->count() > 1)<form method="get" action="{{ route('admin.academic-learning.log') }}"><label>الفرع <select name="branch"><option value="">كل الفروع</option>@foreach($branches as $option)<option value="{{ $option->id }}" @selected((int)$branch === (int)$option->id)>{{ $option->name }}</option>@endforeach</select></label><button>عرض السجل</button></form>@endif
    </section>
    <div class="section-grid">@forelse($posts as $post)<article class="card"><h2>{{ $post->title }}</h2><p>{{ $post->kind === 'homework' ? 'واجب' : 'درس' }} · {{ $post->subject }} · {{ $post->grade }} · {{ $post->section }}</p><p>{{ $post->branch }} · <bdi dir="ltr">{{ $post->school_year }}</bdi> · {{ $post->teacher ?? 'معلم سابق' }}</p><p>نُشر <bdi dir="ltr">{{ $post->published_local }}</bdi></p></article>
    @empty <section class="card"><p>ما في محتوى منشور للنطاق ده.</p></section> @endforelse</div>
    <p>@if($posts->previousPageUrl())<a href="{{ $posts->previousPageUrl() }}">السابق</a> @endif @if($posts->nextPageUrl())<a href="{{ $posts->nextPageUrl() }}">التالي</a>@endif</p>
@endsection
