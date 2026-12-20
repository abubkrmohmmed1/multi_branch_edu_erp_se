@extends('admin.layout')
@section('title', 'تفاصيل الفاتورة')
@section('content')
@php
    $inv = $invoice;
    $actionUrl = fn ($action) => route('admin.invoices.act', ['id' => $inv->id, 'action' => $action]);
    $labels = ['draft'=>'مسودة غير مرحّلة', 'unpaid'=>'غير مدفوعة', 'partial'=>'مدفوعة جزئياً', 'paid'=>'مدفوعة بالكامل', 'cancel'=>'ملغاة'];
    $charges = ['tuition'=>'الرسوم الدراسية', 'transport'=>'الترحيل', 'vat'=>'ضريبة القيمة المضافة', 'additional_fee'=>'رسوم إضافية'];
    $money = fn ($amount) => number_format((float) $amount, 2).' '.$inv->currency_code;
    $key = fn () => (string) \Illuminate\Support\Str::uuid();
    $draftRows = collect(old('items', array_values(array_filter($inv->print_adjustments, fn ($r) => $r['kind'] === 'draft'))));
    if ($draftRows->count() < 24) { $draftRows->push(['label' => '', 'amount' => '']); }
@endphp
<style>
.invoice-detail-content { padding:0 18px 12px; }
.invoice-detail-title bdi { display:inline-block; font-size:clamp(16px, 3.3vw, 26px); overflow-wrap:anywhere; }
.invoice-meta { display:flex; flex-wrap:wrap; gap:6px 14px; margin-bottom:12px; }
.invoice-meta bdi { white-space:nowrap; }
.invoice-totals { display:grid; grid-template-columns:repeat(auto-fit,minmax(120px,1fr)); gap:12px; margin-block:16px }
.invoice-totals div { padding:10px; border:1px solid var(--border); border-radius:10px }
.invoice-actions { display:grid; grid-template-columns:repeat(auto-fit,minmax(min(100%,245px),1fr)); gap:10px }
.invoice-actions details,.invoice-actions form { padding:8px; }
.invoice-actions details { border:1px solid var(--border); border-radius:8px; }
.invoice-actions label { display:block; margin:5px 0; }
.invoice-actions input,.invoice-actions select { display:block; max-width:100%; }
@media (max-width:560px) {
    .invoice-detail-content table, .invoice-detail-content tbody { display:block; min-width:0; }
    .invoice-detail-content thead { position:absolute; width:1px; height:1px; overflow:hidden; clip-path:inset(50%); }
    .invoice-detail-content tr { display:block; border-block-end:1px solid var(--border); padding:5px 0; }
    .invoice-detail-content td { display:grid; grid-template-columns:minmax(70px,.8fr) minmax(0,1.25fr); gap:8px; padding:5px 2px; border:0; }
    .invoice-detail-content td::before { content:attr(data-label); color:var(--text-muted); font-size:12px; font-weight:600; }
    .invoice-detail-content td[colspan] { display:block; }
    .invoice-detail-content td[colspan]::before { display:none; }
}
@media print { body * { visibility:hidden; } #invoice-sheet, #invoice-sheet * { visibility:visible; } #invoice-sheet { position:absolute; inset:0 0 auto; width:100%; box-shadow:none; color:black; } }
</style>
<div class="section-tag">لوحة الإدارة / المالية / سجل الفواتير</div>
<nav class="page-jumps" aria-label="التنقل في سجل الفواتير">
    <a class="btn btn-outline" href="{{ route('admin.invoices.index', request()->only('invoice_q', 'invoice_status', 'invoice_cursor')).'#invoice-register' }}">العودة إلى سجل الفواتير</a>
    <a class="btn btn-outline" href="#invoice-actions">الإجراءات</a>
    <button type="button" class="btn btn-outline" onclick="window.print()">طباعة التفاصيل</button>
</nav>
<section class="card finance-card" id="invoice-sheet" aria-labelledby="invoice-title">
    <div class="finance-head"><div><h1 id="invoice-title" class="invoice-detail-title">فاتورة <bdi>{{ $inv->invoice_number }}</bdi></h1>
        <p>{{ $inv->student_name }} · <bdi>{{ $inv->academic_code }}</bdi> · {{ $inv->branch_name }}</p>
        <p>السنة الدراسية <bdi>{{ $inv->academic_year }}</bdi> · {{ $labels[$inv->display_state] ?? $inv->display_state }}</p>
    </div></div>
    <div class="invoice-detail-content">
    <div class="invoice-totals">
        <div>الصافي<br><strong><bdi>{{ $money($inv->net_amount) }}</bdi></strong></div>
        <div>المدفوع<br><strong><bdi>{{ $money($inv->paid_amount) }}</bdi></strong></div>
        <div>المتبقي<br><strong><bdi>{{ $money($inv->remaining) }}</bdi></strong></div>
    </div>
    <div class="invoice-meta"><span>تاريخ الإصدار: <bdi>{{ $inv->print_issued_on ?? ($inv->state === 'draft' ? 'غير مرحّلة' : 'تاريخ الإصدار غير مثبت') }}</bdi></span><span>الاستحقاق: <bdi>{{ $inv->due_date ?? 'غير محدد' }}</bdi></span></div>
    <h2>البنود والتعديلات</h2>
    <div class="table-wrap"><table role="table"><thead role="rowgroup"><tr role="row"><th scope="col">البند</th><th scope="col">المبلغ</th><th scope="col">التاريخ</th></tr></thead><tbody role="rowgroup">
        @forelse($inv->print_lines as $item)
            <tr role="row"><td data-label="البند">{{ $charges[$item['kind']] ?? $item['kind'] }}</td><td data-label="المبلغ"><bdi>{{ $money($item['amount']) }}</bdi></td><td data-label="التاريخ">الإصدار الأصلي</td></tr>
        @empty
            <tr role="row"><td data-label="البند">إجمالي البنود الأساسية قبل التسويات</td><td data-label="المبلغ"><bdi>{{ $money($inv->print_base_gross ?? $inv->gross_amount) }}</bdi></td><td data-label="التاريخ">لا يوجد تفصيل قديم للبنود</td></tr>
        @endforelse
        @foreach($inv->print_adjustments as $item)
            <tr role="row"><td data-label="البند"><span>{{ ['addition'=>'إضافة: ', 'credit'=>'إشعار دائن: '][$item['kind']] ?? '' }}<bdi>{{ $item['label'] }}</bdi></span></td><td data-label="المبلغ"><bdi>{{ $money($item['amount']) }}</bdi></td><td data-label="التاريخ"><bdi>{{ $item['date'] }}</bdi></td></tr>
        @endforeach
        @if((float) $inv->discount_amount > 0)<tr role="row"><td data-label="البند">الخصم</td><td data-label="المبلغ"><bdi>{{ $money(-$inv->discount_amount) }}</bdi></td><td data-label="التاريخ">غير محدد</td></tr>@endif
    </tbody></table></div>
    <h2>سندات القبض</h2>
    <div class="table-wrap"><table role="table"><thead role="rowgroup"><tr role="row"><th scope="col">السند</th><th scope="col">المبلغ المقبوض</th><th scope="col">المخصّص للفاتورة</th><th scope="col">تاريخ السداد</th></tr></thead><tbody role="rowgroup">
        @forelse($inv->receipts as $receipt)
            <tr role="row"><td data-label="السند"><bdi>{{ $receipt->receipt_number }}</bdi></td><td data-label="المقبوض"><bdi>{{ $money($receipt->amount) }}</bdi></td><td data-label="المخصّص"><bdi>{{ $money($receipt->applied_amount ?? $receipt->amount) }}</bdi></td><td data-label="تاريخ السداد"><bdi>{{ substr($receipt->paid_at ?? '', 0, 10) }}</bdi></td></tr>
        @empty
            <tr><td colspan="4">لا توجد سندات قبض على الفاتورة.</td></tr>
        @endforelse
    </tbody></table></div>
    <p><small>تفاصيل الفاتورة ليست سند قبض.</small></p>
    </div>
</section>
@if($inv->staff_sibling_stages !== null)
<section class="card" id="staff-sibling-note" style="padding:14px 18px; margin-top:12px;" aria-label="ملاحظة داخلية">
    <strong>ملاحظة داخلية: يوجد إخوة مسجلون في المؤسسة</strong>
    @php($siblingStages = json_decode($inv->staff_sibling_stages, true) ?: [])
    @if($siblingStages)<p>المراحل: {{ implode('، ', $siblingStages) }}</p>@endif
    <p><small>للموظفين فقط، لا تظهر في الطباعة ولا ينتج عنها خصم تلقائي.</small></p>
</section>
@endif
<section id="invoice-actions" class="card finance-card" style="margin-top:12px; padding:14px 18px;" aria-labelledby="invoice-actions-title">
    <h2 id="invoice-actions-title">الإجراءات المتاحة</h2>
    @if($inv->payment_reviews_pending > 0)<p>عمليات سداد قيد المراجعة: {{ $inv->payment_reviews_pending }}. لا تُحتسب ضمن المدفوع حتى اعتمادها.</p>@endif
    @if($inv->branch_required && $inv->state !== 'cancel')
        <p>اختر فرع الفاتورة قبل إجراء أي تعديل مالي.</p>
        <a class="btn btn-outline" href="{{ route('admin.invoices.show', ['id' => $inv->id, 'branch_id' => $inv->branch_id]) }}">اختيار {{ $inv->branch_name }}</a>
    @endif
    @if($inv->locked_through)<p>الفترة مقفلة حتى <bdi>{{ $inv->locked_through }}</bdi>. لا يمكن ترحيل قيود في فترة مقفلة.</p>@endif
    @if($inv->duplicate_review)<p>تحتاج هذه الفاتورة إلى مراجعة الفواتير السنوية المكررة قبل التحصيل أو إضافة بنود.</p>@endif
    @if(!in_array(true, array_diff_key($inv->actions, ['notice'=>true]), true))<p>لا توجد إجراءات تعديل متاحة حسب حالة الفاتورة وصلاحياتك الحالية.</p>@endif
    <div class="invoice-actions">
    @if($inv->actions['draft'])
        <details id="manual-discount" @if(old('discount_type')) open @endif><summary>تخفيض يدوي للرسوم الدراسية</summary>
            <form action="{{ $actionUrl('discount') }}" method="post">@csrf
                <label>نوع التخفيض <select name="discount_type" id="discount-type" required>
                    @foreach(['none' => 'بلا خصم', 'percent' => 'نسبة مئوية', 'fixed' => 'مبلغ ثابت'] as $kind => $title)
                    <option value="{{ $kind }}" @selected(old('discount_type', $inv->manual_discount_type ?? 'none') === $kind)>{{ $title }}</option>
                    @endforeach
                </select></label>
                <div id="discount-extra">
                    <label>قيمة التخفيض (نسبة أو {{ $inv->currency_code }}) <input name="discount_value" inputmode="decimal" value="{{ old('discount_value', $inv->manual_discount_value) }}" /></label>
                    <label>سبب التخفيض <input name="discount_reason" maxlength="180" value="{{ old('discount_reason', $inv->manual_discount_reason) }}" /></label>
                </div>
                <p><small>اختيار واحد فقط. راجع الصافي والضريبة قبل الترحيل.</small></p>
                <button class="btn" type="submit">حفظ قرار الخصم</button>
            </form>
        </details>
        <script>
        (() => { const type = document.getElementById('discount-type'), extra = document.getElementById('discount-extra');
            const sync = () => { extra.hidden = type.value === 'none'; extra.querySelectorAll('input').forEach(x => {x.disabled = extra.hidden; x.required = !extra.hidden;}); };
            type.addEventListener('change', sync); sync(); })();
        </script>
        <details><summary>تعديل بنود المسودة</summary>
            <form method="POST" action="{{ $actionUrl('draft') }}">@csrf
                @foreach($draftRows as $i => $item)
                    <label>اسم البند <input name="items[{{ $i }}][label]" maxlength="100" value="{{ is_scalar($item['label'] ?? null) ? $item['label'] : '' }}" /></label>
                    <label>المبلغ <input name="items[{{ $i }}][amount]" inputmode="decimal" value="{{ is_scalar($item['amount'] ?? null) ? $item['amount'] : '' }}" /></label>
                @endforeach
                <p><small>اترك الاسم والمبلغ فارغين لحذف البند من المسودة.</small></p>
                <button class="btn" type="submit">حفظ البنود</button>
            </form>
        </details>
    @endif
    @if($inv->actions['post'])
        <details><summary>ترحيل المسودة</summary><form method="POST" action="{{ $actionUrl('post') }}">@csrf
            <p>بعد الترحيل لا تُعدّل بنود الإصدار الأصلي.</p><button class="btn" type="submit">تأكيد الترحيل</button>
        </form></details>
    @endif
    @if($inv->actions['payment'])
        <details><summary>تسجيل سداد</summary><form method="POST" action="{{ $actionUrl('payment') }}">@csrf
            <input type="hidden" name="request_key" value="{{ $key() }}" />
            <label>المبلغ <input name="amount" inputmode="decimal" required /></label>
            <label>طريقة السداد <select name="payment_channel" required><option value="">اختر الطريقة</option><option value="cash">نقدي</option><option value="bankak">بنكك</option><option value="bank_transfer">تحويل بنكي</option><option value="cheque">شيك</option></select></label>
            <label>مرجع العملية البنكية <input name="reference_no" maxlength="64" /></label>
            <p><small>التحويل والشيك يبقيان معلّقين حتى مطابقة كشف البنك. تسجيل النقدي يصدر سند قبض بتاريخ اليوم.</small></p>
            <button class="btn" type="submit">حفظ السداد</button>
        </form></details>
    @endif
    @foreach(['append'=>'ترحيل بند إضافي','credit'=>'إصدار إشعار دائن'] as $action => $label)
        @if($inv->actions[$action])
            <details><summary>{{ $label }}</summary><form method="POST" action="{{ $actionUrl($action) }}">@csrf
                <input type="hidden" name="request_key" value="{{ $key() }}" />
                @if($action === 'append')<label>اسم البند <input name="label" maxlength="100" required /></label>@endif
                <label>المبلغ <input name="amount" inputmode="decimal" required /></label>
                @if($action === 'credit' && (float) ($inv->invoice_tax_amount ?? 0) > 0)
                    <label>الضريبة ضمن مبلغ الإشعار (أدخل صفراً إن لم يشمل ضريبة) <input name="invoice_tax_amount" inputmode="decimal" required /></label>
                @endif
                <label>سبب الإجراء <input name="reason" maxlength="255" required /></label>
                <p><small>{{ $action === 'credit' ? 'تصحيح محاسبي؛ لا يصرف أموالاً.' : 'قيد مستقل على نفس رقم الفاتورة، دون تعديل السدادات.' }}</small></p>
                <button class="btn" type="submit">{{ $label }}</button>
            </form></details>
        @endif
    @endforeach
    </div>
</section>
@endsection
