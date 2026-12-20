@php
    use App\Services\Accounting\PaymentAmount;
    $money = fn ($amount) => ((int) $amount < 0 ? '-' : '').PaymentAmount::decimal(abs((int) $amount));
@endphp
<section id="other-revenue-report" class="card finance-card" style="margin-bottom:14px;" aria-labelledby="other-revenue-report-title">
    <div class="finance-head">
        <div><h2 id="other-revenue-report-title">الإيرادات الأخرى المرحّلة</h2>
            <p>{{ $reportNote ?? 'السندات حسب تاريخ القبض، والتصحيحات حسب تاريخها. لا تشمل رسوم الطلاب أو المسودات.' }}</p></div>
        @if(!empty($showRevenueRegister))
            <a href="{{ route('admin.other-revenue.index') }}" class="btn btn-outline btn-sm">فتح سجل السندات</a>
        @endif
    </div>
    <table class="finance-table">
        <thead><tr><th scope="col">التصنيف</th><th scope="col">العملة</th><th scope="col">السندات</th><th scope="col">المبلغ الأصلي</th><th scope="col">التصحيح</th><th scope="col">الصافي</th></tr></thead>
        <tbody>
            @forelse($totals as $total)
                <tr>
                    <td data-label="التصنيف">{{ $total->category_name }}</td>
                    <td data-label="العملة"><bdi>{{ $total->currency_code }}</bdi></td>
                    <td data-label="السندات">{{ $total->receipt_count }}</td>
                    <td data-label="المبلغ الأصلي"><bdi>{{ $money($total->gross_cents) }}</bdi></td>
                    <td data-label="التصحيح"><bdi>{{ $money($total->adjustment_cents) }}</bdi></td>
                    <td data-label="الصافي"><strong><bdi>{{ $money($total->amount_cents) }}</bdi></strong></td>
                </tr>
            @empty
                <tr><td colspan="6" style="padding:12px 18px;">لا توجد سندات إيراد مرحّلة في هذا النطاق.</td></tr>
            @endforelse
        </tbody>
    </table>
</section>
