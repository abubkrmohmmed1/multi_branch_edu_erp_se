@extends('admin.layout')
@push('styles')@include('admin.partials.teacher-ui')@endpush
@section('title', 'كشف الطلاب')
@section('header-tools')
    <a class="button" href="{{ route('admin.teacher.home') }}">مساحة المعلم</a>
@endsection
@section('content')
    <section class="hero">
        <h1>كشف الطلاب</h1>
        <p>{{ $grade }} · {{ $section }} · {{ $subject }} · {{ $branch }}</p>
    </section>
    <section class="card" aria-label="الطلاب المقيدون حالياً">
        @if($students->isEmpty())
            <p>ما في طلاب مقيدين في الفصل هسع.</p>
        @else
            <ul class="people">
                @foreach($students as $student)
                    <li><strong>{{ $student->full_name }}</strong><bdi>{{ $student->academic_code }}</bdi></li>
                @endforeach
            </ul>
        @endif
        @if($students->previousPageUrl() || $students->nextPageUrl())
            <nav class="roster-links" aria-label="صفحات الكشف">
                @if($students->previousPageUrl())<a href="{{ $students->previousPageUrl() }}">السابق</a>@endif
                @if($students->nextPageUrl())<a href="{{ $students->nextPageUrl() }}">التالي</a>@endif
            </nav>
        @endif
    </section>
@endsection
