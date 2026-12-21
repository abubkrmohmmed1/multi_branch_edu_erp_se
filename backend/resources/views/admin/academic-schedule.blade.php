@extends('admin.layout')
@section('title', 'الجدول والحضور')
@section('content')
<style>
    .schedule-filter,.schedule-fields {display:grid; align-items:end; gap:12px; grid-template-columns:repeat(auto-fit,minmax(168px,1fr));}
    .schedule-filter label,.schedule-fields label {display:grid; gap:4px;}
    .schedule-fields input,.schedule-fields select,.lesson-form input[type=date] {min-height:40px;width:100%;box-sizing:border-box;padding:6px 9px;border:1px solid var(--border);border-radius:8px;background:var(--paper,#fff);color:var(--ink);font:inherit;}
    .lesson-form label {display:grid;gap:4px;}
    .schedule-filter form,.lesson-form {display:flex;align-items:end;gap:8px;flex-wrap:wrap;}
    .schedule-gap {margin-block:16px;}
    .slot-table {min-width:700px;}
    .slot-table td {vertical-align:top;}
    .schedule-note {margin:8px 0;color:var(--text-muted);}
</style>
<header class="card">
    <span class="section-tag">شؤون المدرسة</span>
    <h1>الجدول والحضور</h1>
    <p class="schedule-note">رتّب حصص الفصل من إسنادات المعلمين، وسجّل حضور الطلاب مرة واحدة في اليوم. السجل القديم محفوظ.</p>
    <div class="schedule-filter">
        <form method="get" action="{{ route('admin.academic-schedule.index') }}">
            <label>الفرع<select name="branch">@foreach($branches as $b)<option value="{{ $b->id }}" @selected((int) $b->id === $branch)>{{ $b->name }}</option>@endforeach</select></label><button class="btn btn-outline" type="submit">عرض الفرع</button>
        </form>
        @if($years->isNotEmpty())
            <form method="get" action="{{ route('admin.academic-schedule.index') }}"><input type="hidden" name="branch" value="{{ $branch }}">
                <label>السنة الدراسية<select name="year">@foreach($years as $y)<option value="{{ $y->id }}" @selected((int) $y->id === $year)>{{ $y->name }} · {{ ['draft'=>'تحت التجهيز','active'=>'مفعّلة','closed'=>'مقفولة'][$y->state] }}</option>@endforeach</select></label><button class="btn btn-outline" type="submit">عرض السنة</button>
            </form>
        @endif
        @if($sections->isNotEmpty())
            <form method="get" action="{{ route('admin.academic-schedule.index') }}"><input type="hidden" name="branch" value="{{ $branch }}"><input type="hidden" name="year" value="{{ $year }}">
                <label>الفصل<select name="section">@foreach($sections as $s)<option value="{{ $s->id }}" @selected((int) $s->id === $section)>{{ $s->grade }} · {{ $s->name }}{{ $s->archived ? ' (مؤرشف)' : '' }}</option>@endforeach</select></label><button class="btn btn-outline" type="submit">عرض الفصل</button>
            </form>
        @endif
    </div>
</header>
@include('admin.teacher-tool-feedback')
@if(!$selectedSection)
    <section class="card schedule-gap"><h2>ما في فصل جاهز للجدول</h2><p>جهّز السنة والفصل والإسناد من «القيد والفصول» أولاً.</p></section>
@else
    @if($canAttendance && $selectedYear->state !== 'draft' && $selectedYear->starts_on <= $today)
        <section class="card schedule-gap">
            <h2>حضور اليوم</h2><p class="schedule-note">كشف واحد للفصل في التاريخ المختار، ما بيتكرر لكل حصة.</p>
            <form class="lesson-form" method="get" action="{{ route('admin.academic-schedule.choose',['section'=>$section]) }}">
                <label>التاريخ<input type="date" name="date" min="{{ $selectedYear->starts_on }}" max="{{ min($today,$selectedYear->ends_on) }}" value="{{ min($today,$selectedYear->ends_on) }}" required></label>
                <button type="submit" class="btn">فتح كشف حضور اليوم</button>
            </form>
        </section>
    @endif
    @if($canAttendance)
        <section class="card schedule-gap">
            <h2>المكلّف بالتحضير اليومي</h2>
            @forelse($dutyOptions['duties'] as $duty)
                <p><strong>{{ $duty->name }}</strong> · <bdi>{{ $duty->starts_on }}</bdi> إلى قبل <bdi>{{ $duty->ends_before }}</bdi></p>
                @if($duty->ends_before > $today && $duty->starts_on < $duty->ends_before && $selectedYear->state !== 'closed')
                    <details><summary>إنهاء التكليف</summary><form class="lesson-form" method="post" action="{{ route('admin.academic-schedule.duty-end',['duty'=>$duty->id]) }}">@csrf
                        <label>أول يوم بدون التكليف<input name="ends_before" type="date" min="{{ max($duty->starts_on,$today) }}" required></label><button class="btn btn-outline" type="submit">إنهاء</button>
                    </form></details>
                @endif
            @empty<p>لسه ما في معلم أو مشرف مكلّف بالفصل ده.</p>@endforelse
            @if(!$selectedSection->archived && $selectedYear->state !== 'closed' && $selectedYear->ends_on >= $today)
                <details class="schedule-gap"><summary>تكليف معلم أو مشرف</summary>
                    @if(count($dutyOptions['officers']) === 0)<p>ما في حساب معلم مربوط أو مشرف مخوّل في الفرع ده.</p>@else
                        <form class="schedule-fields" method="post" action="{{ route('admin.academic-schedule.duty-assign',compact('section')) }}">@csrf
                            <label>المعلّم أو المشرف<select name="officer" required><option value="">اختار</option>@foreach($dutyOptions['officers'] as $officer)<option value="{{ $officer->id }}">{{ $officer->name }} · {{ $officer->role === 'teacher' ? 'معلم' : 'مشرف' }}</option>@endforeach</select></label>
                            <label>بداية التكليف<input type="date" name="starts_on" value="{{ max($today,$selectedYear->starts_on) }}" required></label>
                            <label>أول يوم بدون التكليف<input type="date" name="ends_before" value="{{ \Carbon\CarbonImmutable::parse($selectedYear->ends_on)->addDay()->toDateString() }}" required></label>
                            <button class="btn" type="submit">حفظ التكليف</button>
                        </form>
                    @endif
                </details>
            @endif
        </section>
    @endif
    <section class="card schedule-gap">
        <h2>الجدول الأسبوعي · {{ $selectedSection->grade }} {{ $selectedSection->name }}</h2>
        @if($slots->isEmpty())<p class="schedule-note">لسه ما في حصص مسجلة للفصل ده.</p>@else
            <div class="table-wrap"><table class="slot-table"><thead><tr><th>اليوم والحصة</th><th>المادة والمعلم</th><th>الوقت والقاعة</th><th>مدة الجدول</th></tr></thead><tbody>
                @foreach($slots as $slot)
                    <tr><td>{{ \App\Services\Academics\AcademicSchedule::DAYS[$slot->weekday] }} · {{ $slot->period_number }}</td>
                    <td><strong>{{ $slot->subject }}</strong><br>{{ $slot->teacher }}</td>
                    <td><bdi>{{ substr($slot->starts_at, 0, 5) }} - {{ substr($slot->ends_at, 0, 5) }}</bdi><br>{{ $slot->room ?: 'بدون قاعة محددة' }}</td>
                    <td><bdi>{{ $slot->starts_on }}</bdi> إلى قبل <bdi>{{ min($slot->ends_before,$slot->assigned_until) }}</bdi>
                    @if($canSchedule && $slot->ends_before > $today && $slot->ends_before > $slot->starts_on)
                        <details><summary>إيقاف الحصة من تاريخ</summary>
                            <form class="lesson-form" method="post" action="{{ route('admin.academic-schedule.end', ['slot'=>$slot->id]) }}">@csrf
                                <label>أول يوم بدون الحصة <input type="date" name="ends_before" min="{{ max($today,$slot->starts_on) }}" required></label>
                                <button class="btn btn-outline btn-sm" type="submit">إيقاف الحصة</button>
                            </form>
                        </details>
                    @endif</td>
                    </tr>
                @endforeach
            </tbody></table></div>
        @endif
    </section>
    @if($canSchedule)
        <section class="card schedule-gap"><h2>إضافة حصة أسبوعية</h2>
            @if($assignments->isEmpty())<p class="schedule-note">أضف إسناد مادة لمعلم في الفصل ده قبل تجهيز الجدول.</p>@else
                <form class="schedule-fields" method="post" action="{{ route('admin.academic-schedule.create', ['section'=>$section]) }}">@csrf
                    <label>المادة والمعلم<select name="assignment" required><option value="">اختار إسناد</option>@foreach($assignments as $a)<option value="{{ $a->id }}" @selected((string) old('assignment') === (string) $a->id)>{{ $a->subject }} · {{ $a->teacher }} ({{ $a->starts_on }} إلى قبل {{ $a->ends_before }})</option>@endforeach</select></label>
                    <label>اليوم<select name="weekday" required>@foreach(\App\Services\Academics\AcademicSchedule::DAYS as $id=>$name)<option value="{{ $id }}" @selected((int) old('weekday') === $id)>{{ $name }}</option>@endforeach</select></label>
                    <label>رقم الحصة<input name="period_number" type="number" min="1" max="24" value="{{ old('period_number',1) }}" required></label>
                    <label>تبدأ الساعة<input name="starts_at" type="time" value="{{ old('starts_at') }}" required></label>
                    <label>تنتهي الساعة<input name="ends_at" type="time" value="{{ old('ends_at') }}" required></label>
                    <label>القاعة (اختياري)<input name="room" maxlength="60" value="{{ old('room') }}"></label>
                    <label>بداية سريان الجدول<input name="starts_on" type="date" min="{{ max($today,$selectedYear->starts_on) }}" value="{{ old('starts_on',max($today,$selectedYear->starts_on)) }}" required></label>
                    <label>أول يوم بدون الحصة<input name="ends_before" type="date" value="{{ old('ends_before',\Carbon\CarbonImmutable::parse($selectedYear->ends_on)->addDay()->toDateString()) }}" required></label>
                    <button class="btn" type="submit">حفظ الحصة</button>
                </form>
            @endif
        </section>
    @endif
@endif
@endsection
