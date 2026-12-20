@extends('admin.layout')

@section('title', 'التقارير والمستشار الذكي')

@section('content')
<div class="page-head">
    <div>
        <h1>التقارير الشاملة ومستشار الأداء الذكي</h1>
        <p>ملخصات مالية وأكاديمية وموارد بشرية مع تحليل إداري مجهول الهوية (Zero-PII).</p>
    </div>
    @if(!empty($addons['ai_assistant']))
        <form method="POST" action="/admin/reports/ai-advisor" style="margin:0;">
            @csrf
            <button type="submit" class="btn btn-gold">توليد توصيات المستشار الذكي</button>
        </form>
    @endif
</div>

@if($canReadFinancialLedger)
    <nav class="page-jumps" aria-label="تقارير دفتر الأستاذ"><a href="{{ route('admin.financial-ledger') }}" class="btn btn-outline">التقارير المحاسبية</a></nav>
@endif

@if($advisorResult)
    @php
        $headline = $advisorResult['headline_ar'] ?? $advisorResult['summary_ar'] ?? '';
        $health = $advisorResult['health_status'] ?? null;
        $alerts = is_array($advisorResult['alerts'] ?? null) ? $advisorResult['alerts'] : [];
        $quickWins = is_array($advisorResult['quick_wins_ar'] ?? null)
            ? $advisorResult['quick_wins_ar']
            : (is_array($advisorResult['highlights'] ?? null) ? $advisorResult['highlights'] : []);
    @endphp
    <div class="card" style="margin-bottom:18px;border-right:4px solid var(--gold);background:var(--gold-soft);">
        <h2 class="card-title">
            <span>توصيات مستشار الأداء الذكي</span>
            <span style="display:flex;gap:6px;">
                @if($health)
                    <span class="pill {{ $health === 'good' ? 'pill-green' : ($health === 'critical' ? 'pill-danger' : 'pill-gold') }}">
                        {{ $health === 'good' ? 'أداء مستقر' : ($health === 'critical' ? 'يتطلب تدخل عاجل' : 'يحتاج متابعة') }}
                    </span>
                @endif
                <span class="pill pill-gold">{{ $advisorResult['source'] ?? 'ai' }}</span>
            </span>
        </h2>
        @if($headline !== '')
            <p style="margin:0 0 12px;font-weight:700;color:var(--green);">{{ $headline }}</p>
        @endif
        @if(!empty($alerts))
            <div style="display:flex;flex-direction:column;gap:8px;margin-bottom:12px;">
                @foreach($alerts as $al)
                    @php
                        $sev = $al['severity'] ?? 'medium';
                        $sevClass = $sev === 'high' ? 'pill-danger' : ($sev === 'low' ? 'pill-green' : 'pill-gold');
                    @endphp
                    <div style="padding:10px 12px;background:#fff;border:1px solid var(--border);border-radius:8px;">
                        <div style="display:flex;align-items:center;gap:8px;margin-bottom:4px;">
                            <span class="pill {{ $sevClass }}">{{ $sev }}</span>
                            <strong>{{ $al['domain'] ?? 'عام' }}</strong>
                        </div>
                        @if(!empty($al['finding_ar']))
                            <div style="font-size:13px;margin-bottom:3px;">{{ $al['finding_ar'] }}</div>
                        @endif
                        @if(!empty($al['action_ar']))
                            <div style="font-size:13px;color:var(--green);font-weight:600;">الإجراء المقترح: {{ $al['action_ar'] }}</div>
                        @endif
                    </div>
                @endforeach
            </div>
        @endif
        @if(!empty($quickWins))
            <div style="font-weight:700;font-size:13px;margin-bottom:4px;">خطوات سريعة مقترحة:</div>
            <ul style="margin:0;padding-right:20px;">
                @foreach($quickWins as $item)
                    <li style="margin-bottom:4px;">{{ is_string($item) ? $item : json_encode($item, JSON_UNESCAPED_UNICODE) }}</li>
                @endforeach
            </ul>
        @endif
        <div style="margin-top:10px;font-size:11px;color:var(--text-muted);">
            تنبيه حوكمة: التوصيات استرشادية ومبنية على مؤشرات مجمعة بدون أي بيانات شخصية للطلاب أو الموظفين.
        </div>
    </div>
@endif

@if($otherRevenueTotals !== null)
    @include('admin.other-revenue-totals', ['totals' => $otherRevenueTotals, 'showRevenueRegister' => true,
        'reportNote' => 'السندات المرحّلة وتصحيحاتها في النطاق المختار، عبر جميع التواريخ. لا تشمل رسوم الطلاب أو المسودات.'])
@endif

<div class="card" style="margin-bottom:18px;">
    <h2 id="currency-report" class="card-title">التقرير المالي حسب العملة</h2>
    <p style="font-size:13px;">الأرقام من القيود المرحّلة، ولا تُجمع عملات مختلفة. لمراجعة الأرصدة التاريخية والفجوات استخدم تقارير دفتر الأستاذ.</p>
    <div class="table-wrap">
        <table>
            <thead>
                <tr>
                    <th>العملة</th>
                    <th>عدد الفواتير</th>
                    <th>إجمالي المفوتر</th>
                    <th>المحصل من السدادات المرحّلة</th>
                    <th>الذمم حتى اليوم</th>
                    <th>نسبة التحصيل</th>
                </tr>
            </thead>
            <tbody>
                @forelse($summary['financial_by_currency'] as $fin)
                    <tr>
                        <td><span class="pill pill-gold">{{ $fin['currency_code'] }}</span></td>
                        <td>{{ $fin['invoice_count'] }}</td>
                        <td>{{ number_format($fin['billed'], 2) }}</td>
                        <td style="color:var(--green);font-weight:700;">{{ number_format($fin['collected'], 2) }}</td>
                        <td style="color:var(--danger);font-weight:700;">{{ number_format($fin['outstanding'], 2) }}</td>
                        <td>{{ $fin['collection_rate'] === null ? 'غير منطبق' : $fin['collection_rate'].'%' }}</td>
                    </tr>
                @empty
                    <tr><td colspan="6" style="text-align:center;color:var(--text-muted);">لا توجد بيانات مالية.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>

<div class="grid grid-2">
    <div class="card">
        <h2 class="card-title">الملخص الأكاديمي</h2>
        <table>
            <tbody>
                <tr><th>الطلاب النشطون</th><td>{{ $summary['academic']['active_students'] }}</td></tr>
                <tr><th>سجلات الحضور (حاضر)</th><td>{{ $summary['academic']['attendance_present'] }}</td></tr>
                <tr><th>سجلات الغياب</th><td>{{ $summary['academic']['attendance_absent'] }}</td></tr>
                <tr><th>عدد الامتحانات</th><td>{{ $summary['academic']['exams_count'] }}</td></tr>
                <tr><th>متوسط درجات الامتحانات</th><td>{{ $summary['academic']['average_score_percent'] }}%</td></tr>
            </tbody>
        </table>
    </div>

    <div class="card">
        <h2 class="card-title">ملخص الموارد البشرية</h2>
        <table>
            <tbody>
                <tr><th>الموظفون النشطون</th><td>{{ $summary['hr']['active_employees'] }}</td></tr>
                <tr><th>إجمالي الرواتب الأساسية الشهرية</th><td>{{ number_format($summary['hr']['monthly_basic_payroll'], 2) }}</td></tr>
                <tr><th>حضور الموظفين اليوم</th><td>{{ $summary['hr']['today_present'] }}</td></tr>
                <tr><th>إشعارات بنكك المعلقة</th><td>{{ $summary['pending_notices'] }}</td></tr>
            </tbody>
        </table>
    </div>
</div>
@endsection
