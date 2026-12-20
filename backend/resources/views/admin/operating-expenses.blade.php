@extends('admin.layout')
@section('title', 'الموردون والمنصرفات')
@section('content')
@include('admin.operating-expense-style')
@php use App\Services\Accounting\PaymentAmount; @endphp
<div class="section-tag">المالية / الموردون والمنصرفات</div>
<div class="page-head"><div><h1>الموردون والمنصرفات</h1><p>فواتير الموردين، تسديداتها، والمنصرفات المباشرة. لا يتغير بها سجل فواتير الطلاب.</p></div><a href="/admin/finance" class="btn btn-outline">رجوع إلى المالية</a></div>
@if($branch?->is_active)
    <section class="card expense-section" aria-labelledby="expense-start-title">
        <h2 class="card-title" id="expense-start-title">تسجيل جديد <span class="pill pill-gold">{{ $branch->name }} · <bdi>{{ $branch->currency_code }}</bdi></span></h2>
        <div class="action-row" style="margin-bottom:12px;">
            <a class="btn" href="{{ route('admin.expenses.new', ['kind' => 'bill']) }}">مسودة فاتورة مورد</a>
            <a class="btn btn-outline" href="{{ route('admin.expenses.new', ['kind' => 'voucher']) }}">مسودة سند صرف مباشر</a>
            @if($canReview)<a class="btn btn-outline" href="{{ route('admin.expenses.bank') }}">بنود الخصم البنكي</a>@endif
        </div>
        <form method="POST" action="{{ route('admin.expenses.vendor') }}" class="action-row" style="align-items:end;">
            @csrf
            <input type="hidden" name="branch_id" value="{{ $branch->id }}">
            <div class="field"><label for="expense-new-vendor">اسم المورد أو المستفيد الجديد</label><input id="expense-new-vendor" type="text" maxlength="120" name="vendor_name" required></div>
            <button type="submit" class="btn btn-outline">إضافة المورد</button>
        </form>
    </section>
@elseif(!$branch)
    <div class="card expense-section">اختر فرعاً من الأعلى لتسجيل مستند أو صرف. يمكنك مراجعة الأرصدة عبر الأفرع المصرّح بها.</div>
@endif
<section class="card finance-card expense-section" aria-labelledby="expense-due-title">
    <div class="finance-head"><div><h2 id="expense-due-title">أرصدة الموردين المستحقة</h2><p>المبلغ قيد المطابقة جزء من المتبقي، ولا يُحتسب تسديداً مؤكداً. تعرض كل عملة وحدها.</p></div></div>
    <table class="finance-table">
        <thead><tr><th scope="col">المورد</th><th scope="col">الفرع</th><th scope="col">العملة</th><th scope="col">المتبقي</th><th scope="col">منه متأخر</th><th scope="col">منه قيد المطابقة</th></tr></thead>
        <tbody>
        @forelse($totals as $total)
            <tr><td data-label="المورد">{{ $total->vendor_name }}</td><td data-label="الفرع">{{ $total->branch_name }}</td><td data-label="العملة"><bdi>{{ $total->currency_code }}</bdi></td>
                <td data-label="المتبقي"><strong><bdi>{{ PaymentAmount::decimal((int) $total->due_total) }}</bdi></strong></td>
                <td data-label="منه متأخر"><bdi>{{ PaymentAmount::decimal((int) $total->overdue_total) }}</bdi></td>
                <td data-label="منه قيد المطابقة"><bdi>{{ PaymentAmount::decimal((int) $total->reserved_total) }}</bdi></td></tr>
        @empty <tr><td colspan="6">لا توجد فواتير مرحّلة غير مسددة في هذا النطاق.</td></tr> @endforelse
        </tbody>
    </table>
    @include('admin.operating-expense-pagination', ['pager' => $totals, 'label' => 'صفحات الأرصدة'])
</section>
<section class="card finance-card" aria-labelledby="expense-register-title">
    <div class="finance-head"><h2 id="expense-register-title">سجل المستندات</h2></div>
    <form method="GET" action="{{ route('admin.expenses.index') }}" class="form-grid expense-fields" style="padding:0 18px 12px;">
        <div class="field"><label for="expense-report-vendor">المورد</label><select id="expense-report-vendor" name="vendor_id"><option value="">الكل</option>
            @foreach($vendors as $vendor)<option value="{{ $vendor->id }}" @selected((int) ($filters['vendor_id'] ?? 0) === (int) $vendor->id)>{{ $vendor->name }} · {{ $vendor->branch_name }}</option>@endforeach
        </select></div>
        <div class="field"><label for="expense-report-kind">المستند</label><select id="expense-report-kind" name="kind"><option value="">الكل</option><option value="bill" @selected(($filters['kind'] ?? '') === 'bill')>فاتورة مورد</option><option value="voucher" @selected(($filters['kind'] ?? '') === 'voucher')>سند صرف مباشر</option></select></div>
        <div class="field"><label for="expense-report-state">حالة فواتير الموردين</label><select id="expense-report-state" name="balance"><option value="">الكل</option>
            <option value="due" @selected(($filters['balance'] ?? '') === 'due')>لها متبقٍ</option><option value="overdue" @selected(($filters['balance'] ?? '') === 'overdue')>متأخرة</option><option value="paid" @selected(($filters['balance'] ?? '') === 'paid')>مسددة</option>
        </select></div>
        <div class="action-row" style="align-items:end;"><button type="submit" class="btn btn-outline">تصفية</button></div>
    </form>
    <table class="finance-table"><thead><tr><th scope="col">المستند</th><th scope="col">المورد والفرع</th><th scope="col">المبلغ</th><th scope="col">الاستحقاق</th><th scope="col">الحالة</th><th scope="col">الإجراء</th></tr></thead><tbody>
        @forelse($rows as $row)
            @php $balance = (int) $row->total_cents - (int) $row->paid; @endphp
            <tr><td data-label="المستند"><div>{{ $row->kind === 'bill' ? 'فاتورة' : 'سند صرف' }} <bdi>#{{ $row->id }}</bdi><br><bdi>{{ $row->source_ref }}</bdi></div></td>
                <td data-label="المورد والفرع"><div>{{ $row->vendor_name }}<br>{{ $row->branch_name }}</div></td>
                <td data-label="المبلغ"><bdi>{{ PaymentAmount::decimal((int) $row->total_cents) }} {{ $row->currency_code }}</bdi></td>
                <td data-label="الاستحقاق"><bdi>{{ $row->due_on ?? '—' }}</bdi></td>
                <td data-label="الحالة"><div>
                    @include('admin.operating-expense-state', ['doc' => $row, 'paid' => (int) $row->paid, 'reserved' => (int) $row->reserved])
                    @if($row->kind === 'bill' && $row->state === 'posted' && $balance > 0 && $row->due_on < $today)<span class="pill pill-danger">متأخرة</span>@endif
                </div></td><td data-label="الإجراء"><a class="btn btn-outline btn-sm" href="{{ route('admin.expenses.show', $row->id) }}">عرض</a></td></tr>
        @empty <tr><td colspan="6">لا توجد مستندات تطابق الفلتر.</td></tr> @endforelse
    </tbody></table>
    @include('admin.operating-expense-pagination', ['pager' => $rows, 'label' => 'صفحات المستندات'])
</section>
@endsection
