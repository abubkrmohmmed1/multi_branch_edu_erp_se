@extends('admin.layout')
@section('title', 'ضريبة الفواتير')
@section('content')
<div class="section-tag">المالية / إعدادات الفرع</div>
<div class="page-head"><div><h1>ضريبة الفواتير</h1><p>اختيار لكل فرع على حدة. الضريبة المحصّلة تُرحّل إلى التزام، لا إلى إيراد الرسوم.</p></div><a href="/admin/finance" class="btn btn-outline">المالية وبنكك</a></div>
@if(!$branch)
    <section class="card"><h2 class="card-title">اختر فرعاً أولاً</h2><p>استخدم قائمة الأفرع أعلى الصفحة.</p></section>
@else
    <section class="card" style="max-width:760px;">
        <h2 class="card-title">{{ $branch->name }} <span class="pill {{ $policy['invoice_tax_enabled'] ? 'pill-green' : 'pill-gold' }}">{{ $policy['invoice_tax_enabled'] ? 'مفعّلة' : 'غير مفعّلة' }}</span></h2>
        @if($policy['invoice_tax_needs_review'])<p class="alert alert-danger">توجد نسبة قديمة دون قرار تفعيل. حدّد سياسة الفرع قبل إصدار فواتير جديدة. لن تتغير الفواتير السابقة.</p>@endif
        <form method="POST" action="{{ route('admin.invoice-tax.save') }}">@csrf
            <input type="hidden" name="branch_id" value="{{ $branch->id }}">
            <div class="form-grid" style="margin:14px 0;">
                <div class="field"><label for="invoice-tax-state">الحالة</label><select id="invoice-tax-state" name="invoice_tax_enabled"><option value="0" @selected(! $policy['invoice_tax_enabled'])>لا تُحصّل ضريبة</option><option value="1" @selected($policy['invoice_tax_enabled'])>تفعيل الضريبة لهذا الفرع</option></select></div>
                <div class="field"><label for="invoice-tax-rate">النسبة المعتمدة (%)</label><input id="invoice-tax-rate" type="number" min="0" max="50" step="0.01" name="tax_vat_percent" value="{{ old('tax_vat_percent', $policy['tax_vat_percent']) }}" required></div>
            </div>
            <p><small>أدخل فقط النسبة المراجعة محاسبياً لهذا الفرع. هذا الإعداد للفواتير الجديدة ولا يعدّل القيود السابقة.</small></p>
            <button class="btn" type="submit">حفظ سياسة الفرع</button>
        </form>
    </section>
@endif
@endsection
