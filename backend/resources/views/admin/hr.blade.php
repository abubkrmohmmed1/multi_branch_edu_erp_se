@extends('admin.layout')

@section('title', 'الموارد البشرية والحضور والرواتب')

@php
    $canManageEmployees = in_array('hr.manage', $permissions, true);
    $canRecordAttendance = in_array('hr.attendance', $permissions, true);
    $canRunPayroll = in_array('payroll.manage', $permissions, true);
    $contractLabels = ['full_time' => 'دوام كامل', 'part_time' => 'دوام جزئي', 'contract' => 'بعقد'];
    $statusLabels = ['active' => 'نشط', 'on_leave' => 'في إجازة', 'terminated' => 'منتهي'];
    $attendanceLabels = ['present' => 'حاضر', 'absent' => 'غائب', 'late' => 'متأخر', 'excused' => 'بعذر', 'on_leave' => 'إجازة'];
    $defaultBranchId = $selectedBranchId ?? optional($switcherBranches->first())->id;
@endphp

@section('content')
<div class="page-head">
    <div>
        <h1>الموارد البشرية وسجل الحضور بالباركود</h1>
        <p>ملفات الموظفين، الحضور اليومي ({{ $attendanceSummary['today_date'] }})، ومسير الرواتب.</p>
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

@if($canManageEmployees)
<div class="card" style="margin-bottom:18px;">
    <h2 class="card-title">إضافة موظف جديد</h2>
    <form method="POST" action="{{ route('admin.hr.employees.store') }}">
        @csrf
        <div class="form-grid">
            <div class="field">
                <label for="emp-branch">الفرع</label>
                <select id="emp-branch" name="branch_id" required>
                    @foreach($switcherBranches as $branch)
                        <option value="{{ $branch->id }}" @selected((int) old('branch_id', $defaultBranchId) === (int) $branch->id)>{{ $branch->name }}</option>
                    @endforeach
                </select>
            </div>
            <div class="field">
                <label for="emp-name">الاسم الكامل</label>
                <input id="emp-name" type="text" name="full_name" value="{{ old('full_name') }}" minlength="3" maxlength="150" required placeholder="محمد عبد الله" />
            </div>
            <div class="field">
                <label for="emp-email">البريد الإلكتروني</label>
                <input id="emp-email" type="email" name="email" value="{{ old('email') }}" maxlength="150" placeholder="name@school.edu" />
            </div>
            <div class="field">
                <label for="emp-job">المسمى الوظيفي</label>
                <input id="emp-job" type="text" name="job_title" value="{{ old('job_title') }}" maxlength="100" required placeholder="معلم رياضيات" />
            </div>
            <div class="field">
                <label for="emp-role">الدور الوظيفي</label>
                <select id="emp-role" name="role_code">
                    <option value="">بدون دور</option>
                    @foreach($assignableRoles as $role)
                        <option value="{{ $role->code }}" @selected(old('role_code') === $role->code)>{{ $role->display_name_ar }}</option>
                    @endforeach
                </select>
            </div>
            <div class="field">
                <label for="emp-contract">نوع العقد</label>
                <select id="emp-contract" name="contract_type" required>
                    @foreach($contractLabels as $value => $label)
                        <option value="{{ $value }}" @selected(old('contract_type', 'full_time') === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <div class="field">
                <label for="emp-salary">الراتب الأساسي</label>
                <input id="emp-salary" type="number" name="basic_salary" value="{{ old('basic_salary') }}" min="0" step="0.01" required />
            </div>
            <div class="field">
                <label for="emp-currency">العملة (3 أحرف)</label>
                <input id="emp-currency" type="text" name="currency_code" value="{{ old('currency_code', 'SDG') }}" maxlength="3" required />
            </div>
            <div class="field">
                <label for="emp-hire">تاريخ التعيين</label>
                <input id="emp-hire" type="date" name="hire_date" value="{{ old('hire_date', now()->toDateString()) }}" required />
            </div>
            <div class="field">
                <label for="emp-login">حساب دخول</label>
                <label style="display:flex;align-items:center;gap:8px;font-weight:400;">
                    <input id="emp-login" type="checkbox" name="create_login" value="1" @checked(old('create_login')) />
                    إنشاء حساب دخول للموظف
                </label>
            </div>
        </div>
        <p style="font-size:12px;color:var(--text-muted);margin:10px 0 0;">
            إنشاء حساب الدخول يحتاج بريداً ودوراً وظيفياً. رمز الدعوة بيظهر مرة واحدة بعد الحفظ، وبيتغير عند أول دخول.
        </p>
        <div style="margin-top:14px;">
            <button type="submit" class="btn">حفظ الموظف</button>
        </div>
    </form>
</div>
@endif

<div class="card" style="margin-bottom:18px;">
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
                    @if($canManageEmployees)<th>إجراءات</th>@endif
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
                        <td>{{ $contractLabels[$emp->contract_type] ?? $emp->contract_type }}</td>
                        <td>{{ number_format((float) $emp->basic_salary, 2) }} {{ $emp->currency_code }}</td>
                        <td><span class="pill {{ $emp->status === 'active' ? 'pill-green' : 'pill-danger' }}">{{ $statusLabels[$emp->status] ?? $emp->status }}</span></td>
                        @if($canManageEmployees)
                            <td>
                                <details>
                                    <summary class="btn btn-outline btn-sm">تعديل</summary>
                                    <form method="POST" action="{{ route('admin.hr.employees.update', ['employee' => $emp->id]) }}" style="margin-top:10px;">
                                        @csrf
                                        <div class="form-grid">
                                            <div class="field">
                                                <label>الاسم الكامل</label>
                                                <input type="text" name="full_name" value="{{ $emp->full_name }}" minlength="3" maxlength="150" required />
                                            </div>
                                            <div class="field">
                                                <label>البريد الإلكتروني</label>
                                                <input type="email" name="email" value="{{ $emp->email }}" maxlength="150" />
                                            </div>
                                            <div class="field">
                                                <label>المسمى الوظيفي</label>
                                                <input type="text" name="job_title" value="{{ $emp->job_title }}" maxlength="100" required />
                                            </div>
                                            <div class="field">
                                                <label>الدور الوظيفي</label>
                                                <select name="role_code">
                                                    <option value="">بدون دور</option>
                                                    @foreach($assignableRoles as $role)
                                                        <option value="{{ $role->code }}" @selected($emp->role_code === $role->code)>{{ $role->display_name_ar }}</option>
                                                    @endforeach
                                                </select>
                                            </div>
                                            <div class="field">
                                                <label>نوع العقد</label>
                                                <select name="contract_type" required>
                                                    @foreach($contractLabels as $value => $label)
                                                        <option value="{{ $value }}" @selected($emp->contract_type === $value)>{{ $label }}</option>
                                                    @endforeach
                                                </select>
                                            </div>
                                            <div class="field">
                                                <label>الراتب الأساسي</label>
                                                <input type="number" name="basic_salary" value="{{ $emp->basic_salary }}" min="0" step="0.01" required />
                                            </div>
                                            <div class="field">
                                                <label>العملة</label>
                                                <input type="text" name="currency_code" value="{{ $emp->currency_code }}" maxlength="3" required />
                                            </div>
                                            <div class="field">
                                                <label>تاريخ التعيين</label>
                                                <input type="date" name="hire_date" value="{{ $emp->hire_date }}" required />
                                            </div>
                                        </div>
                                        <div style="margin-top:10px;">
                                            <button type="submit" class="btn btn-sm">حفظ التعديل</button>
                                        </div>
                                    </form>
                                    <form method="POST" action="{{ route('admin.hr.employees.status', ['employee' => $emp->id]) }}" style="margin-top:10px;">
                                        @csrf
                                        <div class="field">
                                            <label>حالة الموظف</label>
                                            <select name="status" required>
                                                @foreach($statusLabels as $value => $label)
                                                    <option value="{{ $value }}" @selected($emp->status === $value)>{{ $label }}</option>
                                                @endforeach
                                            </select>
                                        </div>
                                        <div style="margin-top:8px;">
                                            <button type="submit" class="btn btn-outline btn-sm">تحديث الحالة</button>
                                        </div>
                                    </form>
                                </details>
                            </td>
                        @endif
                    </tr>
                @empty
                    <tr>
                        <td colspan="{{ $canManageEmployees ? 8 : 7 }}" style="text-align:center;color:var(--text-muted);">لا يوجد موظفون مسجلون في هذا النطاق. أضف أول موظف من النموذج أعلاه.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>

@if($canRecordAttendance)
<div class="card" style="margin-bottom:18px;">
    <h2 class="card-title">تسجيل حضور يدوي</h2>
    <p style="font-size:12px;color:var(--text-muted);margin:0 0 10px;">الحفظ لنفس الموظف والتاريخ بيحدّث السجل الموجود بدل ما يكرره.</p>
    <form method="POST" action="{{ route('admin.hr.attendance.store') }}">
        @csrf
        <div class="form-grid">
            <div class="field">
                <label for="att-employee">الموظف</label>
                <select id="att-employee" name="employee_id" required>
                    <option value="">اختار موظف</option>
                    @foreach($employees as $emp)
                        <option value="{{ $emp->id }}" @selected((int) old('employee_id') === (int) $emp->id)>{{ $emp->full_name }} ({{ $emp->employee_code }})</option>
                    @endforeach
                </select>
            </div>
            <div class="field">
                <label for="att-date">التاريخ</label>
                <input id="att-date" type="date" name="attendance_date" value="{{ old('attendance_date', now()->toDateString()) }}" required />
            </div>
            <div class="field">
                <label for="att-status">الحالة</label>
                <select id="att-status" name="status" required>
                    @foreach($attendanceLabels as $value => $label)
                        <option value="{{ $value }}" @selected(old('status', 'present') === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <div class="field">
                <label for="att-in">وقت الدخول</label>
                <input id="att-in" type="time" name="check_in_at" value="{{ old('check_in_at') }}" />
            </div>
            <div class="field">
                <label for="att-out">وقت الخروج</label>
                <input id="att-out" type="time" name="check_out_at" value="{{ old('check_out_at') }}" />
            </div>
            <div class="field">
                <label for="att-notes">ملاحظات</label>
                <input id="att-notes" type="text" name="notes" value="{{ old('notes') }}" maxlength="255" />
            </div>
        </div>
        <div style="margin-top:14px;">
            <button type="submit" class="btn">تسجيل الحضور</button>
        </div>
    </form>
</div>
@endif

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
                        <td><span class="pill pill-green">{{ $attendanceLabels[$att->status] ?? $att->status }}</span></td>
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

@if($canRunPayroll)
<div class="card">
    <h2 class="card-title">مسير الرواتب الشهري</h2>
    <p style="font-size:12px;color:var(--text-muted);margin:0 0 10px;">
        المسير بيضم كل الموظفين النشطين في الفرع بتاريخ نهاية الشهر، وبيترحّل قيد محاسبي متوازن مرة واحدة. لا يمكن إنشاء مسيرين لنفس الشهر.
    </p>
    <form method="POST" action="{{ route('admin.hr.payroll.generate') }}">
        @csrf
        <div class="form-grid">
            <div class="field">
                <label for="pay-branch">الفرع</label>
                <select id="pay-branch" name="branch_id" required>
                    @foreach($switcherBranches as $branch)
                        <option value="{{ $branch->id }}" @selected((int) old('branch_id', $defaultBranchId) === (int) $branch->id)>{{ $branch->name }}</option>
                    @endforeach
                </select>
            </div>
            <div class="field">
                <label for="pay-month">شهر الرواتب</label>
                <input id="pay-month" type="month" name="payroll_month" value="{{ old('payroll_month', now()->subMonthNoOverflow()->format('Y-m')) }}" required />
            </div>
            <div class="field">
                <label for="pay-allowance">بدل إضافي لكل موظف</label>
                <input id="pay-allowance" type="number" name="default_allowance" value="{{ old('default_allowance', 0) }}" min="0" step="0.01" />
            </div>
        </div>
        <div style="margin-top:14px;">
            <button type="submit" class="btn btn-gold">إنشاء المسير وترحيل القيد</button>
        </div>
    </form>

    <h3 style="margin-top:22px;">المسيرات المحفوظة ({{ $payrollRuns->count() }})</h3>
    <div class="table-wrap">
        <table>
            <thead>
                <tr>
                    <th>الشهر</th>
                    <th>الفرع</th>
                    <th>تاريخ الاستحقاق</th>
                    <th>إجمالي المستحق</th>
                    <th>الاستقطاعات</th>
                    <th>الصافي</th>
                    <th>العملة</th>
                </tr>
            </thead>
            <tbody>
                @forelse($payrollRuns as $run)
                    <tr>
                        <td><bdi>{{ $run->payroll_month }}</bdi></td>
                        <td>{{ $run->branch_name }}</td>
                        <td><bdi>{{ $run->accounting_on }}</bdi></td>
                        <td><bdi>{{ number_format((float) $run->total_gross, 2) }}</bdi></td>
                        <td><bdi>{{ number_format((float) $run->total_deductions, 2) }}</bdi></td>
                        <td><bdi>{{ number_format((float) $run->total_net, 2) }}</bdi></td>
                        <td>{{ $run->currency_code }}</td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="7" style="text-align:center;color:var(--text-muted);">لا يوجد مسير رواتب في هذا النطاق حتى الآن.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    @if($latestPayrollItems->isNotEmpty())
        <details style="margin-top:14px;">
            <summary class="btn btn-outline btn-sm">بنود آخر مسير ({{ $latestPayrollItems->count() }})</summary>
            <div class="table-wrap" style="margin-top:10px;">
                <table>
                    <thead>
                        <tr>
                            <th>الموظف</th>
                            <th>الكود</th>
                            <th>الأساسي</th>
                            <th>البدلات</th>
                            <th>الاستقطاعات</th>
                            <th>الصافي</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($latestPayrollItems as $item)
                            <tr>
                                <td>{{ $item->full_name }}</td>
                                <td><code>{{ $item->employee_code }}</code></td>
                                <td>{{ number_format((float) $item->basic_salary, 2) }}</td>
                                <td>{{ number_format((float) $item->allowances, 2) }}</td>
                                <td>{{ number_format((float) $item->deductions, 2) }}</td>
                                <td>{{ number_format((float) $item->net_salary, 2) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </details>
    @endif
</div>
@endif
@endsection
