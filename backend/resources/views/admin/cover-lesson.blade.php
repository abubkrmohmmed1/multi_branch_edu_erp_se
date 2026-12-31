@extends('admin.layout')
@push('styles')@include('admin.partials.teacher-ui')@endpush
@section('title','درس الحصة البديلة')
@section('header-tools')<a class="button" href="{{ route('admin.teacher.cover.index',['date'=>$date]) }}">طلبات الحصص</a>@endsection
@section('content')
    <section class="hero"><h1>درس الحصة البديلة</h1><p>{{ $slot->grade }} · {{ $slot->section }} · {{ $slot->subject }} · {{ $slot->branch }}</p>
        <p>الحصة {{ $slot->period_number }} · <bdi>{{ $date }} · {{ substr($slot->starts_at,0,5) }}</bdi></p>
        @if($lesson?->actual_teacher)<p>المعلم المنفّذ: {{ $lesson->actual_teacher }}</p>@endif
        <p>الوصول للدرس ده بس. حضور الطلاب الرسمي ما بيتغير.</p>
    </section>
    @if(session('teacher_notice'))<p class="notice" role="status">{{ session('teacher_notice') }}</p>@endif
    @include('admin.teacher-tool-feedback')
    <section class="card"><h2>محتوى الحصة</h2>
        <form class="stack" method="post" action="{{ route('admin.teacher.cover.record',['slot'=>$slot->slot_id,'date'=>$date]) }}">@csrf
            <input type="hidden" name="revision" value="{{ $revision }}">
            <label>عنوان الدرس<input name="title" maxlength="160" value="{{ old('title',$lesson?->title) }}" required></label>
            <label>ملاحظات (اختياري)<textarea name="notes" maxlength="1000">{{ old('notes',$lesson?->notes) }}</textarea></label>
            <label>حالة الحصة<select name="state">@if($lesson?->state !== 'taught')<option value="planned">مجهّزة</option>@endif
                @if($canMarkTaught)<option value="taught" @selected(old('state',$lesson?->state)==='taught')>اتقدّمت</option>@endif</select></label>
            <button class="button primary">حفظ درس الحصة البديلة</button>
        </form>
    </section>
@endsection
