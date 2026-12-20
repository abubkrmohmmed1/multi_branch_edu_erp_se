@extends('admin.layout')

@section('title', 'تفاصيل الإيراد الآخر')

@section('content')
@php
    use App\Services\Accounting\OtherRevenueCorrectionService;
    use App\Services\Accounting\OtherRevenueService;
    use App\Services\Accounting\PaymentAmount;
    $lastCorrection = $corrections->last();
    $reversed = $lastCorrection?->kind === OtherRevenueCorrectionService::CASH_ERROR;
    $currentCategory = (int) ($lastCorrection?->to_category_id ?? $lastCorrection?->from_category_id ?? $row->category_id);
@endphp
<style>
    .revenue-detail dd { margin:0; overflow-wrap:anywhere; font-weight:600; }
    .revenue-correction-date { padding:8px 11px; border:1px solid var(--border); border-radius:8px; font:inherit; width:100%; min-width:0; }
    .revenue-detail dt { color:var(--text-muted); font-size:12px; }
    @media (min-width: 350px) and (max-width: 520px) { .revenue-detail dl { grid-template-columns:repeat(2,minmax(0,1fr)); } }
    @media print {
        body,.shell,.content { background:#fff!important; }
        .sidebar,.topbar,.section-tag,.alert,.revenue-no-print { display:none!important; }
        .content { padding:0!important; max-width:none; }
        .revenue-detail { box-shadow:none!important; }
    }
</style>
<div class="section-tag">المالية / الإيرادات الأخرى</div>
<div class="page-head">
    <div><h1>{{ $row->state === 'posted' ? 'سند قبض إيراد آخر' : OtherRevenueService::STATES[$row->state] }}</h1>
        <p>{{ $row->state === 'posted' ? $row->branch_name : 'هذه المسودة ليست سند قبض ولا تدخل في الإجماليات.' }}</p></div>
    <div class="action-row revenue-no-print">
        <a href="{{ route('admin.other-revenue.index') }}" class="btn btn-outline">رجوع إلى السجل</a>
        @if($row->state === 'posted' && !$reversed)<button type="button" class="btn btn-outline" onclick="window.print()">طباعة السند</button>@endif
    </div>
</div>
<section class="card revenue-detail" aria-labelledby="revenue-detail-title" style="margin-bottom:14px;">
    <h2 class="card-title" id="revenue-detail-title">
        @if($row->receipt_number)<bdi>{{ $row->receipt_number }}</bdi>@else<span>بيانات المسودة</span>@endif
        <span class="pill {{ $reversed ? 'pill-danger' : ($row->state === 'posted' ? 'pill-green' : 'pill-gold') }}">{{ $reversed ? 'معكوس محاسبياً' : OtherRevenueService::STATES[$row->state] }}</span>
    </h2>
    <dl class="form-grid">
        <div><dt>المؤسسة</dt><dd>{{ $institution->institution_name ?? 'المؤسسة التعليمية' }}</dd></div>
        <div><dt>الفرع</dt><dd>{{ $row->branch_name }}</dd></div>
        <div><dt>{{ $lastCorrection ? 'التصنيف عند الإصدار' : 'التصنيف' }}</dt><dd>{{ $categories[$row->category_id]->name }}</dd></div>
        @if($lastCorrection && !$reversed && $currentCategory !== (int) $row->category_id)
            <div><dt>التصنيف بعد التصحيح</dt><dd>{{ $categories[$currentCategory]->name }}</dd></div>
        @endif
        <div><dt>طريقة القبض</dt><dd>{{ OtherRevenueService::CHANNELS[$row->channel] }}</dd></div>
        <div><dt>المبلغ</dt><dd><bdi>{{ PaymentAmount::decimal((int) $row->amount_cents) }} {{ $row->currency_code }}</bdi></dd></div>
        <div><dt>تاريخ القبض</dt><dd><bdi>{{ $row->received_on }}</bdi></dd></div>
        <div><dt>المصدر / البيان</dt><dd>{{ $row->source }}</dd></div>
        <div><dt>مرجع القبض أو التحويل</dt><dd><bdi>{{ $row->reference_no }}</bdi></dd></div>
        @if($row->is_external)<div><dt>مسار الاعتماد</dt><dd>طرف خارجي</dd></div>@endif
        @if($row->document_reference)<div class="revenue-no-print"><dt>مرجع المستند المؤيد</dt><dd><bdi>{{ $row->document_reference }}</bdi></dd></div>@endif
        <div><dt>أعدّ المسودة</dt><dd>{{ $row->created_by_name }}</dd></div>
        @if($row->move_id)
            <div><dt>رقم القيد</dt><dd><bdi>{{ $row->move_name }}</bdi></dd></div>
            <div><dt>الاعتماد والترحيل</dt><dd>{{ $row->posted_by_name }}</dd></div>
            <div><dt>تاريخ الترحيل</dt><dd><bdi>{{ substr($row->posted_at, 0, 10) }}</bdi></dd></div>
            @if($row->bank_statement_id)<div class="revenue-no-print"><dt>بند كشف البنك</dt><dd><bdi>#{{ $row->bank_statement_id }}</bdi></dd></div>@endif
        @endif
        @if($row->discard_reason)<div><dt>سبب الإلغاء</dt><dd>{{ $row->discard_reason }}</dd></div>@endif
    </dl>
    @if($hasEvidence)<a href="{{ route('admin.other-revenue.evidence', ['id' => $row->id]) }}" class="btn btn-outline btn-sm revenue-no-print">تنزيل المستند المؤيد</a>@endif
</section>
@if($row->state === 'draft')
    @if(!$selected)
        <div class="card revenue-no-print">اختر {{ $row->branch_name }} من قائمة الأفرع قبل اتخاذ إجراء.</div>
    @else
        <div class="grid grid-2 revenue-no-print">
            <section class="card" aria-labelledby="revenue-approval-title">
                <h2 class="card-title" id="revenue-approval-title">مراجعة وترحيل</h2>
                @if($needsDifferentApprover)
                    <p>هذا السند لطرف خارجي. يعتمد المسودة مسؤول مالي غير الشخص الذي أعدّها.</p>
                @elseif(!$canApprove)
                    <p>المسودة بانتظار اعتماد الإدارة المالية.</p>
                @elseif(!$row->branch_active)
                    <p>لا يمكن ترحيل السند لأن الفرع غير نشط.</p>
                @elseif($row->is_external && (!$row->document_reference || !$hasEvidence))
                    <p>الترحيل متوقف: مرجع المستند المؤيد ونسخته مطلوبان لهذا السند.</p>
                @elseif($row->channel === 'bank' && !$statement)
                    <p>الترحيل متوقف: يلزم بند كشف واحد غير مستخدم في هذا الفرع، يطابق المرجع والمبلغ والتاريخ والعملة دون تعارض مع سداد طالب. راجع كشف البنك قبل المحاولة.</p>
                @else
                    @if($statement)
                        <p>بند كشف مطابق: {{ $statement->bank_name }} · <bdi>#{{ $statement->id }}</bdi>.
                            @if(mb_strlen($statement->bank_account_ref) > 4) نهاية الحساب: <bdi>{{ mb_substr($statement->bank_account_ref, -4) }}</bdi>. @endif</p>
                    @endif
                    <form method="POST" action="{{ route('admin.other-revenue.act', ['id' => $row->id, 'action' => 'post']) }}">
                        @csrf
                        @if($statement)<input type="hidden" name="statement_id" value="{{ $statement->id }}">@endif
                        <label style="display:flex;align-items:flex-start;gap:8px;margin-bottom:10px;">
                            <input type="checkbox" name="reviewed" value="1" required>
                            <span>{{ $row->is_external ? 'راجعت المستند المرفق ومرجعه، وتأكدت من القبض ومصدر الدخل وأنه لم يُرحّل من قبل.' : 'راجعت المستند أو الكشف وتأكدت من القبض ومصدر الدخل وأنه لم يُرحّل من قبل.' }}</span>
                        </label>
                        <button type="submit" class="btn">اعتماد وترحيل السند</button>
                    </form>
                @endif
            </section>
            @if($canDiscard)
                <section class="card" aria-labelledby="revenue-discard-title">
                    <h2 class="card-title" id="revenue-discard-title">إلغاء المسودة</h2>
                    <form method="POST" action="{{ route('admin.other-revenue.act', ['id' => $row->id, 'action' => 'discard']) }}">
                        @csrf
                        <div class="field" style="margin-bottom:10px;"><label for="discard-reason">سبب الإلغاء</label><input type="text" id="discard-reason" name="reason" maxlength="255" required></div>
                        <button type="submit" class="btn btn-outline">إلغاء المسودة دون قيد</button>
                    </form>
                </section>
            @endif
        </div>
    @endif
@endif
@if($reversed)
    <div class="card" style="margin-bottom:14px;">هذا السند معكوس محاسبياً، ولا يثبت ردّ أي مبلغ أو تحويله.</div>
@endif
@if($corrections->isNotEmpty())
    <section class="card finance-card revenue-no-print" style="margin-bottom:14px;" aria-labelledby="receipt-corrections-title">
        <div class="finance-head"><h2 id="receipt-corrections-title">سجل التصحيحات</h2></div>
        <table class="finance-table">
            <thead><tr><th scope="col">التاريخ</th><th scope="col">التصحيح</th><th scope="col">السبب</th><th scope="col">المعتمد</th></tr></thead>
            <tbody>
                @foreach($corrections as $item)
                    <tr><td data-label="التاريخ"><bdi>{{ $item->effective_on }}</bdi></td>
                        <td data-label="التصحيح">
                            @if($item->kind === OtherRevenueCorrectionService::RECLASS)
                                تغيير من {{ $categories[$item->from_category_id]->name }} إلى {{ $categories[$item->to_category_id]->name }}
                            @else
                                عكس قيد نقدي خاطئ: <bdi>{{ $item->move_name }}</bdi>
                            @endif
                        </td><td data-label="السبب">{{ $item->reason }}</td><td data-label="المعتمد">{{ $item->approver_name }}</td></tr>
                @endforeach
            </tbody>
        </table>
    </section>
@endif
@if($selected && $canApprove && $row->branch_active && $row->state === 'posted' && !$reversed)
    <div class="grid grid-2 revenue-no-print">
        <section class="card" aria-labelledby="reclass-title">
            <h2 class="card-title" id="reclass-title">تصحيح تصنيف الإيراد</h2>
            <p>اختر التصنيف الصحيح لمبلغ قُبض بالفعل. لا يغيّر هذا القيد أو المبلغ أو المطابقة البنكية.</p>
            @if($categories->contains(fn ($c) => $c->is_active && !$c->is_external && (int) $c->id !== $currentCategory))
                @include('admin.other-revenue-correction-form', ['kind' => OtherRevenueCorrectionService::RECLASS])
            @else
                <p>لا يوجد تصنيف عادي نشط آخر متاح للتصحيح.</p>
            @endif
        </section>
        @if($row->channel === 'cash')
            <section class="card" aria-labelledby="reversal-title">
                <h2 class="card-title" id="reversal-title">عكس قيد نقدي خاطئ</h2>
                <p>للإدخال المكرر أو غير الصحيح عندما لا يمثّل هذا السند قبضاً حقيقياً منفصلاً. يبقى الأصل محفوظاً. هذا ليس ردّ أموال.</p>
                @include('admin.other-revenue-correction-form', ['kind' => OtherRevenueCorrectionService::CASH_ERROR])
            </section>
        @else
            <div class="card">لا يمكن عكس هذا السند البنكي أو تحرير بند الكشف من هنا. راجع الإدارة المالية إذا كان المبلغ أو الإسناد البنكي غير صحيح.</div>
        @endif
    </div>
@endif
@endsection
