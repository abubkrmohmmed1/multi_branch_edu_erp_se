@extends('admin.layout')

@section('title', 'المالية ومراجعة إشعارات بنكك')

@section('content')
<div class="section-tag">لوحة الإدارة / المالية</div>
<div class="page-head">
    <div>
        <h1>المالية وبنكك</h1>
        <p>سند القبض يصدر بعد التحقق من السداد. يمكن مطابقة التحصيل المؤكد يدوياً مع كشف البنك لاحقاً.</p>
    </div>
</div>

<nav class="page-jumps" aria-label="أقسام المالية">
    <a href="#bank-notices" class="btn btn-outline">إشعارات بنكك</a>
    <a href="#invoice-register" class="btn btn-outline">سجل الفواتير</a>
    @if(!empty($navVisibility['reports']))
        <a href="/admin/reports#currency-report" class="btn btn-outline">التقرير المالي</a>
    @endif
</nav>

<section id="bank-notices" class="card finance-card" style="margin-bottom:14px;" aria-labelledby="bank-notices-title">
    <div class="finance-head">
        <div><h2 id="bank-notices-title">إشعارات تحويل بنكك</h2><p>مراجعة الإشعار والإيصال قبل الاعتماد.</p></div>
        <form method="GET" action="/admin/finance" style="display:flex;gap:8px;">
            @if($filters['invoice_status'] !== '')
                <input type="hidden" name="invoice_status" value="{{ $filters['invoice_status'] }}" />
            @endif
            <select name="notice_status" aria-label="حالة إشعار التحويل" onchange="this.form.submit()">
                <option value="">كل الإشعارات</option>
                <option value="pending" {{ $filters['notice_status'] === 'pending' ? 'selected' : '' }}>المعلقة فقط</option>
                <option value="approved" {{ $filters['notice_status'] === 'approved' ? 'selected' : '' }}>المعتمدة</option>
                <option value="rejected" {{ $filters['notice_status'] === 'rejected' ? 'selected' : '' }}>المرفوضة</option>
            </select>
        </form>
    </div>

    <div class="table-wrap">
        <table class="finance-table" role="table">
            <thead role="rowgroup">
                <tr role="row">
                    <th scope="col" role="columnheader">#</th>
                    <th scope="col" role="columnheader">الطالب / ولي الأمر</th>
                    <th scope="col" role="columnheader">الفرع والفاتورة</th>
                    <th scope="col" role="columnheader">المبلغ والبنك</th>
                    <th scope="col" role="columnheader">رقم المرجع</th>
                    <th scope="col" role="columnheader">صورة الإيصال</th>
                    <th scope="col" role="columnheader">الحالة والإجراء</th>
                </tr>
            </thead>
            <tbody role="rowgroup">
                @forelse($notices as $n)
                    <tr role="row">
                        <td role="cell" data-label="رقم الإشعار"><div>#{{ $n->id }}</div></td>
                        <td role="cell" data-label="الطالب / ولي الأمر"><div>
                            <strong>{{ $n->student_name }}</strong>
                            <div style="font-size:12px;color:var(--text-muted);">ولي الأمر: {{ $n->guardian_name }}</div>
                        </div></td>
                        <td role="cell" data-label="الفرع والفاتورة"><div>
                            <div>{{ $n->branch_name }}</div>
                            <code>{{ $n->invoice_number }}</code>
                        </div></td>
                        <td role="cell" data-label="المبلغ والبنك"><div>
                            <strong>{{ number_format((float) $n->amount, 2) }} {{ $n->currency_code }}</strong>
                            <div style="font-size:12px;color:var(--text-muted);">{{ $n->bank_name }}</div>
                        </div></td>
                        <td role="cell" data-label="رقم المرجع"><div><code>{{ $n->reference_no }}</code></div></td>
                        <td role="cell" data-label="صورة الإيصال"><div>
                            @if($n->has_receipt_image)
                                <a href="/admin/payment-notices/{{ $n->id }}/receipt" target="_blank" class="btn btn-outline btn-sm">فتح الإيصال</a>
                                <form method="POST" action="/admin/payment-notices/{{ $n->id }}/analyze-receipt" style="margin:5px 0;">
                                    @csrf
                                    <button type="submit" class="btn btn-outline btn-sm">قراءة بيانات الإيصال</button>
                                </form>
                                @if($n->receipt_reference_missing)<small>رقم العملية غير ظاهر في الصورة.</small>@endif
                                <img src="/admin/payment-notices/{{ $n->id }}/receipt" alt="إيصال {{ $n->reference_no }}" class="receipt-thumb" />
                            @else
                                <span style="font-size:12px;color:var(--text-muted);">لا توجد صورة مرفقة</span>
                            @endif
                        </div></td>
                        <td role="cell" data-label="الحالة والإجراء"><div>
                            @if($n->status === 'pending')
                                <span class="pill pill-gold state-label">قيد المراجعة</span>
                                <div style="display:flex;flex-direction:column;gap:6px;">
                                    @if($n->statement_candidate)
                                        @php
                                            $statement = $n->statement_candidate;
                                        @endphp
                                        <small>بند الكشف: {{ $statement['bank_name'] }}، حساب <bdi>{{ $statement['bank_account_ref'] }}</bdi><br>
                                            التاريخ <bdi dir="ltr">{{ $statement['transaction_date'] }}</bdi>، المبلغ <bdi dir="ltr">{{ number_format((float) $statement['amount'], 2) }} {{ $statement['currency_code'] }}</bdi></small>
                                        @if($statement['candidate_student_credit'] !== '0.00')
                                            <small>للفاتورة: <bdi dir="ltr">{{ number_format((float) $statement['candidate_applied_amount'], 2) }}</bdi><br>
                                                رصيد دائن للطالب: <bdi dir="ltr">{{ number_format((float) $statement['candidate_student_credit'], 2) }} {{ $statement['currency_code'] }}</bdi></small>
                                        @endif
                                        <small>تحقق من الحساب والمرجع والمبلغ في الكشف قبل التأكيد.</small>
                                        <form method="POST" action="/admin/payment-notices/{{ $n->id }}/approve" style="margin:0;">
                                            @csrf
                                            <input type="hidden" name="statement_id" value="{{ $statement['id'] }}">
                                            @if($statement['candidate_student_credit'] !== '0.00')
                                                <input type="hidden" name="expected_student_credit" value="{{ $statement['candidate_student_credit'] }}">
                                            @endif
                                            <button type="submit" class="btn btn-sm" style="width:100%;">تأكيد المطابقة والترحيل</button>
                                        </form>
                                    @else
                                        <small>بانتظار المراجعة: لا يوجد بند كشف مؤهل للتأكيد.</small>
                                    @endif
                                    @if($canConfirmManually && $n->manual_confirmation)
                                        <details>
                                            <summary>تأكيد التحصيل يدوياً</summary>
                                            <p><small>راجع المرجع والمبلغ والعملة والفاتورة. اختر دليل التحقق الفعلي؛ هذا الإجراء يصدر سند قبض ويرحّل السداد الآن، ولا يطابق كشف البنك.</small></p>
                                            <form method="POST" action="/admin/payment-notices/{{ $n->id }}/confirm-manually" style="display:grid;gap:6px;">
                                                @csrf
                                                <label>دليل التحقق
                                                    <select name="evidence_source" required>
                                                        <option value="">اختر الدليل</option>
                                                        @if($n->has_receipt_image)<option value="receipt_image">راجعت صورة الإيصال المرفقة</option>@endif
                                                        <option value="branch_account">تحققت من القيد في حساب الفرع</option>
                                                    </select>
                                                </label>
                                                <label>رمز حساب الفرع (مطلوب عند مراجعة الحساب)
                                                    <input type="text" name="bank_account_ref" maxlength="64" />
                                                </label>
                                                <label>سبب التأكيد
                                                    <input type="text" name="reason" minlength="5" maxlength="255" required />
                                                </label>
                                                @if($n->manual_confirmation['student_credit'] !== '0.00')
                                                    <small>للفاتورة: <bdi>{{ $n->manual_confirmation['applied_amount'] }}</bdi>، رصيد دائن للطالب: <bdi>{{ $n->manual_confirmation['student_credit'] }} {{ $n->currency_code }}</bdi></small>
                                                    <input type="hidden" name="expected_student_credit" value="{{ $n->manual_confirmation['student_credit'] }}" />
                                                @endif
                                                <button type="submit" class="btn btn-sm">تأكيد وإصدار سند القبض</button>
                                            </form>
                                        </details>
                                    @endif
                                    <form method="POST" action="/admin/payment-notices/{{ $n->id }}/reject" style="display:flex;gap:4px;margin:0;">
                                        @csrf
                                        <input type="text" name="review_notes" placeholder="سبب الرفض (اختياري)" style="width:130px;padding:4px 7px;font-size:12px;" />
                                        <button type="submit" class="btn btn-danger btn-sm">رفض</button>
                                    </form>
                                </div>
                            @elseif($n->status === 'approved')
                                @if($n->manual_payment_id)
                                    <span class="pill pill-green">{{ $n->match_confirmed ? 'تحصيل يدوي، طُوبق مع الكشف' : 'تحصيل مؤكد يدوياً، لم يطابق الكشف' }}</span>
                                    @if($canReconcile && $n->manual_link_candidate)
                                        @php
                                            $link = $n->manual_link_candidate;
                                        @endphp
                                        <small>السند <bdi>{{ $link['receipt_number'] }}</bdi>، الحساب <bdi>{{ $link['bank_account_ref'] }}</bdi>، التاريخ <bdi>{{ $link['transaction_date'] }}</bdi></small>
                                        <form method="POST" action="/admin/bank-reconciliations/{{ $link['id'] }}/link-payment">
                                            @csrf
                                            <input type="hidden" name="payment_id" value="{{ $link['payment_id'] }}" />
                                            <button type="submit" class="btn btn-sm">ربط الكشف بالسند الموجود دون ترحيل</button>
                                        </form>
                                    @endif
                                @else
                                    <span class="pill pill-green">{{ $n->match_confirmed ? 'مطابق للكشف' : 'معتمد' }}</span>
                                @endif
                            @else
                                <span class="pill pill-danger">مرفوض</span>
                                @if($n->review_notes)
                                    <div style="font-size:11px;color:var(--text-muted);margin-top:4px;">{{ $n->review_notes }}</div>
                                @endif
                            @endif
                        </div></td>
                    </tr>
                @empty
                    <tr role="row">
                        <td colspan="7" style="text-align:center;color:var(--text-muted);">{{ $bankBranchMissing ? 'اختر فرعاً من قائمة الأفرع لعرض إشعاراته ومراجعتها.' : 'لا توجد إشعارات دفع حالياً.' }}</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
</section>

<section id="invoice-register" class="card finance-card" aria-labelledby="invoice-register-title">
    <div class="finance-head">
        <div><h2 id="invoice-register-title">سجل الفواتير</h2><p>عرض الصافي والمدفوع والمتبقي لكل فاتورة.</p></div>
        <form method="GET" action="/admin/finance" style="display:flex;gap:8px;">
            @if($filters['notice_status'] !== '')
                <input type="hidden" name="notice_status" value="{{ $filters['notice_status'] }}" />
            @endif
            <select name="invoice_status" aria-label="حالة الفاتورة" onchange="this.form.submit()">
                <option value="">كل الحالات</option>
                <option value="unpaid" {{ $filters['invoice_status'] === 'unpaid' ? 'selected' : '' }}>غير مدفوعة</option>
                <option value="partial" {{ $filters['invoice_status'] === 'partial' ? 'selected' : '' }}>مدفوعة جزئياً</option>
                <option value="paid" {{ $filters['invoice_status'] === 'paid' ? 'selected' : '' }}>مدفوعة بالكامل</option>
            </select>
        </form>
    </div>
    <div class="table-wrap">
        <table class="finance-table" role="table">
            <thead role="rowgroup">
                <tr role="row">
                    <th scope="col" role="columnheader">رقم الفاتورة</th>
                    <th scope="col" role="columnheader">الطالب</th>
                    <th scope="col" role="columnheader">الفرع</th>
                    <th scope="col" role="columnheader">الصافي</th>
                    <th scope="col" role="columnheader">المدفوع</th>
                    <th scope="col" role="columnheader">المتبقي</th>
                    <th scope="col" role="columnheader">الحالة</th>
                </tr>
            </thead>
            <tbody role="rowgroup">
                @forelse($invoices as $inv)
                    @php
                        $rem = max(0, round((float) $inv->net_amount - (float) $inv->paid_amount, 2));
                    @endphp
                    <tr role="row">
                        <td role="cell" data-label="رقم الفاتورة"><div><code>{{ $inv->invoice_number }}</code></div></td>
                        <td role="cell" data-label="الطالب"><div>{{ $inv->student_name }}</div></td>
                        <td role="cell" data-label="الفرع"><div>{{ $inv->branch_name }}</div></td>
                        <td role="cell" data-label="الصافي"><div>{{ number_format((float) $inv->net_amount, 2) }} {{ $inv->currency_code }}</div></td>
                        <td role="cell" data-label="المدفوع"><div>{{ number_format((float) $inv->paid_amount, 2) }} {{ $inv->currency_code }}</div></td>
                        <td role="cell" data-label="المتبقي"><div>{{ number_format($rem, 2) }} {{ $inv->currency_code }}</div></td>
                        <td role="cell" data-label="الحالة"><div>
                            <span class="pill {{ $inv->status === 'paid' ? 'pill-green' : ($inv->status === 'partial' ? 'pill-gold' : 'pill-danger') }}">
                                {{ ['paid'=>'مدفوعة', 'partial'=>'مدفوعة جزئياً', 'unpaid'=>'غير مدفوعة'][$inv->status] ?? $inv->status }}
                            </span>
                        </div></td>
                    </tr>
                @empty
                    <tr role="row">
                        <td colspan="7" style="text-align:center;color:var(--text-muted);">لا توجد فواتير مسجلة.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
</section>
@endsection
