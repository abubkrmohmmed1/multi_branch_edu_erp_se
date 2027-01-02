@extends('admin.layout')
@push('styles')@include('admin.partials.teacher-ui')@endpush
@section('brand','شؤون المدرسة')
@section('title','سجل تغطية وتبديل الحصص')
@section('header-tools')<a class="button" href="{{ route('admin.teacher.home') }}">لوحة الإدارة</a>@endsection
@section('content')
    <section class="hero"><h1>سجل تغطية وتبديل الحصص</h1><p>المشرف يعتمد تغطية نفس المادة بعد موافقة المعلم البديل. التبديل يتأكد بقبول الزميل، ويظهر هنا للمتابعة.</p>
        @if($branches->count() > 1)
            <form class="lesson-form" method="get" action="{{ route('admin.academic-cover.index') }}"><label>الفرع<select name="branch">@foreach($branches as $option)<option value="{{ $option->id }}" @selected((int)$option->id === $branch)>{{ $option->name }}</option>@endforeach</select></label><button class="button primary">عرض طلبات الفرع</button></form>
        @else<p>{{ $branches->first()?->name }}</p>@endif
    </section>
    <section class="card"><h2>الطلبات المسجّلة</h2>@include('admin.cover-request-list',['detailRoute'=>'admin.academic-cover.detail'])</section>
@endsection
