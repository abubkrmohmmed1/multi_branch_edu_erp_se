@extends('admin.layout')

@section('title', 'نظرة عامة')

@section('content')
<div class="section-tag">لوحة الإدارة / نظرة عامة</div>
<div class="page-head">
    <div>
        <h1>{{ $roleMeta['title'] ?? 'النظرة العامة ومؤشرات الأداء' }}</h1>
        <p>{{ $roleMeta['subtitle'] ?? 'ملخص فوري لحالة العمل حسب صلاحيات حسابك.' }}</p>
    </div>

</div>

<h2 class="section-heading">مؤشرات العمل</h2>
<div class="grid grid-4" style="margin-bottom:18px;">
    @if(!empty($navVisibility['branches']) && in_array('branches.view', $permissions ?? [], true))
        <div class="card kpi-accent">
            <div class="kpi-label">الأفرع النشطة</div>
            <div class="kpi-value">{{ $branchesCount }}</div>
            <div class="kpi-sub"><a href="/admin/branches">إدارة الأفرع والقبول</a></div>
        </div>
    @endif
    @if(in_array('students.view', $permissions ?? [], true) || in_array('students.admit', $permissions ?? [], true))
        <div class="card kpi-accent">
            <div class="kpi-label">الطلاب النشطون</div>
            <div class="kpi-value">{{ $activeStudentsCount }}</div>
            <div class="kpi-sub"><a href="/admin/branches">سجل الطلاب وبوابات الدخول</a></div>
        </div>
    @endif
    @if(!empty($navVisibility['finance']))
        <div class="card kpi-accent">
            <div class="kpi-label">إشعارات بنكك المعلقة</div>
            <div class="kpi-value">{{ $pendingNoticesCount }}</div>
            <div class="kpi-sub"><a href="/admin/finance">مراجعة الإيصالات والاعتماد</a></div>
        </div>
    @endif
    @if(!empty($navVisibility['hr']))
        <div class="card kpi-accent">
            <div class="kpi-label">الموظفون النشطون</div>
            <div class="kpi-value">{{ $employeesCount }}</div>
            <div class="kpi-sub"><a href="/admin/hr">شؤون الموظفين والباركود</a></div>
        </div>
    @endif
</div>

@if(!empty($navVisibility['finance']) || !empty($navVisibility['courses']) || !empty($navVisibility['hr']) || !empty($navVisibility['reports']) || !empty($navVisibility['academic_learning']))
<section class="card overview-shortcuts" aria-label="اختصارات العمل">
    <h2 class="card-title">اختصارات العمل</h2>
    <div class="action-row">
        @if(!empty($navVisibility['finance']))
            <a href="/admin/finance" class="btn">مراجعة إشعارات بنكك ({{ $pendingNoticesCount }})</a>
        @endif
        @if(!empty($navVisibility['courses']))
            <a href="/admin/courses" class="btn btn-outline">المقررات والمحتوى التفاعلي</a>
        @endif
        @if(!empty($navVisibility['academic_learning']))
            <a href="{{ route('admin.academic-learning.log', ['branch' => $selectedBranchId]) }}" class="btn btn-outline">فتح سجل نشر الدروس والواجبات</a>
        @endif
        @if(!empty($navVisibility['hr']))
            <a href="/admin/hr" class="btn btn-outline">الموارد البشرية والباركود</a>
        @endif
        @if(!empty($navVisibility['reports']))
            <a href="/admin/reports" class="btn btn-outline">التقارير والمستشار الذكي</a>
        @endif
    </div>
</section>
@endif

<div class="grid grid-2" style="margin-bottom:18px;">
    @if(!empty($navVisibility['finance']))
        <div class="card">
            <h2 class="card-title">
                <span>ملخص الفواتير والتحصيل حسب العملة</span>
                <a href="/admin/finance" class="btn btn-outline btn-sm">التفاصيل المالية</a>
            </h2>
            <div class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th>العملة</th>
                            <th>إجمالي المفوتر</th>
                            <th>المحصل</th>
                            <th>المتبقي</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($currencyTotals as $row)
                            <tr>
                                <td><span class="pill pill-gold">{{ $row->currency_code }}</span></td>
                                <td>{{ number_format($row->billed, 2) }}</td>
                                <td style="color:var(--green);font-weight:700;">{{ number_format($row->collected, 2) }}</td>
                                <td style="color:var(--danger);font-weight:700;">{{ number_format($row->outstanding, 2) }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="4" style="text-align:center;color:var(--text-muted);">لا توجد فواتير مسجلة في هذا النطاق.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    @endif

    @if(!empty($addons['ai_assistant']) && (in_array('ai.use', $permissions ?? [], true) || in_array('setup.manage', $permissions ?? [], true)))
        <div class="card">
            <h2 class="card-title">
                <span>استهلاك الذكاء الاصطناعي الشهري ({{ $aiUsage['month'] }})</span>
                <span class="pill pill-green">مفعل</span>
            </h2>
            <div class="grid grid-2" style="gap:12px;">
                <div style="padding:12px;background:var(--bg-cream);border-radius:10px;border:1px solid var(--border);">
                    <div class="kpi-label">الطلبات الشهرية</div>
                    <div style="font-size:20px;font-weight:700;color:var(--green);">
                        {{ $aiUsage['requests_used'] }} / {{ $aiUsage['requests_limit'] }}
                    </div>
                </div>
                <div style="padding:12px;background:var(--bg-cream);border-radius:10px;border:1px solid var(--border);">
                    <div class="kpi-label">الرموز (Tokens)</div>
                    <div style="font-size:20px;font-weight:700;color:var(--green);">
                        {{ number_format($aiUsage['tokens_used']) }} / {{ number_format($aiUsage['tokens_limit']) }}
                    </div>
                </div>
            </div>
            <div style="margin-top:14px;display:flex;gap:8px;flex-wrap:wrap;">
                @if(!empty($navVisibility['courses']))
                    <a href="/admin/courses" class="btn btn-outline btn-sm">المقررات والمرئيات</a>
                @endif
                @if(!empty($navVisibility['institution']))
                    <a href="/admin/institution" class="btn btn-outline btn-sm">إعدادات المؤسسة والأدوار</a>
                @endif
            </div>
        </div>
    @endif
</div>

@if(!empty($navVisibility['audit_logs']))
<div class="card">
    <h2 class="card-title">
        <span>أحدث سجلات التدقيق (Audit Log)</span>
        <a href="/admin/audit-logs" class="btn btn-outline btn-sm">عرض السجل الكامل</a>
    </h2>
    <div class="table-wrap">
        <table>
            <thead>
                <tr>
                    <th>العملية</th>
                    <th>الكيان</th>
                    <th>المعرف</th>
                    <th>التاريخ</th>
                </tr>
            </thead>
            <tbody>
                @forelse($recentAuditLogs as $log)
                    <tr>
                        <td><span class="pill">{{ $log->action }}</span></td>
                        <td>{{ $log->entity_type }}</td>
                        <td>#{{ $log->entity_id }}</td>
                        <td>{{ $log->created_at }}</td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="4" style="text-align:center;color:var(--text-muted);">لا توجد سجلات تدقيق حديثة.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
@endif
@endsection
