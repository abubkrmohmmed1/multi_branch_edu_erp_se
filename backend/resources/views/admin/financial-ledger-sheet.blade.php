@php
    use App\Services\Accounting\FinancialLedgerReport as Ledger;
    $isIncome = $tab === 'income';
    $groups = $data[$tab];
    $nowTotal = $isIncome ? $groups['income']['amount'] - $groups['expenses']['amount'] : $groups['liabilities']['amount'] + $groups['equity']['amount'];
    $thenTotal = $isIncome ? $groups['income']['comparison'] - $groups['expenses']['comparison'] : $groups['liabilities']['comparison'] + $groups['equity']['comparison'];
@endphp
<section class="card finance-card ledger-panel" aria-labelledby="ledger-sheet-title">
    <div class="finance-head"><div><h2 id="ledger-sheet-title">{{ $tabs[$tab] }}</h2>
        <p>{{ $isIncome ? 'إيرادات ومصروفات الفترة حسب تاريخ القيد، لا حسب تاريخ السداد.' : 'الأرصدة حتى نهاية الفترة. صافي النتيجة غير المقفل يُعرض مع حقوق الملكية ولا يُضاف مرة أخرى إلى الأرباح المرحلة.' }}</p>
        @if($data['comparison'])<p>المقارنة: <bdi>{{ $filters['compare_from'] }}</bdi> إلى <bdi>{{ $filters['compare_to'] }}</bdi>.</p>@if($data['comparison_posted'] === 0) لا توجد قيود مرحّلة حتى نهاية المقارنة. @endif @endif</div>
        <span class="pill pill-gold"><bdi>{{ $filters['currency'] }}</bdi></span></div>
    <div class="table-wrap"><table class="finance-table"><thead><tr><th scope="col">الحساب</th><th scope="col">@if($isIncome)الفترة الحالية @else حتى <bdi>{{ $filters['to'] }}</bdi>@endif</th>@if($data['comparison'])<th scope="col">@if($isIncome)فترة المقارنة @else حتى <bdi>{{ $filters['compare_to'] }}</bdi>@endif</th>@endif</tr></thead><tbody>
        @foreach($groups as $group)
            <tr class="ledger-summary"><td data-label="البند"><span>{{ $group['label'] }}</span></td><td data-label="الحالي"><bdi>{{ Ledger::money($group['amount']) }}</bdi></td>@if($data['comparison'])<td data-label="المقارنة"><bdi>{{ Ledger::money($group['comparison']) }}</bdi></td>@endif</tr>
            @foreach($group['rows'] as $line)
                @continue($line['amount'] === 0 && (!$data['comparison'] || $line['comparison'] === 0))
                <tr><td data-label="الحساب"><span>@if($line['code'])<bdi>{{ $line['code'] }}</bdi> · @endif{{ $line['name'] }}</span></td><td data-label="الحالي"><bdi>{{ Ledger::money($line['amount']) }}</bdi></td>
                    @if($data['comparison'])<td data-label="المقارنة"><bdi>{{ Ledger::money($line['comparison']) }}</bdi></td>@endif</tr>
            @endforeach
        @endforeach
        <tr class="ledger-summary"><td data-label="البند">{{ $isIncome ? 'صافي نتيجة الفترة' : 'إجمالي الالتزامات وحقوق الملكية' }}</td><td data-label="الحالي"><bdi>{{ Ledger::money($nowTotal) }}</bdi></td>
            @if($data['comparison'])<td data-label="المقارنة"><bdi>{{ Ledger::money($thenTotal) }}</bdi></td>@endif</tr>
        @if(!$isIncome)
            <tr><td data-label="الرقابة">الفرق بين الأصول والالتزامات وحقوق الملكية</td><td data-label="الحالي"><bdi>{{ Ledger::money($groups['assets']['amount'] - $nowTotal) }}</bdi></td>
                @if($data['comparison'])<td data-label="المقارنة"><bdi>{{ Ledger::money($groups['assets']['comparison'] - $thenTotal) }}</bdi></td>@endif</tr>
        @endif
    </tbody></table></div>
</section>
