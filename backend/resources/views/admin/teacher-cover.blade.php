@extends('admin.layout')
@push('styles')@include('admin.partials.teacher-ui')@endpush
@section('title','تغطية وتبديل الحصص')
@section('header-tools')<a class="button" href="{{ route('admin.teacher.home') }}">مساحة المعلم</a>@endsection
@section('content')
    <section class="hero"><h1>تغطية وتبديل الحصص</h1><p>تغطية نفس المادة: قبول المعلم البديل ثم اعتماد المشرف. تبديل حصتين لنفس الفصل: قبول الزميل يكفي.</p>
        <form class="lesson-form" method="get" action="{{ route('admin.teacher.cover.index') }}"><label>تاريخ الحصص<input type="date" name="date" value="{{ $day }}" required></label><button class="button primary">عرض الحصص</button></form>
    </section>
    <div class="tool-grid">
        <section class="card"><h2>حصصي في التاريخ المختار</h2><ul class="people">
            @forelse($slots as $slot)
                <li><div><strong>{{ $slot->grade }} · {{ $slot->section }} · {{ $slot->subject }}</strong><p>{{ $slot->branch }} · الحصة {{ $slot->period_number }} · <bdi>{{ substr($slot->starts_at,0,5) }}</bdi></p>
                    @if($slot->cover)<p>المعلم البديل: {{ $slot->cover->teacher }} · {{ $slot->cover->subject }}</p>@endif</div>
                    @if($slot->requestable)<a href="{{ route('admin.teacher.cover.options',['slot'=>$slot->slot_id,'date'=>$day]) }}">طلب تغطية أو تبديل</a>@endif
                </li>
            @empty <li>ما في حصص أصلية في التاريخ ده.</li> @endforelse
        </ul></section>
        <section class="card"><h2>حصص حأقدّمها بدل زميل</h2><ul class="people">
            @forelse($covers as $slot)
                <li><div><strong>{{ $slot->grade }} · {{ $slot->section }} · {{ $slot->effective_subject }}</strong><p>{{ $slot->branch }} · الحصة {{ $slot->period_number }} · <bdi>{{ substr($slot->starts_at,0,5) }}</bdi></p></div>
                    <a href="{{ route('admin.teacher.cover.lesson',['slot'=>$slot->slot_id,'date'=>$day]) }}">فتح درس الحصة</a></li>
            @empty <li>ما في تغطية أو تبديل مؤكد في التاريخ ده.</li> @endforelse
        </ul></section>
    </div>
    <section class="card" style="margin-top:14px"><h2>طلباتي والطلبات الواردة</h2>@include('admin.cover-request-list',['detailRoute'=>'admin.teacher.cover.detail'])</section>
@endsection
