@php use App\Services\Accounting\FinancialLedgerReport as Ledger; @endphp
<section class="grid grid-3 ledger-panel" aria-label="ملخص كشف الحساب">
    <div class="card"><div class="kpi-label">الحساب</div><strong><bdi>{{ $account->code }}</bdi> · {{ $account->name }}</strong></div>
    <div class="card"><div class="kpi-label">الرصيد الافتتاحي</div><div class="kpi-value"><bdi>{{ Ledger::money($data['opening']) }}</bdi></div></div>
    <div class="card"><div class="kpi-label">الرصيد الختامي</div><div class="kpi-value"><bdi>{{ Ledger::money($data['closing']) }}</bdi></div></div>
</section>
<section class="card finance-card ledger-panel" aria-labelledby="account-ledger-title">
    <div class="finance-head"><div><h2 id="account-ledger-title">كشف الحساب</h2><p><bdi>{{ $filters['currency'] }}</bdi> · الرصيد الموجب مدين والسالب دائن. عرض {{ count($data['statement']) }} من {{ $data['statement_count'] }} سطر.</p></div></div>
    @if($data['statement_count'] > count($data['statement']))
        <p class="ledger-note" style="padding-inline:18px;">الطباعة تعرض صفحة الكشف الحالية. {{ $exportReady ? 'لتنزيل كل الأسطر استخدم Excel.' : 'ضيّق الفترة لتنزيل كشف Excel (الحد 5,000 سطر).' }}</p>
    @endif
    <div class="table-wrap"><table class="finance-table"><thead><tr><th scope="col">تاريخ القيد</th><th scope="col">القيد والمرجع</th><th scope="col">البيان</th><th scope="col">مدين</th><th scope="col">دائن</th><th scope="col">الرصيد</th></tr></thead><tbody>
        @forelse($data['statement'] as $line)
        <tr><td data-label="التاريخ"><bdi>{{ $line['date'] }}</bdi></td>
            <td data-label="القيد والمرجع"><div><bdi>{{ $line['move'] }}</bdi>@if($line['reference'])<br><bdi>{{ $line['reference'] }}</bdi>@endif
                @if(isset($sourceLinks[$line['move_id']]))<br><a href="{{ $sourceLinks[$line['move_id']] }}" class="ledger-no-print">عرض المصدر</a>@endif</div></td>
            <td data-label="البيان">{{ $line['description'] }}</td><td data-label="مدين"><bdi>{{ Ledger::money($line['debit']) }}</bdi></td><td data-label="دائن"><bdi>{{ Ledger::money($line['credit']) }}</bdi></td>
            <td data-label="الرصيد"><strong><bdi>{{ Ledger::money($line['running']) }}</bdi></strong></td></tr>
        @empty <tr><td colspan="6">لا توجد حركات للحساب في هذه الصفحة أو الفترة.</td></tr> @endforelse
    </tbody></table></div>
    <nav class="action-row ledger-no-print" style="padding:10px 18px;" aria-label="صفحات كشف الحساب">
        @if($filters['line_page'] > 1)<a class="btn btn-outline" href="{{ route('admin.financial-ledger', $query + ['view' => $tab, 'line_page' => $filters['line_page'] - 1]) }}">السابق</a>@endif
        @if($filters['line_page'] * Ledger::PAGE_SIZE < $data['statement_count'])<a class="btn btn-outline" href="{{ route('admin.financial-ledger', $query + ['view' => $tab, 'line_page' => $filters['line_page'] + 1]) }}">التالي</a>@endif
    </nav>
</section>
