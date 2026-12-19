@extends('admin.layout')

@section('title', 'المالية ومراجعة إشعارات بنكك')

@section('content')
<div class="page-head">
    <div>
        <h1>المالية ومراجعة إيصالات بنكك</h1>
        <p>مراجعة إشعارات التحويل وكشوف البنك. لا يصدر سند القبض قبل تأكيد المطابقة.</p>
    </div>
</div>

<div class="card" style="margin-bottom:18px;">
    <h2 class="card-title">
        <span>طابور إشعارات التحويل (بنكك)</span>
        <form method="GET" action="/admin/finance" style="display:flex;gap:8px;">
            <select name="notice_status" onchange="this.form.submit()">
                <option value="">كل الإشعارات</option>
                <option value="pending" {{ $filters['notice_status'] === 'pending' ? 'selected' : '' }}>المعلقة فقط</option>
                <option value="approved" {{ $filters['notice_status'] === 'approved' ? 'selected' : '' }}>المعتمدة</option>
                <option value="rejected" {{ $filters['notice_status'] === 'rejected' ? 'selected' : '' }}>المرفوضة</option>
            </select>
        </form>
    </h2>

    <div class="table-wrap">
        <table>
            <thead>
                <tr>
                    <th>#</th>
                    <th>الطالب / ولي الأمر</th>
                    <th>الفرع والفاتورة</th>
                    <th>المبلغ والبنك</th>
                    <th>رقم المرجع</th>
                    <th>صورة الإيصال</th>
                    <th>الحالة والإجراء</th>
                </tr>
            </thead>
            <tbody>
                @forelse($notices as $n)
                    <tr>
                        <td>#{{ $n->id }}</td>
                        <td>
                            <strong>{{ $n->student_name }}</strong>
                            <div style="font-size:12px;color:var(--text-muted);">ولي الأمر: {{ $n->guardian_name }}</div>
                        </td>
                        <td>
                            <div>{{ $n->branch_name }}</div>
                            <code>{{ $n->invoice_number }}</code>
                        </td>
                        <td>
                            <strong>{{ number_format((float) $n->amount, 2) }} {{ $n->currency_code }}</strong>
                            <div style="font-size:12px;color:var(--text-muted);">{{ $n->bank_name }}</div>
                        </td>
                        <td><code>{{ $n->reference_no }}</code></td>
                        <td>
                            @if($n->has_receipt_image)
                                <a href="/admin/payment-notices/{{ $n->id }}/receipt" target="_blank" class="btn btn-outline btn-sm">فتح الإيصال</a>
                                <img src="/admin/payment-notices/{{ $n->id }}/receipt" alt="إيصال {{ $n->reference_no }}" class="receipt-thumb" />
                            @else
                                <span style="font-size:12px;color:var(--text-muted);">لا توجد صورة مرفقة</span>
                            @endif
                        </td>
                        <td>
                            @if($n->status === 'pending')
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
                                    <form method="POST" action="/admin/payment-notices/{{ $n->id }}/reject" style="display:flex;gap:4px;margin:0;">
                                        @csrf
                                        <input type="text" name="review_notes" placeholder="سبب الرفض (اختياري)" style="width:130px;padding:4px 7px;font-size:12px;" />
                                        <button type="submit" class="btn btn-danger btn-sm">رفض</button>
                                    </form>
                                </div>
                            @elseif($n->status === 'approved')
                                <span class="pill pill-green">معتمد</span>
                            @else
                                <span class="pill pill-danger">مرفوض</span>
                                @if($n->review_notes)
                                    <div style="font-size:11px;color:var(--text-muted);margin-top:4px;">{{ $n->review_notes }}</div>
                                @endif
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="7" style="text-align:center;color:var(--text-muted);">لا توجد إشعارات دفع حالياً.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>

<div class="card">
    <h2 class="card-title">
        <span>سجل الفواتير</span>
        <form method="GET" action="/admin/finance" style="display:flex;gap:8px;">
            <select name="invoice_status" onchange="this.form.submit()">
                <option value="">كل الحالات</option>
                <option value="unpaid" {{ $filters['invoice_status'] === 'unpaid' ? 'selected' : '' }}>غير مدفوعة</option>
                <option value="partial" {{ $filters['invoice_status'] === 'partial' ? 'selected' : '' }}>مدفوعة جزئياً</option>
                <option value="paid" {{ $filters['invoice_status'] === 'paid' ? 'selected' : '' }}>مدفوعة بالكامل</option>
            </select>
        </form>
    </h2>
    <div class="table-wrap">
        <table>
            <thead>
                <tr>
                    <th>رقم الفاتورة</th>
                    <th>الطالب</th>
                    <th>الفرع</th>
                    <th>الصافي</th>
                    <th>المدفوع</th>
                    <th>المتبقي</th>
                    <th>الحالة</th>
                </tr>
            </thead>
            <tbody>
                @forelse($invoices as $inv)
                    @php
                        $rem = max(0, round((float) $inv->net_amount - (float) $inv->paid_amount, 2));
                    @endphp
                    <tr>
                        <td><code>{{ $inv->invoice_number }}</code></td>
                        <td>{{ $inv->student_name }}</td>
                        <td>{{ $inv->branch_name }}</td>
                        <td>{{ number_format((float) $inv->net_amount, 2) }} {{ $inv->currency_code }}</td>
                        <td>{{ number_format((float) $inv->paid_amount, 2) }} {{ $inv->currency_code }}</td>
                        <td>{{ number_format($rem, 2) }} {{ $inv->currency_code }}</td>
                        <td>
                            <span class="pill {{ $inv->status === 'paid' ? 'pill-green' : ($inv->status === 'partial' ? 'pill-gold' : 'pill-danger') }}">
                                {{ $inv->status }}
                            </span>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="7" style="text-align:center;color:var(--text-muted);">لا توجد فواتير مسجلة.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
@endsection
