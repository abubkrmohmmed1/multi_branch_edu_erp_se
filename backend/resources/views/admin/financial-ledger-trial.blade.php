@php use App\Services\Accounting\FinancialLedgerReport as Ledger; @endphp
<section class="card finance-card ledger-panel" aria-labelledby="trial-ledger-title">
    <div class="finance-head"><div><h2 id="trial-ledger-title">ميزان المراجعة</h2><p>الرصيد الافتتاحي قبل الفترة، الحركة خلالها، والرصيد الختامي حتى نهايتها. <bdi>{{ $filters['currency'] }}</bdi></p></div><span class="pill pill-green">المدين يساوي الدائن</span></div>
    <div class="table-wrap"><table class="finance-table"><thead><tr><th scope="col">الحساب</th><th scope="col">افتتاحي مدين</th><th scope="col">افتتاحي دائن</th><th scope="col">حركة مدين</th><th scope="col">حركة دائن</th><th scope="col">ختامي مدين</th><th scope="col">ختامي دائن</th></tr></thead>
    <tbody>
        @forelse($data['accounts'] as $a)
        <tr><td data-label="الحساب"><div><bdi>{{ $a['code'] }}</bdi> · {{ $a['name'] }}<br><a class="ledger-no-print" href="{{ route('admin.financial-ledger', array_replace($query, ['view' => 'statement', 'account_id' => $a['id']])) }}">كشف الحساب</a></div></td>
            <td data-label="افتتاحي مدين"><bdi>{{ Ledger::money(max(0, $a['opening'])) }}</bdi></td><td data-label="افتتاحي دائن"><bdi>{{ Ledger::money(max(0, -$a['opening'])) }}</bdi></td>
            <td data-label="حركة مدين"><bdi>{{ Ledger::money($a['movement_debit']) }}</bdi></td><td data-label="حركة دائن"><bdi>{{ Ledger::money($a['movement_credit']) }}</bdi></td>
            <td data-label="ختامي مدين"><bdi>{{ Ledger::money(max(0, $a['closing'])) }}</bdi></td><td data-label="ختامي دائن"><bdi>{{ Ledger::money(max(0, -$a['closing'])) }}</bdi></td></tr>
        @empty <tr><td colspan="7">لا توجد أرصدة حسابات لهذا النطاق.</td></tr> @endforelse
        <tr class="ledger-summary"><td data-label="الحساب">الإجمالي</td>
            @foreach(array_combine(['افتتاحي مدين','افتتاحي دائن','حركة مدين','حركة دائن','ختامي مدين','ختامي دائن'], array_values($data['trial'])) as $label => $amount)
                <td data-label="{{ $label }}"><bdi>{{ Ledger::money($amount) }}</bdi></td>
            @endforeach
        </tr>
    </tbody></table></div>
</section>
