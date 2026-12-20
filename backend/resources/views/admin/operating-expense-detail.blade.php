@extends('admin.layout')
@section('title', $doc->kind === 'bill' ? 'فاتورة مورد' : 'سند صرف مباشر')
@section('content')
@include('admin.operating-expense-style')
@php
    use App\Services\Accounting\PaymentAmount;
    $isBill = $doc->kind === 'bill';
    $left = (int) $doc->total_cents - $balances['paid'];
    $available = max(0, $left - $balances['reserved']);
@endphp
<div class="section-tag">الموردون والمنصرفات / تفاصيل المستند</div>
<div class="page-head"><div><h1>{{ $isBill ? 'فاتورة مورد' : 'سند صرف مباشر' }} <bdi>#{{ $doc->id }}</bdi></h1><p>{{ $doc->vendor_name }} · {{ $doc->branch_name }}</p></div><div class="action-row"><a href="{{ route('admin.expenses.index') }}" class="btn btn-outline">العودة إلى السجل</a>
    @if($doc->state === 'draft' && $canEdit)<a href="{{ route('admin.expenses.edit', $doc->id) }}" class="btn btn-outline">تعديل المسودة</a>@endif</div></div>
<section class="card expense-section" aria-labelledby="expense-info-title">
    <h2 class="card-title" id="expense-info-title"><span>بيانات المستند</span><span>@include('admin.operating-expense-state', ['paid' => $balances['paid'], 'reserved' => $balances['reserved']])</span></h2>
    <dl class="form-grid expense-kv">
        <div><dt>مرجع المستند</dt><dd><bdi>{{ $doc->source_ref }}</bdi></dd></div><div><dt>تصنيف المصروف</dt><dd>{{ $doc->category }}</dd></div>
        <div><dt>تاريخ المستند</dt><dd><bdi>{{ $doc->document_on }}</bdi></dd></div><div><dt>{{ $isBill ? 'تاريخ القيد' : 'تاريخ الصرف المسجل' }}</dt><dd><bdi>{{ $doc->posting_on }}</bdi></dd></div>
        @if($isBill)<div><dt>تاريخ الاستحقاق</dt><dd><bdi>{{ $doc->due_on }}</bdi></dd></div>@endif
        <div><dt>أعدّ المستند</dt><dd>{{ $doc->creator_name }}</dd></div>
        @if($doc->checker_name)<div><dt>المعتمد</dt><dd>{{ $doc->checker_name }}</dd></div>@endif
        @if($doc->move_name)<div><dt>رقم القيد</dt><dd><bdi>{{ $doc->move_name }}</bdi></dd></div>@endif
        @if($doc->reversal_move_name)<div><dt>القيد العكسي</dt><dd><bdi>{{ $doc->reversal_move_name }}</bdi> · {{ $doc->reversal_reason }}</dd></div>@endif
    </dl>
    @if($doc->evidence_id)<a class="btn btn-outline btn-sm" href="{{ route('admin.expenses.evidence', $doc->id) }}">تنزيل المستند المؤيد</a>@endif
</section>
<section class="card finance-card expense-section" aria-labelledby="expense-lines-title">
    <div class="finance-head"><h2 id="expense-lines-title">بنود المستند</h2><strong><bdi>{{ PaymentAmount::decimal((int) $doc->total_cents) }} {{ $doc->currency_code }}</bdi></strong></div>
    <table class="finance-table"><thead><tr><th scope="col">البند</th><th scope="col">الكمية</th><th scope="col">سعر الوحدة</th><th scope="col">الإجمالي</th></tr></thead><tbody>
        @foreach($items as $item)<tr><td data-label="البند">{{ $item->description }}</td><td data-label="الكمية">{{ $item->quantity }}</td><td data-label="سعر الوحدة"><bdi>{{ PaymentAmount::decimal((int) $item->unit_cents) }}</bdi></td>
            <td data-label="الإجمالي"><bdi>{{ PaymentAmount::decimal((int) $item->quantity * (int) $item->unit_cents) }}</bdi></td></tr>@endforeach
    </tbody></table>
</section>
@if($doc->state === 'draft' && $canEdit)
    <section class="card expense-section"><h2 class="card-title">إرسال للمراجعة</h2>
        @if($doc->evidence_id)
        <form method="POST" action="{{ route('admin.expenses.act', [$doc->id, 'submit']) }}">@csrf<input type="hidden" name="revision" value="{{ $doc->revision }}"><button type="submit" class="btn">إرسال للمراجعة</button></form>
        @else <p class="expense-note">أضف المستند المؤيد بتعديل المسودة أولاً، ثم أرسلها للمراجعة.</p> @endif
        <details style="margin-top:12px;"><summary>إلغاء المسودة</summary>
            <form method="POST" action="{{ route('admin.expenses.act', [$doc->id, 'discard']) }}" class="action-row" style="align-items:end;margin-top:8px;">@csrf<input type="hidden" name="revision" value="{{ $doc->revision }}">
                <div class="field"><label for="discard-expense">سبب الإلغاء</label><input id="discard-expense" name="reason" type="text" maxlength="255" required></div><button type="submit" class="btn btn-outline">إلغاء دون قيد</button></form>
        </details>
    </section>
@elseif($doc->state === 'submitted')
    <section class="card expense-section"><h2 class="card-title">المراجعة والاعتماد</h2>
        @if($canReview)
            <form method="POST" action="{{ route('admin.expenses.act', [$doc->id, 'approve']) }}">@csrf<input type="hidden" name="revision" value="{{ $doc->revision }}">
                <label style="display:flex;gap:8px;margin-bottom:10px;"><input type="checkbox" name="reviewed" value="1" required>
                    <span>{{ $isBill ? 'راجعت المستند والبنود. الاعتماد يثبت الدين للمورد ولا يسدده.' : 'راجعت المستند وتأكدت أن هذا الصرف تم خارج النظام ولم يُثبت بفاتورة أخرى.' }}</span></label>
                <button type="submit" class="btn">{{ $isBill ? 'اعتماد وترحيل الفاتورة' : 'اعتماد سند الصرف' }}</button>
            </form>
            <details style="margin-top:12px;"><summary>إعادة إلى المسودة</summary>
                <form method="POST" action="{{ route('admin.expenses.act', [$doc->id, 'return']) }}" class="action-row" style="align-items:end;margin-top:8px;">@csrf<input type="hidden" name="revision" value="{{ $doc->revision }}">
                    <div class="field"><label for="return-expense">سبب الإعادة</label><input id="return-expense" name="reason" type="text" maxlength="255" required></div><button type="submit" class="btn btn-outline">إعادة للتعديل</button></form>
            </details>
        @else <p class="expense-note">المستند بانتظار اعتماد الإدارة المالية في الفرع.</p> @endif
    </section>
@endif
@if($isBill && $doc->state === 'posted')
    <section class="grid grid-3 expense-section" aria-label="رصيد الفاتورة">
        <div class="card"><div class="kpi-label">المسدد المؤكد</div><div class="kpi-value"><bdi>{{ PaymentAmount::decimal($balances['paid']) }} {{ $doc->currency_code }}</bdi></div></div>
        <div class="card"><div class="kpi-label">المتبقي للمورد</div><div class="kpi-value"><bdi>{{ PaymentAmount::decimal($left) }} {{ $doc->currency_code }}</bdi></div></div>
        <div class="card"><div class="kpi-label">من المتبقي: تحويل قيد المطابقة</div><div class="kpi-value"><bdi>{{ PaymentAmount::decimal($balances['reserved']) }} {{ $doc->currency_code }}</bdi></div></div>
    </section>
    @if($canReview && $available > 0)
        <section class="card expense-section"><h2 class="card-title">تسجيل تسديد تم خارج النظام</h2><p class="expense-note">المتاح للتسجيل الآن <bdi>{{ PaymentAmount::decimal($available) }} {{ $doc->currency_code }}</bdi>. لا يحتسب التحويل البنكي قبل تأكيد بند الخصم.</p>
            <form method="POST" action="{{ route('admin.expenses.act', [$doc->id, 'pay']) }}" enctype="multipart/form-data">@csrf
                <input type="hidden" name="request_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                <div class="form-grid expense-fields">
                    <div class="field"><label for="pay-amount">المبلغ</label><input id="pay-amount" name="amount" type="text" dir="ltr" inputmode="decimal" maxlength="13" required></div>
                    <div class="field"><label for="pay-channel">طريقة التسديد</label><select id="pay-channel" name="channel" required><option value="">اختر الطريقة</option><option value="cash">نقداً</option><option value="bank">تحويل بنكي</option></select></div>
                    <div class="field"><label for="pay-date">تاريخ التسديد أو التحويل</label><input class="expense-input" id="pay-date" name="recorded_on" type="date" value="{{ now()->toDateString() }}" min="{{ $doc->posting_on }}" max="{{ now()->toDateString() }}" required></div>
                    <div class="field"><label for="pay-reference">مرجع الصندوق أو التحويل</label><input id="pay-reference" name="reference_no" type="text" maxlength="80" required></div>
                    <div class="field expense-evidence-field"><label for="pay-evidence">مرفق مؤيد (اختياري)</label><input class="expense-input" id="pay-evidence" name="evidence" type="file" accept="application/pdf,image/jpeg,image/png"></div>
                </div>
                <label style="display:flex;gap:8px;margin:12px 0;"><input type="checkbox" name="paid_outside" value="1" required><span>المبلغ صُرف فعلاً خارج النظام ولم يسبق تسجيله.</span></label>
                <button type="submit" class="btn">تسجيل التسديد</button>
            </form>
        </section>
    @endif
@endif
@if($payments->isNotEmpty())
    <section class="card finance-card expense-section" aria-labelledby="expense-payments-title">
        <div class="finance-head"><h2 id="expense-payments-title">سجل التسديدات والصرف</h2>@if($canReview)<a class="btn btn-outline btn-sm" href="{{ route('admin.expenses.bank') }}">بنود الخصم البنكي</a>@endif</div>
        <table class="finance-table"><thead><tr><th scope="col">المرجع</th><th scope="col">المبلغ</th><th scope="col">التاريخ</th><th scope="col">الحالة</th><th scope="col">الإجراء</th></tr></thead><tbody>
            @foreach($payments as $pay)
                @php $candidate = $candidates->get($pay->id); @endphp
                <tr><td data-label="المرجع"><bdi>{{ $pay->reference_no }}</bdi><br>{{ $pay->channel === 'cash' ? 'نقداً' : 'تحويل بنكي' }}</td>
                    <td data-label="المبلغ"><bdi>{{ PaymentAmount::decimal((int) $pay->amount_cents) }} {{ $pay->currency_code }}</bdi></td>
                    <td data-label="التاريخ"><bdi>{{ $pay->confirmed_on ?? $pay->recorded_on }}</bdi></td>
                    <td data-label="الحالة">{{ ['confirmed' => 'مؤكد', 'pending' => 'قيد المطابقة', 'discarded' => 'تسجيل ملغى'][$pay->state] }}</td>
                    <td data-label="الإجراء">
                        @if($pay->evidence_id)<a href="{{ route('admin.expenses.evidence', [$doc->id, $pay->id]) }}" class="btn btn-outline btn-sm">مستند التسديد</a>@endif
                        @if($pay->state === 'pending' && $canReview)
                            @if($candidate)
                                <form method="POST" action="{{ route('admin.expenses.act', [$doc->id, 'bank-confirm']) }}" style="margin-bottom:8px;">@csrf
                                    <input type="hidden" name="pay_id" value="{{ $pay->id }}"><input type="hidden" name="debit_id" value="{{ $candidate->id }}">
                                    <a href="{{ route('admin.expenses.bank.evidence', $candidate->id) }}" class="btn btn-outline btn-sm">تنزيل بند الخصم</a>
                                    <div>{{ $candidate->bank_account_label }} · <bdi>{{ $candidate->debited_on }}</bdi></div>
                                    <label><input type="checkbox" name="confirm_review" value="1" required> راجعت الخصم في الكشف</label>
                                    <button type="submit" class="btn btn-sm">تأكيد مطابقة الصرف</button>
                                </form>
                            @else <p class="expense-note">لا يوجد خصم مطابق غير مستخدم بعد.</p> @endif
                            <details><summary>إلغاء تسجيل غير مؤكد</summary>
                                <form method="POST" action="{{ route('admin.expenses.act', [$doc->id, 'bank-discard']) }}">@csrf<input type="hidden" name="pay_id" value="{{ $pay->id }}">
                                    <div class="field"><label for="bank-discard-{{ $pay->id }}">سبب الإلغاء</label><input id="bank-discard-{{ $pay->id }}" name="reason" type="text" maxlength="255" required></div>
                                    <label><input type="checkbox" name="confirm_review" value="1" required> راجعت عدم الحاجة إلى هذا التسجيل؛ لا يلغي ذلك التحويل الفعلي.</label>
                                    <button type="submit" class="btn btn-outline btn-sm">إلغاء التسجيل دون قيد</button></form>
                            </details>
                        @elseif($pay->bank_debit_id && $canReview)<a href="{{ route('admin.expenses.bank.evidence', $pay->bank_debit_id) }}" class="btn btn-outline btn-sm">تنزيل بند الخصم المؤكد</a>
                        @endif
                    </td></tr>
            @endforeach
        </tbody></table>
    </section>
@endif
@if($isBill && $doc->state === 'posted' && $canReview && $balances['paid'] === 0 && $balances['reserved'] === 0)
    <details class="card expense-section"><summary>عكس فاتورة غير مسددة</summary>
        <p class="expense-note" style="margin-top:10px;">للخطأ المحاسبي فقط. يبقى المستند الأصلي محفوظاً، ولا يرد النظام أموالاً.</p>
        <form method="POST" action="{{ route('admin.expenses.act', [$doc->id, 'reverse']) }}">@csrf
            <div class="form-grid expense-fields"><div class="field"><label for="bill-reversal-date">تاريخ القيد العكسي</label><input class="expense-input" id="bill-reversal-date" type="date" name="reversal_on" value="{{ now()->toDateString() }}" required></div>
                <div class="field"><label for="bill-reversal-reason">سبب العكس</label><input id="bill-reversal-reason" type="text" name="reason" maxlength="255" required></div></div>
            <label style="display:block;margin:9px 0;"><input type="checkbox" name="no_refund" value="1" required> هذا قيد عكسي، وليس ردّ أموال.</label><button type="submit" class="btn btn-outline">اعتماد العكس المحاسبي</button>
        </form>
    </details>
@endif
@endsection
