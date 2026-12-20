@extends('admin.layout')
@section('title', 'سجل الفواتير')
@section('content')
<div class="section-tag">لوحة الإدارة / المالية / سجل الفواتير</div>
<nav class="page-jumps" aria-label="المالية">
    <a href="{{ url('/admin/finance') }}" class="btn btn-outline">المالية وبنكك</a>
</nav>
@if(in_array('invoices.manage', $permissions, true))
<section class="card" style="padding:12px 16px;margin-bottom:12px">
    <form action="{{ route('admin.invoices.find-student') }}" method="post" class="page-jumps">@csrf
        <label>الرمز الأكاديمي للطالب <input name="academic_code" required maxlength="32" placeholder="STU-…" dir="ltr" value="{{ old('academic_code') }}"></label>
        <button type="submit" class="btn btn-outline">بدء مسودة فاتورة</button>
    </form>
</section>
@endif
@include('admin.invoice-register')
@endsection
