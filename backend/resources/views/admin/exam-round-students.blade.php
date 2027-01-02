@extends('admin.layout')
@push('styles')@include('admin.partials.teacher-ui')@endpush
@section('brand', 'النتائج')
@section('title', 'طلاب الفصل')
@section('header-tools')<a href="{{ route('admin.academic-results.index', ['branch' => $round->branch_id, 'year' => $round->branch_year_id, 'round' => $round->id]) }}" class="button">دورة الامتحانات</a>@endsection
@section('content')
    <section class="hero"><h1>{{ $section->grade }} · {{ $section->name }}</h1><p>{{ $round->name }} · قراءة فقط</p><p>المواد: {{ $subjects->implode('، ') }}</p></section>
    <section class="card"><h2>الطلاب ({{ $students->count() }})</h2><ul class="people">
        @forelse($students as $student)<li><div><strong>{{ $student->full_name }}</strong><p><bdi>{{ $student->academic_code }}</bdi></p></div></li>
        @empty <li>ما في طلاب مقيدين في الفصل حالياً.</li>@endforelse
    </ul></section>
@endsection
