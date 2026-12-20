@extends('admin.layout')
@section('title', $tabs[$tab])
@section('content')
<style>
    .ledger-panel { margin-bottom:14px; }
    .ledger-note { color:var(--text-muted); font-size:13px; margin:0 0 10px; }
    .ledger-fields input[type=date] { width:100%; min-width:0; padding:8px; border:1px solid var(--border); border-radius:8px; min-height:40px; font:inherit; color:var(--text); background:#fff; }
    .ledger-summary { font-weight:700; }
    .ledger-active { outline:2px solid var(--green); outline-offset:2px; }
    .ledger-print-context { display:none; }
    @media print {
        body,.shell,.content { background:#fff!important; }
        .sidebar,.topbar,.alert,.ledger-no-print,.section-tag { display:none!important; }
        .ledger-print-context { display:block; }
        .content { padding:0!important; max-width:none; }
        .card { box-shadow:none!important; }
        .table-wrap { overflow:visible!important; }
        .finance-card { overflow:visible; }
        .finance-table { display:table; width:100%; }
        .finance-table thead { display:table-header-group; position:static; height:auto; overflow:visible; clip-path:none; }
        .finance-table tbody { display:table-row-group; }
        .finance-table tr { display:table-row; }
        .finance-table td,.finance-table td:last-child { display:table-cell; }
        .finance-table td::before { display:none!important; }
        tr { break-inside:avoid; }
    }
</style>
<div class="section-tag">التقارير / دفتر الأستاذ</div>
<div class="page-head"><div><h1>التقارير المحاسبية</h1><p>دفتر الأستاذ للقيود المرحّلة، بعملة واحدة وفرع واحد في كل تقرير.</p></div><a href="/admin/reports" class="btn btn-outline ledger-no-print">عودة إلى التقارير العامة</a></div>
@if(!$branch)
    <div class="card"><h2 class="card-title">اختر فرعاً أولاً</h2><p class="ledger-note">استخدم قائمة الأفرع أعلى الصفحة. لا يعرض التقرير إجماليات مدمجة بين الأفرع أو العملات.</p></div>
@else
    @php
        $query = array_filter($filters, fn ($value, $key) => !in_array($key, ['view', 'line_page', 'export'], true), ARRAY_FILTER_USE_BOTH);
        $sheet = in_array($tab, ['income','position'], true);
    @endphp
    <nav class="page-jumps ledger-no-print" aria-label="التقارير المحاسبية">
        @foreach($tabs as $key => $label)
            <a href="{{ route('admin.financial-ledger', array_replace($query, ['view' => $key])) }}" class="btn {{ $tab === $key ? 'ledger-active' : 'btn-outline' }}" @if($tab === $key) aria-current="page" @endif>{{ $label }}</a>
        @endforeach
    </nav>
    <section class="card ledger-panel ledger-no-print" aria-labelledby="ledger-filter-title">
        <h2 class="card-title" id="ledger-filter-title">نطاق التقرير <span class="pill pill-gold">{{ $branch->name }}</span></h2>
        <form method="GET" action="{{ route('admin.financial-ledger') }}">
            <input type="hidden" name="view" value="{{ $tab }}">
            <input type="hidden" name="branch_id" value="{{ $branch->id }}">
            <div class="form-grid ledger-fields">
                <div class="field"><label for="ledger-currency">العملة</label><select id="ledger-currency" name="currency" required>@foreach($currencies as $code)<option value="{{ $code }}" @selected($filters['currency'] === $code)>{{ $code }}</option>@endforeach</select></div>
                <div class="field"><label for="ledger-from">من تاريخ</label><input id="ledger-from" type="date" name="from" value="{{ $filters['from'] }}" required></div>
                <div class="field"><label for="ledger-to">إلى تاريخ</label><input id="ledger-to" type="date" name="to" value="{{ $filters['to'] }}" required></div>
                @if($tab === 'statement')<div class="field"><label for="ledger-account">الحساب</label><select id="ledger-account" name="account_id" required><option value="">اختر الحساب</option>
                    @foreach($accounts as $a)<option value="{{ $a->id }}" @selected((int) ($filters['account_id'] ?? 0) === (int) $a->id)>{{ $a->code }} · {{ $a->name }}</option>@endforeach
                </select></div>@endif
                @if($sheet)
                    <div class="field"><label for="ledger-compare-from">المقارنة من (اختياري)</label><input id="ledger-compare-from" type="date" name="compare_from" value="{{ $filters['compare_from'] ?? '' }}"></div>
                    <div class="field"><label for="ledger-compare-to">المقارنة إلى (اختياري)</label><input id="ledger-compare-to" type="date" name="compare_to" value="{{ $filters['compare_to'] ?? '' }}"></div>
                @endif
            </div>
            <div class="action-row" style="margin-top:10px;">
                <button type="submit" class="btn">عرض التقرير</button>
                @if($exportReady)
                    <a href="{{ route('admin.financial-ledger', $query + ['view' => $tab, 'export' => 'xlsx']) }}" class="btn btn-outline">تنزيل Excel</a>
                @endif
                @if($printReady)<button type="button" class="btn btn-outline" onclick="window.print()">طباعة / حفظ PDF</button>@endif
            </div>
        </form>
    </section>
    <div class="ledger-print-context"><p>{{ $branch->name }} · <bdi>{{ $filters['currency'] }}</bdi> · <bdi>{{ $filters['from'] }}</bdi> إلى <bdi>{{ $filters['to'] }}</bdi></p></div>
    @if(!$data['valid'])
        <section class="card ledger-panel" aria-labelledby="ledger-integrity">
            <h2 class="card-title" id="ledger-integrity">تعذر إصدار التقرير لهذا النطاق</h2>
            <p>عُثر على بيانات تحتاج مراجعة في دفتر الأستاذ. لا تُعرض المجاميع ولا يمكن تصديرها حتى تُراجع القيود.</p>
            <ul>
                @if($data['integrity']['invalid_moves'])<li>قيود غير متوازنة أو غير مكتملة: {{ $data['integrity']['invalid_moves'] }} @if($data['sample_moves'])(مثل <bdi>{{ implode('، ', $data['sample_moves']) }}</bdi>)@endif</li>@endif
                @if($data['integrity']['orphan_lines'])<li>أسطر بلا قيد: {{ $data['integrity']['orphan_lines'] }}</li>@endif
                @if($data['integrity']['invalid_currency'])<li>رموز عملة غير صالحة في القيود: {{ $data['integrity']['invalid_currency'] }}</li>@endif
                @if($data['integrity']['invalid_date'])<li>تواريخ قيد غير صالحة: {{ $data['integrity']['invalid_date'] }}</li>@endif
            </ul>
        </section>
    @elseif($data['seen_posted'] === 0 && array_sum($data['coverage']) === 0)
        <div class="card ledger-panel">لا توجد قيود مرحّلة في هذه العملة حتى تاريخ نهاية التقرير.</div>
    @else
        @if(array_sum($data['coverage']) > 0 || $data['unknown'] !== [])
            <section class="card ledger-panel" aria-labelledby="ledger-review-title">
                <h2 class="card-title" id="ledger-review-title">تنبيهات تحتاج مراجعة</h2>
                <p class="ledger-note">يمكن مراجعة دفتر الأستاذ للقيود الصحيحة الموجودة، لكن لا تُعرض قائمة الدخل والمركز المالي قبل معالجة هذه الفجوات.</p>
                <ul>
                    @foreach($data['coverage'] as $key => $count) @if($count > 0)<li>{{ $diagnostics[$key] }}: {{ $count }}</li>@endif @endforeach
                    @if($data['unknown'] !== [])<li>حسابات لا يغطيها تصنيف القوائم: <bdi>{{ implode('، ', $data['unknown']) }}</bdi></li>@endif
                </ul>
            </section>
        @endif
        @if($tab === 'trial')
            @include('admin.financial-ledger-trial')
        @elseif($tab === 'statement')
            @if($account) @include('admin.financial-ledger-statement') @else <section class="card ledger-panel">اختر الحساب لعرض كشفه.</section> @endif
        @elseif($tab === 'income' && $data['income_needs_review'] > 0 && $data['statements_available'])
            <section class="card ledger-panel"><h2 class="card-title">قائمة الدخل تحتاج مراجعة</h2><p>توجد قيود تربط الإيرادات أو المصروفات بحقوق الملكية في الفترة الحالية أو فترة المقارنة، دون تصنيف يميّز الإقفال عن الحركات الأخرى. لا تُعرض قائمة الدخل حتى تُراجع هذه القيود.</p></section>
        @elseif($sheetReady)
            @include('admin.financial-ledger-sheet')
        @endif
    @endif
    <div class="card ledger-panel"><p class="ledger-note" style="margin:0;">تقرير تشغيلي من القيود الموجودة، وليس قوائم نظامية أو مراجعة لأرصدة الافتتاح. لا يتضمن تحويل عملات أو إقفالاً تلقائياً أو تعديلات على القيود.</p></div>
@endif
@endsection
