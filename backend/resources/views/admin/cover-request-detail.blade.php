@extends('admin.layout')
@push('styles')@include('admin.partials.teacher-ui')@endpush
@section('brand', $admin ? 'شؤون المدرسة' : 'مساحة المعلم')
@section('title','تفاصيل طلب الحصة')
@section('header-tools')<a class="button" href="{{ route($admin ? 'admin.academic-cover.index' : 'admin.teacher.cover.index', $admin ? ['branch'=>$cover['first']->branch_id] : ['date'=>$cover['first']->date]) }}">رجوع للطلبات</a>@endsection
@section('content')
    @php($swap = $cover['kind'] === 'swap')
    <section class="hero"><h1>{{ $swap ? 'تبديل حصتين' : 'تغطية نفس المادة' }}</h1><p>{{ $cover['first']->branch }} · {{ $cover['first']->grade }} · {{ $cover['first']->section }}</p>
        <p><strong>{{ $cover['expired'] ? 'فات وقت الحصة' : \App\Services\Academics\TeacherCover::STATES[$cover['state']] }}</strong></p>
        @if($cover['resolution_note'])<p>سبب الإلغاء: {{ $cover['resolution_note'] }}</p>@endif
        @if($cover['note'])<p>الملاحظة: {{ $cover['note'] }}</p>@endif
    </section>
    @if(session('teacher_notice'))<p class="notice" role="status">{{ session('teacher_notice') }}</p>@endif
    @include('admin.teacher-tool-feedback')
    <div class="{{ $swap ? 'tool-grid' : '' }}">
        <section class="card"><h2>{{ $swap ? 'الحصة الأولى' : 'الحصة المطلوب تغطيتها' }}</h2><p>في الجدول: {{ $cover['from_teacher'] }} · {{ $cover['first']->subject }}</p>
            <p>الحصة {{ $cover['first']->period_number }} · <bdi>{{ $cover['first']->date }} · {{ substr($cover['first']->starts_at,0,5) }} إلى {{ substr($cover['first']->ends_at,0,5) }}</bdi></p>
            <p><strong>{{ $cover['state'] === 'confirmed' ? 'المعلم بعد التغيير' : 'المعلم المقترح' }}:</strong> {{ $cover['to_teacher'] }} · {{ $swap ? $cover['second']->subject : $cover['first']->subject }}</p>
            @if($cover['first']->actual_teacher ?? null)<p>المعلم المنفّذ: {{ $cover['first']->actual_teacher }}</p>@endif
            @if(!$admin && $cover['state'] === 'confirmed' && $mine === $cover['to_employee_id'])<a href="{{ route('admin.teacher.cover.lesson',['slot'=>$cover['first']->slot_id,'date'=>$cover['first']->date]) }}">فتح درس الحصة الأولى</a>@endif
        </section>
        @if($swap)<section class="card"><h2>الحصة التانية</h2><p>في الجدول: {{ $cover['to_teacher'] }} · {{ $cover['second']->subject }}</p>
            <p>الحصة {{ $cover['second']->period_number }} · <bdi>{{ $cover['second']->date }} · {{ substr($cover['second']->starts_at,0,5) }} إلى {{ substr($cover['second']->ends_at,0,5) }}</bdi></p>
            <p><strong>{{ $cover['state'] === 'confirmed' ? 'المعلم بعد التغيير' : 'المعلم المقترح' }}:</strong> {{ $cover['from_teacher'] }} · {{ $cover['first']->subject }}</p>
            @if($cover['second']->actual_teacher ?? null)<p>المعلم المنفّذ: {{ $cover['second']->actual_teacher }}</p>@endif
            @if(!$admin && $cover['state'] === 'confirmed' && $mine === $cover['from_employee_id'])<a href="{{ route('admin.teacher.cover.lesson',['slot'=>$cover['second']->slot_id,'date'=>$cover['second']->date]) }}">فتح درس الحصة التانية</a>@endif
        </section>@endif
    </div>
    <section class="card" style="margin-top:14px"><h2>الرد على الطلب</h2>
        <p>{{ $swap ? 'التبديل بيتأكد بقبول الزميل، والمشرف بيشوفه للمتابعة.' : 'موافقة الزميل ما بتغيّر الجدول قبل اعتماد المشرف.' }}</p>
        @php($labels = ['accept'=>'قبول الطلب','decline'=>'رفض الطلب','withdraw'=>'سحب الطلب','approve'=>'اعتماد التغطية','cancel'=>'إلغاء التغطية'])
        @foreach($labels as $action=>$label)
            @if($actions[$action])<form class="lesson-form" method="post" action="{{ route($admin ? 'admin.academic-cover.decide' : 'admin.teacher.cover.decide',['id'=>$cover['id'],'action'=>$action]) }}">@csrf
                <input type="hidden" name="revision" value="{{ $cover['revision'] }}">
                @if($action==='cancel')<label>سبب الإلغاء<input name="reason" maxlength="320" required></label>@endif
                <button class="button {{ in_array($action,['accept','approve'],true) ? 'primary' : '' }}">{{ $label }}</button>
            </form>@endif
        @endforeach
    </section>
@endsection
