@extends('admin.layout')
@section('title', 'سجل الفواتير')
@section('content')
<div class="section-tag">لوحة الإدارة / المالية / سجل الفواتير</div>
<nav class="page-jumps" aria-label="المالية">
    <a href="{{ url('/admin/finance') }}" class="btn btn-outline">المالية وبنكك</a>
</nav>
@include('admin.invoice-register')
@endsection
