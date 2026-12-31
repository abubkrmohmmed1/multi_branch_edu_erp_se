@extends('admin.layout')
@push('styles')@include('admin.partials.teacher-ui')@endpush
@section('title', 'درس الحصة')
@section('header-tools')<a href="{{ route('admin.teacher.schedule.index',compact('section','subject')) }}" class="button">الجدول</a>@endsection
@section('content')
    <section class="hero"><h1>درس الحصة</h1><p>{{ $slot->grade }} · {{ $slot->section }} · {{ $slot->subject }} · {{ $slot->branch }}</p>
        <p>{{ \App\Services\Academics\AcademicSchedule::DAYS[$slot->weekday] }} · الحصة {{ $slot->period_number }} · <bdi>{{ $date }}</bdi></p>
        @if($lesson?->actual_teacher)<p>المعلم المنفّذ: {{ $lesson->actual_teacher }}</p>@endif
    </section>
    @if(session('teacher_notice'))<p class="notice" role="status">{{ session('teacher_notice') }}</p>@endif
    @include('admin.teacher-tool-feedback')
    <div class="tool-grid">
        <section class="card"><h2>محتوى الحصة</h2>
            @if($effectiveCover)
                <p>الحصة دي فيها تغطية أو تبديل مؤكد: {{ $effectiveCover->teacher }} · {{ $effectiveCover->subject }}. التسجيل من حساب المعلم البديل.</p>
            @else
            <form class="stack" method="post" action="{{ route('admin.teacher.schedule.record',['section'=>$section,'subject'=>$subject,'slot'=>$slot->id,'date'=>$date]) }}">@csrf
                <input type="hidden" name="revision" value="{{ $revision }}">
                <label>عنوان الدرس<input name="title" required maxlength="160" value="{{ old('title',$lesson?->title) }}"></label>
                <label>ملاحظات (اختياري)<textarea name="notes" maxlength="1000">{{ old('notes',$lesson?->notes) }}</textarea></label>
                <label>حالة الحصة<select name="state">
                    @if($lesson?->state !== 'taught')<option value="planned" @selected(old('state') !== 'taught')>مجهّزة</option>@endif
                    <option value="taught" @selected(old('state',$lesson?->state) === 'taught')>اتقدّمت</option>
                </select></label>
                <button type="submit" class="button primary">حفظ درس الحصة</button>
            </form>
            @endif
        </section>
        @if($students->isNotEmpty())
            <section class="card"><h2>حضور اليوم (عرض فقط)</h2><ul class="people">
                @foreach($students as $student)
                    <li><strong>{{ $student['full_name'] }}</strong><span>{{ \App\Services\Academics\AcademicSchedule::STATUSES[$student['status']] ?? 'ما اتسجل' }}</span></li>
                @endforeach
            </ul></section>
        @endif
    </div>
@endsection
