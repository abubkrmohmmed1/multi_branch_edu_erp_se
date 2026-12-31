@extends('admin.layout')
@push('styles')@include('admin.partials.teacher-ui')@endpush
@section('title','طلب تغطية أو تبديل')
@section('header-tools')<a class="button" href="{{ route('admin.teacher.cover.index',['date'=>$first->date]) }}">طلبات الحصص</a>@endsection
@section('content')
    <section class="hero"><h1>طلب تغطية أو تبديل</h1><p>{{ $first->grade }} · {{ $first->section }} · {{ $first->subject }} · {{ $first->branch }}</p>
        <p>الحصة {{ $first->period_number }} · <bdi>{{ $first->date }} · {{ substr($first->starts_at,0,5) }} إلى {{ substr($first->ends_at,0,5) }}</bdi></p></section>
    @include('admin.teacher-tool-feedback')
    <div class="tool-grid">
        <section class="card"><h2>تغطية نفس المادة</h2><p>المعلم البديل يقبل الطلب أول، وبعده المشرف يعتمد التغطية.</p>
            @if($teachers->isNotEmpty())
                <form class="stack" method="post" action="{{ route('admin.teacher.cover.create') }}">@csrf
                    <input type="hidden" name="kind" value="cover"><input type="hidden" name="slot" value="{{ $first->slot_id }}"><input type="hidden" name="date" value="{{ $first->date }}">
                    <label>المعلم البديل<select name="teacher" required><option value="">اختار معلم</option>@foreach($teachers as $t)<option value="{{ $t->id }}">{{ $t->full_name }}</option>@endforeach</select></label>
                    <label>ملاحظة للزميل (اختياري)<textarea name="note" maxlength="320"></textarea></label><button class="button primary">إرسال طلب التغطية</button>
                </form>
            @else<p class="notice">ما في معلم متاح لنفس المادة في الزمن ده.</p>@endif
        </section>
        <section class="card"><h2>تبديل حصتين</h2><p>كل معلم يقدّم مادته لنفس الفصل في وقت زميله. قبول الزميل بيأكد التبديل.</p>
            <form class="lesson-form" method="get" action="{{ route('admin.teacher.cover.options',['slot'=>$first->slot_id,'date'=>$first->date]) }}">
                <label>تاريخ الحصة التانية<input type="date" name="swap_date" value="{{ $swapDate }}" min="{{ $today }}" required></label><button class="button">عرض الحصص المتاحة</button>
            </form>
            @if($swaps->isNotEmpty())
                <form class="stack" method="post" action="{{ route('admin.teacher.cover.create') }}">@csrf
                    <input type="hidden" name="kind" value="swap"><input type="hidden" name="slot" value="{{ $first->slot_id }}"><input type="hidden" name="date" value="{{ $first->date }}"><input type="hidden" name="swap_date" value="{{ $swapDate }}">
                    <label>الحصة التانية<select name="swap_slot" required><option value="">اختار حصة</option>@foreach($swaps as $o)<option value="{{ $o->slot_id }}">{{ $o->subject }} · {{ $o->teacher }} · {{ substr($o->starts_at,0,5) }}</option>@endforeach</select></label>
                    <label>ملاحظة للزميل (اختياري)<textarea name="note" maxlength="320"></textarea></label><button class="button primary">إرسال طلب التبديل</button>
                </form>
            @else<p class="notice">ما في حصة قابلة للتبديل في اليوم المختار.</p>@endif
        </section>
    </div>
@endsection
