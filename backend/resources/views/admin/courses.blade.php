@extends('admin.layout')

@section('title', 'المقررات والمرئيات والذكاء الاصطناعي')

@section('content')
<div class="page-head">
    <div>
        <h1>المقررات والدروس والمرئيات التعليمية و AI</h1>
        <p>متابعة المواد الدراسية، الدروس، ملفات PDF المرفوعة، طلبات التوليد الذكي، والأصول المرئية المعتمدة.</p>
    </div>
</div>

@if(!empty($navVisibility['academic_learning']))
<section class="card" style="margin-bottom:18px;">
    <h2 class="card-title">دروس وواجبات الفصل</h2>
    <p>دي غير المقررات والمرئيات التحت. المعلم المكلّف ينشر من مساحة المعلم، ومن هنا تقدر تتابع المنشور.</p>
    <a class="btn btn-outline" href="{{ route('admin.academic-learning.log', ['branch' => $selectedBranchId]) }}">فتح سجل نشر الدروس والواجبات</a>
</section>
@endif

@if(!empty($addons['ai_visual_studio']) && !empty($visualPacks) && $courses->isNotEmpty())
<div class="card" style="margin-bottom:18px;border-right:4px solid var(--gold);background:var(--gold-soft);">
    <h2 class="card-title">استيراد حزمة مرئيات المناهج السودانية الجاهزة (بدون تكلفة AI)</h2>
    <form method="POST" action="/admin/courses/import-pack" style="display:flex;flex-wrap:wrap;gap:10px;align-items:end;">
        @csrf
        <div style="flex:1;min-width:220px;">
            <label style="display:block;font-size:12px;font-weight:700;margin-bottom:4px;">اختر المقرر المستهدف</label>
            <select name="course_id" required style="width:100%;padding:8px;border-radius:8px;border:1px solid var(--border);">
                @foreach($courses as $c)
                    <option value="{{ $c->id }}">{{ $c->subject_name }} — {{ $c->grade_level }} ({{ $c->branch_name }})</option>
                @endforeach
            </select>
        </div>
        <div style="flex:1;min-width:260px;">
            <label style="display:block;font-size:12px;font-weight:700;margin-bottom:4px;">حزمة المنهج السوداني الجاهزة</label>
            <select name="pack_key" required style="width:100%;padding:8px;border-radius:8px;border:1px solid var(--border);">
                @foreach($visualPacks as $vp)
                    <option value="{{ $vp['key'] }}">{{ $vp['title_ar'] }} ({{ count($vp['visuals'] ?? []) }} مرئيات)</option>
                @endforeach
            </select>
        </div>
        <button type="submit" class="btn btn-gold">استيراد الحزمة للمقرر</button>
    </form>
</div>
@endif

<div class="grid grid-2" style="margin-bottom:18px;">
    <div class="card">
        <h2 class="card-title">المقررات الدراسية ({{ $courses->count() }})</h2>
        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>المادة</th>
                        <th>الصف</th>
                        <th>المعلم</th>
                        <th>الفرع</th>
                        <th>الدروس</th>
                        <th>PDF</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($courses as $c)
                        <tr>
                            <td><strong>{{ $c->subject_name }}</strong></td>
                            <td>{{ $c->grade_level }}</td>
                            <td>{{ $c->teacher_name }}</td>
                            <td>{{ $c->branch_name }}</td>
                            <td>{{ $c->lessons_count }}</td>
                            <td>{{ $c->pdfs_count }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="6" style="text-align:center;color:var(--text-muted);">لا توجد مقررات.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    <div class="card">
        <h2 class="card-title">ملفات PDF المرفوعة ({{ $materials->count() }})</h2>
        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>العنوان</th>
                        <th>المادة</th>
                        <th>الملف</th>
                        <th>الحجم</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($materials as $m)
                        <tr>
                            <td><strong>{{ $m->title }}</strong></td>
                            <td>{{ $m->subject_name }}</td>
                            <td><code>{{ $m->file_name }}</code></td>
                            <td>{{ number_format($m->file_size / 1024, 1) }} KB</td>
                        </tr>
                    @empty
                        <tr><td colspan="4" style="text-align:center;color:var(--text-muted);">لا توجد ملفات PDF مرفوعة.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>

<div class="grid grid-2" style="margin-bottom:18px;">
    <div class="card">
        <h2 class="card-title">الدروس ({{ $lessons->count() }})</h2>
        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>الدرس</th>
                        <th>الوحدة</th>
                        <th>المادة</th>
                        <th>ملخص AI</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($lessons as $l)
                        <tr>
                            <td><strong>{{ $l->title }}</strong></td>
                            <td>{{ $l->unit_name }}</td>
                            <td>{{ $l->subject_name }} ({{ $l->grade_level }})</td>
                            <td>
                                <span class="pill {{ $l->ai_summary_approved ? 'pill-green' : '' }}">
                                    {{ $l->ai_summary_approved ? 'معتمد' : 'غير معتمد' }}
                                </span>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="4" style="text-align:center;color:var(--text-muted);">لا توجد دروس مسجلة.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    <div class="card">
        <h2 class="card-title">توليدات الذكاء الاصطناعي ({{ $aiGenerations->count() }})</h2>
        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>النوع</th>
                        <th>المادة</th>
                        <th>الحالة</th>
                        <th>الرموز</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($aiGenerations as $g)
                        <tr>
                            <td><code>{{ $g->action_type }}</code></td>
                            <td>{{ $g->subject_name ?? '—' }}</td>
                            <td><span class="pill {{ $g->status === 'approved' ? 'pill-green' : ($g->status === 'failed' ? 'pill-danger' : 'pill-gold') }}">{{ $g->status }}</span></td>
                            <td>{{ $g->prompt_tokens + $g->output_tokens }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="4" style="text-align:center;color:var(--text-muted);">لا توجد عمليات توليد AI.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>

<div class="card">
    <h2 class="card-title">المرئيات التعليمية المعتمدة (lesson_visual_assets)</h2>
    <div class="table-wrap">
        <table>
            <thead>
                <tr>
                    <th>#</th>
                    <th>النوع</th>
                    <th>المادة / الدرس</th>
                    <th>الوصف العربي</th>
                    <th>الحالة</th>
                </tr>
            </thead>
            <tbody>
                @forelse($visualAssets as $va)
                    <tr>
                        <td>#{{ $va->id }}</td>
                        <td><span class="pill pill-gold">{{ $va->kind ?? 'visual' }}</span></td>
                        <td>{{ $va->subject_name ?? '—' }} — {{ $va->lesson_title ?? '' }}</td>
                        <td>{{ $va->caption_ar ?? '—' }}</td>
                        <td><span class="pill pill-green">{{ $va->status }}</span></td>
                    </tr>
                @empty
                    <tr><td colspan="5" style="text-align:center;color:var(--text-muted);">لا توجد أصول مرئية معتمدة حالياً.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
@endsection
