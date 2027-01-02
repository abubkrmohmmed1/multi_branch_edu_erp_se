@extends('admin.layout')
@push('styles')@include('admin.partials.teacher-ui')@endpush
@section('title', 'تعيين كلمة المرور')
@section('brand', 'حساب الموظف')
@section('content')
    <section class="card password">
        <h1>{{ $requiresReset ? 'فعّل حسابك' : 'تغيير كلمة المرور' }}</h1>
        <p>{{ $requiresReset ? 'عيّن كلمة مرور خاصة بيك قبل ما تستخدم النظام.' : 'اختار كلمة مرور جديدة لحسابك.' }}</p>
        @if($errors->any())<ul role="alert" class="errors">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>@endif
        <form class="stack" method="post" action="{{ route('admin.staff.password.store') }}">
            @csrf
            <label>{{ $requiresReset ? 'رمز الدعوة' : 'كلمة المرور الحالية' }}<input type="password" name="current_password" autocomplete="current-password" required></label>
            <label>كلمة المرور الجديدة (12 حرف على الأقل)<input type="password" name="new_password" autocomplete="new-password" minlength="12" maxlength="72" required></label>
            <label>تأكيد كلمة المرور الجديدة<input type="password" name="new_password_confirmation" autocomplete="new-password" minlength="12" maxlength="72" required></label>
            <button class="button primary" type="submit">حفظ كلمة المرور</button>
        </form>
    </section>
@endsection
