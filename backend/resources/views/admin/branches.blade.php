@extends('admin.layout')

@section('title', 'الأفرع والقبول والطلاب')

@section('content')
<div class="page-head">
    <div>
        <h1>الأفرع والقبول وسجل الطلاب</h1>
        <p>إدارة أفرع المؤسسة، استعراض الطلاب، التحقق من حالة حسابات البوابة للطالب وولي الأمر.</p>
    </div>
</div>

<div class="grid grid-2" style="margin-bottom:18px;">
    <div class="card">
        <h2 class="card-title">قائمة الأفرع ({{ $branchesList->count() }})</h2>
        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>الكود</th>
                        <th>اسم الفرع</th>
                        <th>المدينة</th>
                        <th>العملة</th>
                        <th>الطلاب النشطون</th>
                        <th>الحالة</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($branchesList as $b)
                        <tr>
                            <td><code>{{ $b->code }}</code></td>
                            <td><strong>{{ $b->name }}</strong></td>
                            <td>{{ $b->city }} - {{ $b->country }}</td>
                            <td><span class="pill pill-gold">{{ $b->currency_code }}</span></td>
                            <td>{{ $b->students_count }}</td>
                            <td>
                                <span class="pill {{ $b->is_active ? 'pill-green' : 'pill-danger' }}">
                                    {{ $b->is_active ? 'نشط' : 'متوقف' }}
                                </span>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>

    @if($adminUser->role === 'super_admin' || in_array('branches.manage', $permissions, true))
        <div class="card">
            <h2 class="card-title">إضافة فرع جديد</h2>
            <form method="POST" action="/admin/branches">
                @csrf
                <div class="form-grid">
                    <div class="field">
                        <label>اسم الفرع</label>
                        <input type="text" name="name" required placeholder="فرع بورتسودان" />
                    </div>
                    <div class="field">
                        <label>كود الفرع</label>
                        <input type="text" name="code" required placeholder="PZU-05" />
                    </div>
                    <div class="field">
                        <label>المدينة</label>
                        <input type="text" name="city" required placeholder="بورتسودان" />
                    </div>
                    <div class="field">
                        <label>الدولة</label>
                        <input type="text" name="country" value="Sudan" required />
                    </div>
                    <div class="field">
                        <label>العملة (3 أحرف)</label>
                        <input type="text" name="currency_code" value="SDG" maxlength="3" required />
                    </div>
                </div>
                <div style="margin-top:14px;">
                    <button type="submit" class="btn">حفظ الفرع الجديد</button>
                </div>
            </form>
        </div>
    @endif
</div>

<div class="card">
    <h2 class="card-title">سجل الطلاب وحالة البوابات</h2>

    <form method="GET" action="/admin/branches" style="display:flex;gap:10px;flex-wrap:wrap;margin-bottom:14px;">
        <input type="text" name="q" value="{{ $filters['q'] }}" placeholder="بحث بالاسم أو الكود الأكاديمي أو ولي الأمر..." style="min-width:240px;" />
        <select name="grade_level">
            <option value="">كل الصفوف</option>
            @foreach($gradeLevels as $gl)
                <option value="{{ $gl }}" {{ $filters['grade_level'] === $gl ? 'selected' : '' }}>{{ $gl }}</option>
            @endforeach
        </select>
        <select name="status">
            <option value="">كل الحالات</option>
            <option value="active" {{ $filters['status'] === 'active' ? 'selected' : '' }}>نشط</option>
            <option value="transferred" {{ $filters['status'] === 'transferred' ? 'selected' : '' }}>منقول</option>
            <option value="graduated" {{ $filters['status'] === 'graduated' ? 'selected' : '' }}>متخرج</option>
        </select>
        <button type="submit" class="btn btn-outline">تصفية</button>
    </form>

    <div class="table-wrap">
        <table>
            <thead>
                <tr>
                    <th>الكود</th>
                    <th>اسم الطالب</th>
                    <th>الفرع</th>
                    <th>الصف الدراسي</th>
                    <th>ولي الأمر</th>
                    <th>حالة الطالب</th>
                    <th>حالة البوابة</th>
                </tr>
            </thead>
            <tbody>
                @forelse($students as $s)
                    <tr>
                        <td><code>{{ $s->academic_code }}</code></td>
                        <td><strong>{{ $s->full_name }}</strong>
                        @if(in_array('students.view', $permissions, true) || in_array('students.admit', $permissions, true))
                            <div><a href="{{ route('admin.students.profile', ['student' => $s->id]) }}">ملف الطالب</a></div>
                        @endif
                        </td>
                        <td>{{ $s->branch_name }}</td>
                        <td>{{ $s->grade_level }}</td>
                        <td>
                            {{ $s->guardian_name ?? '—' }}
                            @if($s->guardian_phone)
                                <div style="font-size:11px;color:var(--text-muted);">{{ $s->guardian_phone }}</div>
                            @endif
                        </td>
                        <td><span class="pill">{{ $s->status }}</span></td>
                        <td>
                            <span class="pill {{ $s->has_student_portal ? 'pill-green' : 'pill-danger' }}">
                                الطالب: {{ $s->has_student_portal ? 'مفعل' : 'غير مفعل' }}
                            </span>
                            <span class="pill {{ $s->has_guardian_portal ? 'pill-green' : 'pill-danger' }}">
                                ولي الأمر: {{ $s->has_guardian_portal ? 'مفعل' : 'غير مفعل' }}
                            </span>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="7" style="text-align:center;color:var(--text-muted);">لا توجد سجلات طلاب مطابقة.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
@endsection
