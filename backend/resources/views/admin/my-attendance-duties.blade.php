@extends('admin.layout')
@push('styles')@include('admin.partials.teacher-ui')@endpush
@section('title', 'فصول التحضير المكلّف بيها')
@section('header-tools')<a class="button" href="{{ route('admin.teacher.home') }}">الرئيسية</a>@endsection
@section('content')
    <section class="hero"><h1>فصول التحضير المكلّف بيها</h1><p>كل طالب عنده حضور رسمي مرة واحدة في اليوم.</p></section>
    <div class="section-grid">
        @forelse($sections as $section)
            <section class="card"><h2>{{ $section['grade'] }} · {{ $section['section'] }}</h2><p>{{ $section['branch'] }}</p>
                <form class="lesson-form" method="get" action="{{ route('admin.attendance-duty.choose',['section'=>$section['id']]) }}">
                    <label>التاريخ<input name="date" type="date" value="{{ $section['today'] }}" min="{{ $section['starts_on'] }}" max="{{ $section['today'] }}" required></label>
                    <button class="button primary" type="submit">فتح كشف حضور اليوم</button>
                </form>
            </section>
        @empty<section class="card"><p>لسه ما عندك تكليف بالحضور اليومي.</p></section>@endforelse
    </div>
@endsection
