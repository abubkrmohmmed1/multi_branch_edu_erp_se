@extends('admin.layout')
@section('title', 'بنود الخصم البنكي')
@section('content')
@include('admin.operating-expense-style')
@php use App\Services\Accounting\PaymentAmount; @endphp
<div class="section-tag">الموردون والمنصرفات / الخصم البنكي</div>
<div class="page-head"><div><h1>بنود الخصم البنكي</h1><p>أدخل الخصم كما يظهر في كشف حساب الفرع. لا تُنشئ إضافة البند أي قيد، والمطابقة من صفحة الفاتورة أو السند.</p></div><a href="{{ route('admin.expenses.index') }}" class="btn btn-outline">العودة إلى السجل</a></div>
@if(!$branch)
    <div class="card">اختر الفرع من الأعلى أولاً.</div>
@else
    @if($branch->is_active)
    <section class="card expense-section" aria-labelledby="new-debit-title">
        <h2 class="card-title" id="new-debit-title">إضافة بند خصم من الكشف <span class="pill pill-gold">{{ $branch->name }} · <bdi>{{ $branch->currency_code }}</bdi></span></h2>
        <form method="POST" action="{{ route('admin.expenses.bank.create') }}" enctype="multipart/form-data">@csrf
            <input type="hidden" name="branch_id" value="{{ $branch->id }}"><input type="hidden" name="currency_code" value="{{ $branch->currency_code }}">
            <div class="form-grid expense-fields">
                <div class="field"><label for="debit-account">اسم حساب الفرع أو آخر أرقامه</label><input id="debit-account" name="bank_account_label" type="text" maxlength="100" required></div>
                <div class="field"><label for="debit-ref">مرجع الخصم في الكشف</label><input id="debit-ref" name="reference_no" type="text" maxlength="80" required></div>
                <div class="field"><label for="debit-date">تاريخ الخصم البنكي</label><input class="expense-input" id="debit-date" name="debited_on" type="date" max="{{ now()->toDateString() }}" required></div>
                <div class="field"><label for="debit-amount">مبلغ الخصم</label><input id="debit-amount" name="amount" type="text" dir="ltr" inputmode="decimal" maxlength="13" required></div>
                <div class="field expense-evidence-field"><label for="debit-evidence">نسخة من بند الكشف</label><input class="expense-input" id="debit-evidence" name="evidence" type="file" accept="application/pdf,image/jpeg,image/png" required><small>أرفق الجزء الذي يثبت العملية فقط.</small></div>
            </div>
            <label style="display:flex;gap:8px;margin:12px 0;"><input type="checkbox" name="debit_attested" value="1" required><span>هذا بند خصم فعلي من كشف حساب الفرع، وليس إشعار تحويل فقط.</span></label>
            <button type="submit" class="btn">حفظ بند الخصم للمطابقة</button>
        </form>
    </section>
    @endif
    <section class="card finance-card" aria-labelledby="debit-register-title"><div class="finance-head"><h2 id="debit-register-title">سجل الخصم</h2></div>
        <table class="finance-table"><thead><tr><th scope="col">المرجع</th><th scope="col">تاريخ الخصم</th><th scope="col">المبلغ</th><th scope="col">الحالة</th><th scope="col">الإجراء</th></tr></thead><tbody>
            @forelse($debits as $debit)<tr><td data-label="المرجع"><bdi>{{ $debit->reference_no }}</bdi></td><td data-label="التاريخ"><bdi>{{ $debit->debited_on }}</bdi></td>
                <td data-label="المبلغ"><bdi>{{ PaymentAmount::decimal((int) $debit->amount_cents) }} {{ $debit->currency_code }}</bdi></td>
                <td data-label="الحالة">{{ $debit->document_id ? 'مطابق' : ($debit->discarded_at ? 'مستبعد' : 'قيد المراجعة') }}</td>
                <td data-label="الإجراء"><a class="btn btn-outline btn-sm" href="{{ route('admin.expenses.bank.evidence', $debit->id) }}">تنزيل مستند الكشف</a>
                    @if($debit->document_id)<a class="btn btn-outline btn-sm" href="{{ route('admin.expenses.show', $debit->document_id) }}">عرض المستند المطابق</a>
                    @elseif(!$debit->discarded_at)<details><summary>استبعاد بند غير مستخدم</summary><form method="POST" action="{{ route('admin.expenses.bank.discard', $debit->id) }}">@csrf<input type="hidden" name="branch_id" value="{{ $branch->id }}">
                        <div class="field"><label for="discard-debit-{{ $debit->id }}">سبب الاستبعاد</label><input type="text" id="discard-debit-{{ $debit->id }}" name="reason" maxlength="255" required></div><button class="btn btn-outline btn-sm" type="submit">استبعاد البند</button></form></details>
                    @endif
                </td></tr>
            @empty<tr><td colspan="5">لا توجد بنود خصم مسجلة لهذا الفرع.</td></tr>@endforelse
        </tbody></table>
        @include('admin.operating-expense-pagination', ['pager' => $debits, 'label' => 'صفحات كشف الخصم'])
    </section>
@endif
@endsection
