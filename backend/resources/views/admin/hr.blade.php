@extends('admin.layout')

@section('title', 'الموارد البشرية والحضور بالباركود')

@section('content')
<div class="page-head">
    <div>
        <h1>الموارد البشرية وسجل الحضور بالباركود</h1>
        <p>متابعة ملفات الموظفين وسجل الحضور اليومي ({{ $attendanceSummary['today_date'] }}).</p>
    </div>
</div>

<div class="grid grid-4" style="margin-bottom:18px;">
    <div class="card kpi-accent">
        <div class="kpi-label">إجمالي سجلات اليوم</div>
        <div class="kpi-value">{{ $attendanceSummary['total_logs'] }}</div>
    </div>
    <div class="card kpi-accent">
        <div class="kpi-label">حاضر</div>
        <div class="kpi-value">{{ $attendanceSummary['present'] }}</div>
    </div>
    <div class="card kpi-accent">
        <div class="kpi-label">متأخر</div>
        <div class="kpi-value">{{ $attendanceSummary['late'] }}</div>
    </div>
    <div class="card kpi-accent">
        <div class="kpi-label">مسح بالباركود</div>
        <div class="kpi-value">{{ $attendanceSummary['barcode_scans'] }}</div>
    </div>
</div>

<div class="card" style="margin-bottom:18px;">
    <h2 class="card-title">سجل حضور الموظفين اليوم ({{ $attendanceSummary['today_date'] }})</h2>
    <div class="table-wrap">
        <table>
            <thead>
                <tr>
                    <th>الكود</th>
                    <th>اسم الموظف</th>
                    <th>الفرع</th>
                    <th>الطريقة</th>
                    <th>وقت الدخول</th>
                    <th>وقت الخروج</th>
                    <th>الحالة</th>
                </tr>
            </thead>
            <tbody>
                @forelse($todayAttendances as $att)
                    <tr>
                        <td><code>{{ $att->employee_code }}</code></td>
                        <td><strong>{{ $att->employee_name }}</strong></td>
                        <td>{{ $att->branch_name }}</td>
                        <td>
                            <span class="pill {{ $att->method === 'barcode' ? 'pill-gold' : '' }}">
                                {{ $att->method === 'barcode' ? 'باركود' : 'يدوي' }}
                            </span>
                        </td>
                        <td>{{ $att->check_in_at ?? '—' }}</td>
                        <td>{{ $att->check_out_at ?? '—' }}</td>
                        <td><span class="pill pill-green">{{ $att->status }}</span></td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="7" style="text-align:center;color:var(--text-muted);">لا توجد سجلات حضور مسجلة لليوم حتى الآن.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>

<div class="card">
    <h2 class="card-title">قائمة الموظفين ({{ $employees->count() }})</h2>
    <div class="table-wrap">
        <table>
            <thead>
                <tr>
                    <th>كود الموظف</th>
                    <th>الاسم</th>
                    <th>المسمى الوظيفي</th>
                    <th>الفرع</th>
                    <th>العقد</th>
                    <th>الراتب الأساسي</th>
                    <th>الحالة</th>
                </tr>
            </thead>
            <tbody>
                @forelse($employees as $emp)
                    <tr>
                        <td><code>{{ $emp->employee_code }}</code></td>
                        <td>
                            <strong>{{ $emp->full_name }}</strong>
                            @if(!empty($emp->email))
                                <div style="font-size:11px;color:var(--text-muted);">{{ $emp->email }}</div>
                            @endif
                        </td>
                        <td>{{ $emp->job_title }}</td>
                        <td>{{ $emp->branch_name }}</td>
                        <td>{{ $emp->contract_type }}</td>
                        <td>{{ number_format((float) $emp->basic_salary, 2) }} {{ $emp->currency_code }}</td>
                        <td><span class="pill {{ $emp->status === 'active' ? 'pill-green' : 'pill-danger' }}">{{ $emp->status }}</span></td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="7" style="text-align:center;color:var(--text-muted);">لا يوجد موظفون مسجلون في هذا النطاق.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
@endsection
