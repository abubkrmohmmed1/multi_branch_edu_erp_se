<style>
.invoice-lookup { display:flex; flex-wrap:wrap; align-items:end; gap:8px; }
.invoice-lookup label { display:grid; gap:4px; font-size:13px; font-weight:600; }
.invoice-lookup input[type=search] { background:var(--bg-card); border:1px solid var(--border); border-radius:9px; padding:10px 12px; font:inherit; min-width:min(100%, 220px); }
.invoice-number { white-space:nowrap; text-decoration:underline; text-underline-offset:3px; }
@media (max-width:520px) { .invoice-lookup, .invoice-lookup label:first-of-type { width:100%; } .invoice-lookup input[type=search] { width:100%; } }
</style>
<section id="invoice-register" class="card finance-card" aria-labelledby="invoice-register-title">
    <div class="finance-head">
        <div><h2 id="invoice-register-title">سجل الفواتير</h2><p>عرض الصافي والمدفوع والمتبقي لكل فاتورة.</p></div>
        <form method="GET" action="{{ route('admin.invoices.index') }}#invoice-register" class="invoice-lookup">
            @if($filters['notice_status'] !== '')
                <input type="hidden" name="notice_status" value="{{ $filters['notice_status'] }}" />
            @endif
            <label>بحث في الفواتير <input name="invoice_q" type="search" dir="auto" minlength="2" maxlength="100" value="{{ $filters['invoice_q'] }}" placeholder="رقم الفاتورة، اسم الطالب أو كوده" /></label>
            <label>الحالة <select name="invoice_status">
                <option value="">كل الحالات</option>
                @foreach(['draft'=>'مسودة','unpaid'=>'غير مدفوعة','partial'=>'مدفوعة جزئياً','paid'=>'مدفوعة بالكامل','cancel'=>'ملغاة'] as $value => $label)
                    <option value="{{ $value }}" @selected($filters['invoice_status'] === $value)>{{ $label }}</option>
                @endforeach
            </select></label>
            <button type="submit" class="btn">بحث</button>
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
                        $state = \App\Services\Accounting\InvoiceRegister::state($inv);
                    @endphp
                    <tr role="row">
                        <td role="cell" data-label="رقم الفاتورة"><div><a href="{{ route('admin.invoices.show', ['id' => $inv->id, 'invoice_q' => $filters['invoice_q'] ?: null, 'invoice_status' => $filters['invoice_status'] ?: null, 'invoice_cursor' => request('invoice_cursor')]) }}" aria-label="فتح الفاتورة {{ $inv->invoice_number }}"><bdi class="invoice-number">{{ $inv->invoice_number }}</bdi></a></div></td>
                        <td role="cell" data-label="الطالب"><div>{{ $inv->student_name }}</div></td>
                        <td role="cell" data-label="الفرع"><div>{{ $inv->branch_name }}</div></td>
                        <td role="cell" data-label="الصافي"><div>{{ number_format((float) $inv->net_amount, 2) }} {{ $inv->currency_code }}</div></td>
                        <td role="cell" data-label="المدفوع"><div>{{ number_format((float) $inv->paid_amount, 2) }} {{ $inv->currency_code }}</div></td>
                        <td role="cell" data-label="المتبقي"><div>{{ number_format($rem, 2) }} {{ $inv->currency_code }}</div></td>
                        <td role="cell" data-label="الحالة"><div>
                            <span class="pill {{ $state === 'paid' ? 'pill-green' : (in_array($state, ['partial', 'draft']) ? 'pill-gold' : 'pill-danger') }}">
                                {{ ['draft'=>'مسودة','paid'=>'مدفوعة', 'partial'=>'مدفوعة جزئياً', 'unpaid'=>'غير مدفوعة','cancel'=>'ملغاة'][$state] ?? $state }}
                            </span>
                        </div></td>
                    </tr>
                @empty
                    <tr role="row">
                        <td colspan="7" style="text-align:center;color:var(--text-muted);">لا توجد فواتير مطابقة للبحث في هذا النطاق.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @if($invoices->hasPages())
        <nav class="page-jumps" aria-label="صفحات الفواتير" style="margin:12px 0 0;">
            @if($invoices->previousPageUrl())<a class="btn btn-outline" href="{{ $invoices->previousPageUrl() }}">النتائج الأحدث</a>@endif
            @if($invoices->nextPageUrl())<a class="btn btn-outline" href="{{ $invoices->nextPageUrl() }}">النتائج الأقدم</a>@endif
        </nav>
    @endif
</section>
