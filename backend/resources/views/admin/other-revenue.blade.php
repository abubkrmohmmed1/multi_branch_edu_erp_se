@extends('admin.layout')

@section('title', 'الإيرادات الأخرى')

@section('content')
@php use App\Services\Accounting\OtherRevenueCorrectionService; use App\Services\Accounting\OtherRevenueService; use App\Services\Accounting\PaymentAmount; @endphp
<style>
    .revenue-date, .revenue-upload { width:100%; min-width:0; min-height:40px; border:1px solid var(--border); border-radius:8px; padding:7px; font:inherit; color:var(--text); background:#fff; }
    @media (min-width: 700px) { .revenue-category-field, .revenue-evidence-field { grid-column:span 2; } }
    .revenue-help { color:var(--text-muted); font-size:12px; }
</style>
<div class="section-tag">المالية / الإيرادات الأخرى</div>
<div class="page-head">
    <div><h1>سجل الإيرادات الأخرى</h1><p>سندات للكافتيريا والإيجارات والدخل التشغيلي المقبوض خارج رسوم الطلاب.</p></div>
    <div class="action-row">
        @if($canManageCategories)<a href="{{ route('admin.other-revenue.categories') }}" class="btn btn-outline">إدارة التصنيفات</a>@endif
        <a href="/admin/finance" class="btn btn-outline">رجوع إلى المالية</a>
    </div>
</div>
@if($branch?->is_active && $activeCategories->isEmpty())
    <div class="card" style="margin-bottom:14px;">لا توجد تصنيفات نشطة. {{ $canManageCategories ? 'أضف تصنيفاً من إدارة التصنيفات قبل تسجيل السند.' : 'اطلب من الإدارة المالية العامة إضافة تصنيف قبل تسجيل السند.' }}</div>
@elseif($branch?->is_active)
    <section class="card" style="margin-bottom:14px;" aria-labelledby="new-revenue-title">
        <h2 class="card-title" id="new-revenue-title">تسجيل مسودة قبض <span class="pill pill-gold">{{ $branch->name }} · <bdi>{{ $branch->currency_code }}</bdi></span></h2>
        <p class="revenue-help" style="margin:0 0 12px;">لا تُحتسب المسودة في التقارير. يحتاج التحويل البنكي إلى بند كشف مطابق قبل الترحيل.</p>
        <form method="POST" action="{{ route('admin.other-revenue.create') }}" enctype="multipart/form-data">
            @csrf
            <input type="hidden" name="branch_id" value="{{ $branch->id }}">
            <input type="hidden" name="currency_code" value="{{ $branch->currency_code }}">
            <input type="hidden" name="request_key" value="{{ (int) old('branch_id') === (int) $branch->id ? old('request_key') : \Illuminate\Support\Str::uuid() }}">
            <div class="form-grid">
                <div class="field revenue-category-field"><label for="revenue-category">التصنيف</label>
                    <select id="revenue-category" name="category_id" aria-describedby="evidence-rule" required>
                        <option value="">اختر التصنيف</option>
                        @foreach($activeCategories as $category)
                            <option value="{{ $category->id }}" data-external="{{ $category->is_external ? '1' : '0' }}" @selected((int) old('category_id') === (int) $category->id)>{{ $category->name }}{{ $category->is_external ? ' (طرف خارجي)' : '' }}</option>
                        @endforeach
                    </select></div>
                <div class="field"><label for="revenue-channel">طريقة القبض</label>
                    <select id="revenue-channel" name="channel" required>
                        <option value="">اختر الطريقة</option>
                        @foreach(OtherRevenueService::CHANNELS as $key => $label)
                            <option value="{{ $key }}" @selected(old('channel') === $key)>{{ $label }}</option>
                        @endforeach
                    </select></div>
                <div class="field"><label for="revenue-date">تاريخ القبض</label>
                    <input class="revenue-date" id="revenue-date" type="date" name="received_on" max="{{ now()->toDateString() }}" value="{{ old('received_on') }}" required></div>
                <div class="field"><label for="revenue-amount">المبلغ ({{ $branch->currency_code }})</label>
                    <input id="revenue-amount" dir="ltr" type="text" inputmode="decimal" name="amount" maxlength="13" value="{{ old('amount') }}" placeholder="0.00" required></div>
                <div class="field"><label for="revenue-source">مصدر القبض / البيان</label>
                    <input id="revenue-source" type="text" name="source" maxlength="180" value="{{ old('source') }}" placeholder="مثال: مبيعات كافتيريا اليوم" required></div>
                <div class="field"><label for="revenue-reference">مرجع مستند الصندوق أو التحويل</label>
                    <input id="revenue-reference" dir="auto" type="text" name="reference_no" maxlength="64" value="{{ old('reference_no') }}" required></div>
                <div class="field"><label for="revenue-document">مرجع المستند المؤيد</label>
                    <input id="revenue-document" dir="auto" type="text" name="document_reference" maxlength="100" value="{{ old('document_reference') }}" placeholder="رقم العقد أو الفاتورة أو العطاء" aria-describedby="evidence-rule"></div>
                <div class="field revenue-evidence-field"><label for="revenue-evidence">نسخة المستند المؤيد</label>
                    <input class="revenue-upload" id="revenue-evidence" type="file" name="evidence" accept="application/pdf,image/jpeg,image/png" aria-describedby="revenue-file-help evidence-rule">
                    <span class="revenue-help" id="revenue-file-help">PDF أو JPG أو PNG حتى 2 ميغابايت.</span></div>
            </div>
            <p id="evidence-rule" class="revenue-help" role="status">مرجع المستند ونسخته إلزاميان للطرف الخارجي، ويعتمده مسؤول مالي غير مُعدّ المسودة.</p>
            <label style="display:flex;align-items:flex-start;gap:8px;margin:14px 0;"><input type="checkbox" name="operating_only" value="1" @checked(old('operating_only')) required>
                <span>هذا دخل تشغيلي مستحق وقُبض فعلاً ولم يُسجل من قبل. لا يُستخدم لبيع الأثاث أو الأصول أو الأمانات أو الدفعات المقدّمة.</span></label>
            <button type="submit" class="btn">حفظ المسودة</button>
        </form>
    </section>
    <script>
        (() => {
            const selector = document.getElementById('revenue-category');
            const rule = document.getElementById('evidence-rule');
            const sync = () => {
                const external = selector.selectedOptions[0]?.dataset.external === '1';
                document.getElementById('revenue-document').required = external;
                document.getElementById('revenue-evidence').required = external;
                if (external) {
                    rule.textContent = 'طرف خارجي: أدخل مرجع المستند وأرفق نسخة منه. يعتمد السند مسؤول مالي غير مُعدّ المسودة.';
                } else if (selector.value) {
                    rule.textContent = 'إيراد عادي: مرجع المستند المؤيد ونسخته اختياريان. مرجع القبض مطلوب.';
                } else {
                    rule.textContent = 'مرجع المستند ونسخته إلزاميان للطرف الخارجي، ويعتمده مسؤول مالي غير مُعدّ المسودة.';
                }
            };
            selector.addEventListener('change', sync);
            sync();
        })();
    </script>
@else
    <div class="card" style="margin-bottom:14px;">{{ $branch ? 'هذا الفرع غير نشط. السجل متاح للعرض فقط.' : 'اختر فرعاً من قائمة الأفرع لتسجيل مسودة أو ترحيلها.' }}</div>
@endif

@include('admin.other-revenue-totals', ['totals' => $totals])

<section class="card finance-card" aria-labelledby="revenue-register-title">
    <div class="finance-head"><div><h2 id="revenue-register-title">السندات والمسودات</h2><p>يعرض السجل الحالة الحالية للسند حسب تاريخ القبض. تظهر التصحيحات أعلاه حسب تاريخ التصحيح.</p></div></div>
    <form method="GET" action="{{ route('admin.other-revenue.index') }}" style="padding:0 18px 14px;">
        <div class="form-grid">
            <div class="field"><label for="revenue-status-filter">الحالة</label><select name="state" id="revenue-status-filter">
                <option value="">كل الحالات</option>
                @foreach(OtherRevenueService::REGISTER_STATES as $key => $label)
                    <option value="{{ $key }}" @selected(($filters['state'] ?? '') === $key)>{{ $label }}</option>
                @endforeach
            </select></div>
            <div class="field"><label for="revenue-from">من تاريخ القبض</label><input class="revenue-date" id="revenue-from" type="date" name="from_date" value="{{ $filters['from_date'] ?? '' }}"></div>
            <div class="field"><label for="revenue-to">إلى تاريخ القبض</label><input class="revenue-date" id="revenue-to" type="date" name="to_date" value="{{ $filters['to_date'] ?? '' }}"></div>
            <div class="action-row" style="align-items:end;"><button type="submit" class="btn btn-outline">تصفية</button></div>
        </div>
    </form>
    <table class="finance-table">
        <thead><tr><th scope="col">الرقم والحالة</th><th scope="col">الفرع</th><th scope="col">التصنيف والطريقة</th><th scope="col">تاريخ القبض</th><th scope="col">المبلغ</th><th scope="col">الإجراء</th></tr></thead>
        <tbody>
            @forelse($rows as $row)
                @php $correction = $latestCorrections->get($row->id); @endphp
                <tr>
                    <td data-label="الرقم والحالة"><div>
                        <span class="pill {{ $correction?->kind === OtherRevenueCorrectionService::CASH_ERROR ? 'pill-danger' : ($row->state === 'posted' ? 'pill-green' : ($row->state === 'draft' ? 'pill-gold' : '')) }}">{{ $correction?->kind === OtherRevenueCorrectionService::CASH_ERROR ? 'معكوس محاسبياً' : OtherRevenueService::STATES[$row->state] }}</span>
                        @if($row->receipt_number)<br><bdi>{{ $row->receipt_number }}</bdi>@endif
                    </div></td>
                    <td data-label="الفرع">{{ $row->branch_name }}</td>
                    <td data-label="التصنيف والطريقة">{{ $categoryNames[$correction?->to_category_id ?? $correction?->from_category_id ?? $row->category_id] }} · {{ OtherRevenueService::CHANNELS[$row->channel] }}</td>
                    <td data-label="تاريخ القبض"><bdi>{{ $row->received_on }}</bdi></td>
                    <td data-label="المبلغ" class="display-amount"><bdi>{{ PaymentAmount::decimal((int) $row->amount_cents) }} {{ $row->currency_code }}</bdi></td>
                    <td data-label="الإجراء"><a class="btn btn-outline btn-sm" href="{{ route('admin.other-revenue.show', ['id' => $row->id]) }}">عرض التفاصيل</a></td>
                </tr>
            @empty
                <tr><td colspan="6" style="padding:12px 18px;">لا توجد سجلات تطابق الفلتر.</td></tr>
            @endforelse
        </tbody>
    </table>
    @if($rows->previousPageUrl() || $rows->nextPageUrl())
        <nav class="action-row" style="padding:12px 18px;" aria-label="صفحات السجل">
            @if($rows->previousPageUrl())<a class="btn btn-outline" href="{{ $rows->previousPageUrl() }}">السابق</a>@endif
            @if($rows->nextPageUrl())<a class="btn btn-outline" href="{{ $rows->nextPageUrl() }}">التالي</a>@endif
        </nav>
    @endif
</section>
@endsection
