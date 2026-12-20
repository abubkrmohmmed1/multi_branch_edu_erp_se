@extends('admin.layout')
@section('title', 'إنشاء مسودة فاتورة')
@section('content')
<div class="section-tag">لوحة الإدارة / المالية / مسودة فاتورة</div>
<section class="card" style="padding:20px;max-width:640px">
    <h1>إنشاء مسودة فاتورة سنوية</h1>
    <p>{{ $student->full_name }} · <bdi>{{ $student->academic_code }}</bdi></p>
    <p>تبدأ الفاتورة بلا خصم تلقائي. يمكن للموظف المخوّل اختيار نسبة أو مبلغ ثابت من داخل المسودة.</p>
    <form method="post" action="{{ route('admin.invoices.create-draft', ['student' => $student->id]) }}">
        @csrf
        <input type="hidden" name="request_key" value="{{ old('request_key', (string) \Illuminate\Support\Str::uuid()) }}" />
        <p><label>السنة الدراسية (اختياري) <input name="academic_year" placeholder="2026-2027" maxlength="9" value="{{ old('academic_year') }}" /></label></p>
        <p><label><input type="checkbox" name="include_transport" value="1" @checked(old('include_transport')) /> تشمل رسوم الترحيل</label></p>
        <button type="submit" class="btn">إنشاء المسودة</button>
    </form>
</section>
@endsection
