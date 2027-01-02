@extends('admin.layout')
@push('styles')@include('admin.partials.teacher-ui')@endpush
@section('title', 'الجدول ودرس الحصة')
@section('header-tools')<a href="{{ route('admin.teacher.home') }}" class="button">مساحة المعلم</a>@endsection
@section('content')
    <section class="hero"><h1>الجدول ودرس الحصة</h1><p>{{ $pair->grade }} · {{ $pair->section }} · {{ $pair->subject }} · {{ $pair->branch }}</p><p>دي حصصك في المادة. اختار الحصة عشان تحدد درس اليوم؛ حضور الطلاب بيتسجل مرة واحدة في اليوم.</p></section>
    <div class="section-grid">
        @forelse($slots as $slot)
            <article class="card">
                <h2>{{ \App\Services\Academics\AcademicSchedule::DAYS[$slot->weekday] }} · الحصة {{ $slot->period_number }}</h2>
                <p><bdi>{{ substr($slot->starts_at,0,5) }} - {{ substr($slot->ends_at,0,5) }}</bdi>@if($slot->room) · {{ $slot->room }}@endif</p>
                @if($slot->ends_before <= $today)<p>فترة سابقة</p>@endif
                @if($canLesson && $slot->latest_lesson_date)
                    <a href="{{ route('admin.teacher.schedule.sheet', ['section'=>$section,'subject'=>$subject,'slot'=>$slot->id,'date'=>$slot->latest_lesson_date]) }}">درس الحصة · <bdi>{{ $slot->latest_lesson_date }}</bdi></a>
                    <details><summary>درس بتاريخ تاني</summary>@include('admin.lesson-date-picker', ['url'=>route('admin.teacher.schedule.choose', ['section'=>$section,'subject'=>$subject,'slot'=>$slot->id])])</details>
                @endif
            </article>
        @empty
            <section class="card"><p>لسه ما في حصص متجدولة للمادة دي.</p></section>
        @endforelse
    </div>
@endsection
