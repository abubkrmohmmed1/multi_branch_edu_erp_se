@extends('admin.layout')
@section('title', 'القيد والفصول')
@section('content')
<style>
.academic-shell{max-width:1060px}.academic-head{padding:20px 22px;background:linear-gradient(120deg,var(--surface-2,#f1f5ef),var(--surface,#fff));margin-bottom:12px}
.academic-shell h1,.academic-shell h2,.academic-shell h3{margin:0 0 8px}.academic-shell h1{font-size:clamp(23px,3vw,32px)}.academic-shell h2{font-size:19px}.academic-shell h3{font-size:16px}.academic-shell p{margin:4px 0 10px}
.academic-actions{display:flex;flex-wrap:wrap;align-items:center;gap:8px}.academic-tabs{margin:12px 0}
.academic-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,220px),1fr));gap:10px;align-items:end}.academic-panel{margin-bottom:10px;padding:16px}.academic-field{display:block;font-weight:650;min-width:0}.academic-field input:not([type=checkbox]),.academic-field select{display:block;width:100%;max-width:100%;min-height:42px;margin-top:4px;padding:7px 9px;color:inherit;background:var(--surface,#fff);border:1px solid var(--border);border-radius:8px;font:inherit}
.academic-shell .btn{min-height:40px;line-height:1.5;white-space:normal}.academic-stack{display:grid;gap:8px;margin:8px 0}.academic-row{border:1px solid var(--border);border-radius:10px;padding:10px 12px;min-width:0}.academic-row p{margin:3px 0}.academic-details{margin:10px 0;padding:10px 12px;border:1px solid var(--border);border-radius:10px}.academic-details summary{cursor:pointer;font-weight:700}.academic-details form{margin-top:8px}.academic-label{display:inline-block;border-radius:8px;background:var(--surface-2,#eef4ef);padding:4px 8px;font-size:13px}.academic-quiet{color:var(--muted,#4b6256)}.academic-note{border-inline-start:4px solid #478469;padding:8px 12px;background:var(--surface-2,#eef4ef);margin:8px 0 12px}.academic-shell .pagination{margin-top:8px}.academic-shell form{min-width:0}.academic-shell bdi{overflow-wrap:anywhere}
.academic-steps{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,190px),1fr));gap:6px;margin:10px 0 14px}.academic-steps a{line-height:1.35;white-space:normal}.academic-guide{display:grid;grid-template-columns:225px minmax(0,1fr);gap:14px;align-items:start}.academic-guide .academic-steps{margin:0;grid-template-columns:minmax(0,1fr)}.academic-guide .academic-steps a{text-align:start}.academic-guide-content{min-width:0}.academic-step-footer{display:flex;flex-wrap:wrap;justify-content:space-between;gap:8px;margin:10px 0 16px}.academic-stage-cards{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,190px),1fr));gap:8px}.academic-stage-cards a{display:flex;flex-direction:column;text-decoration:none;color:var(--ink);min-height:65px}.academic-stage-cards a[aria-current]{border-color:#478469;background:var(--surface-2)}
@media(max-width:730px){.academic-guide{display:block}.academic-steps,.academic-guide .academic-steps{grid-template-columns:repeat(2,minmax(0,1fr));margin-bottom:12px}.academic-guide .academic-steps a{font-size:13px}}
@media(max-width:600px){.academic-head,.academic-panel{padding:13px}.academic-grid{gap:8px}.academic-tabs{display:grid;grid-template-columns:1fr;gap:6px}.academic-tabs a{justify-content:center;text-align:start;padding:9px 12px;font-size:14px}.academic-shell input,.academic-shell select{font-size:16px}}
.academic-steps .work-card { padding:10px; }.academic-tabs .work-card { min-height:48px; }.academic-assignment-form{max-width:740px;grid-template-columns:repeat(2,minmax(0,1fr))}.academic-assignment-footer{grid-column:1/-1;border-top:1px solid var(--border);padding-top:10px;display:flex;justify-content:flex-end}
@media(max-width:520px){.academic-assignment-form{grid-template-columns:1fr}.academic-steps .work-card-description{display:none}.academic-steps .work-card-title{font-size:.87rem}}
</style>
<div class="academic-shell" id="academic-workspace">
@php
 $link = ['branch_id' => $branch, 'year' => $yearId ?: null, 'section' => request()->filled('section') ? $sectionId : null];
 $states = ['draft'=>'تحت التجهيز', 'active'=>'السنة المفعّلة', 'closed'=>'مقفولة'];
 $placementStates = ['current'=>'قيد شغّال', 'planned'=>'مجهز للسنة الجاية', 'ended'=>'قيد سابق'];
 $today = \App\Services\Academics\Enrollment::today();
 $currentBranchName = $branches->firstWhere('id', $branch)?->name;
 $stepDescriptions = ['stages'=>'قائمة مشتركة لكل الفروع', 'grades'=>'صفوف الفرع داخل المراحل', 'year'=>'تجهيز السنة والتواريخ', 'sections'=>'الفصول داخل الصف والسنة', 'subjects'=>'مواد الصف في السنة المختارة', 'assignments'=>'المعلم والمادة والفصل', 'activate'=>'راجع جاهزية السنة قبل التفعيل'];
 $stepLabels = ['stages'=>'المراحل', 'grades'=>'الصفوف', 'year'=>'السنة والفترات', 'sections'=>'الفصول', 'subjects'=>'المواد', 'assignments'=>'الإسناد', 'activate'=>'المراجعة والتفعيل'];
 $step = is_string(request('step')) && isset($stepLabels[request('step')]) ? request('step') : null;
 $stageId = is_numeric(request('stage_id')) ? (int) request('stage_id') : null;
 $gradeId = is_numeric(request('grade_id')) ? (int) request('grade_id') : null;
 $selectedStage = $stages->firstWhere('id', $stageId);
 $selectedGrade = $grades->firstWhere('id', $gradeId);
 $visibleGrades = $selectedStage ? $grades->where('academic_stage_id', $stageId) : $grades;
 $visibleSections = $selectedGrade ? $sections->where('grade_id', $gradeId) : ($selectedStage ? $sections->where('academic_stage_id', $stageId) : $sections);
 $link = $link + ['stage_id' => $selectedStage?->id, 'grade_id' => $selectedGrade?->id];
 $stepUrl = fn ($s, $extra=[]) => route('admin.academic', array_replace($link, ['tab'=>in_array($s,['subjects','assignments'])?'teaching':'setup', 'step'=>$s], $extra));
@endphp
<header class="card academic-head">
    <span class="section-tag">شؤون المدرسة</span>
    <h1>{{ $step ? 'الإعداد الأكاديمي خطوة بخطوة' : 'القيد والفصول' }}</h1>
    <p>المراحل موحّدة للمؤسسة. جهّز الصفوف والفصول والمواد والإسناد لكل فرع، وفعّل السنة بعد المراجعة.</p>
    <div class="academic-actions"><span class="academic-label">{{ $currentBranchName }}</span>@if($year)<span class="academic-label"><bdi>{{ $year->name }}</bdi> · {{ $states[$year->state] }}</span>@endif</div>
</header>
<div class="card academic-panel">
    <form method="get" action="{{ route('admin.academic') }}" class="academic-grid" id="academic-scope">
        <input type="hidden" name="tab" value="{{ $tab }}">
        @if($step)<input type="hidden" name="step" value="{{ $step }}">@endif
        <input type="hidden" name="stage_id" value="{{ $selectedStage?->id }}">
        <input type="hidden" name="grade_id" value="{{ $selectedGrade?->id }}">
        <label class="academic-field">الفرع <select name="branch_id" data-reset="year,section,grade_id">@foreach($branches as $b)<option value="{{ $b->id }}" @selected((int) $b->id === $branch)>{{ $b->name }}</option>@endforeach</select></label>
        <label class="academic-field">السنة الدراسية <select name="year" data-reset="section"><option value="">السنة المفعّلة أو آخر سنة</option>@foreach($years as $y)<option value="{{ $y->id }}" @selected((int) $y->id === $yearId)>{{ $y->name }} · {{ $states[$y->state] }}</option>@endforeach</select></label>
        @if($tab !== 'setup')<label class="academic-field">الفصل <select name="section"><option value="">اختار الفصل</option>@foreach($sections as $s)<option value="{{ $s->id }}" @selected((int) $s->id === $sectionId)>{{ $s->grade }} · {{ $s->name }}{{ $s->archived ? ' (مؤرشف)' : '' }}</option>@endforeach</select></label>@endif
        <button class="btn btn-outline" type="submit">عرض</button>
    </form>
</div>
<nav class="work-grid academic-tabs" aria-label="أقسام القيد والفصول">
    @foreach(['setup'=>'السنة والفصول', 'roster'=>'الطلاب والترفيع', 'teaching'=>'المواد والمعلمون'] as $page => $label)
        @if($page === 'setup' || ($page === 'roster' && $access['enroll']) || ($page === 'teaching' && $access['teach']))<x-work-card :href="route('admin.academic', $link + ['tab' => $page] + ($page === 'setup' ? ['step' => 'stages'] : []))" :title="$label" :current="$tab === $page ? 'page' : null" />@endif
    @endforeach
</nav>
@if($step && $tab !== 'roster')<div class="academic-guide">@endif
@if($tab !== 'roster')
<nav class="academic-steps" aria-label="خطوات الإعداد الأكاديمي">
    @foreach($stepLabels as $key=>$label)
        @if(!in_array($key,['subjects','assignments']) || $access['teach'])
            <x-work-card :href="$stepUrl($key, $key === 'assignments' && ! request()->filled('section') ? ['section' => null] : [])" :title="$loop->iteration.'. '.$label" :description="$stepDescriptions[$key]" :current="$step === $key ? 'step' : null" />
        @endif
    @endforeach
</nav>
@endif
@if($step && $tab !== 'roster')<div class="academic-guide-content">@endif
@if($errors->any())<section class="card academic-panel" role="alert"><strong>راجع البيانات:</strong><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></section>@endif

@if($tab === 'setup')
@if(! $step || in_array($step, ['stages','grades']))
<section class="card academic-panel" id="academic-grades-panel">
    <div class="academic-actions"><span class="academic-label">قائمة واحدة لكل الفروع</span></div>
    <h2>المراحل الدراسية</h2>
    <p>المرحلة مشتركة، لكن الصفوف المعروضة تخص {{ $currentBranchName }}. الفصل بيأخذ مرحلته من الصف.</p>
    @if($access['global'])
        <details class="academic-details" id="academic-add-stage" @if($errors->has('stage_name')) open @endif>
            <summary>إضافة مرحلة للمؤسسة</summary>
            <form class="academic-grid" method="post" action="{{ route('admin.academic.change','stage') }}">@include('admin.academic-form-context')
                <label class="academic-field">اسم المرحلة<input name="stage_name" value="{{ old('stage_name') }}" minlength="2" maxlength="60" required></label>
                <button class="btn btn-outline">حفظ المرحلة</button>
            </form>
        </details>
    @endif
    <div class="academic-stage-cards">
        @foreach($stages as $stage)
            <a class="academic-row" @if($stage->id === $selectedStage?->id) aria-current="true" @endif href="{{ $stepUrl('grades', ['stage_id'=>$stage->id, 'grade_id'=>null, 'section'=>null]) }}"><strong>{{ $stage->name }}</strong><small>{{ $grades->where('academic_stage_id', $stage->id)->count() }} صف في الفرع</small></a>
        @endforeach
    </div>
</section>
@endif
@if(! $step || $step === 'grades')
<section class="card academic-panel" aria-label="صفوف المرحلة">
    <h2>{{ $selectedStage ? 'صفوف '.$selectedStage->name : 'صفوف الفرع' }}</h2>
    @if($access['settings'] && $stages->isNotEmpty())
        <details class="academic-details" id="academic-add-grade" @if($errors->has('grade_name') || $errors->has('academic_stage_id')) open @endif>
            <summary>إضافة صف دراسي</summary>
            <form class="academic-grid" method="post" action="{{ route('admin.academic.change','grade') }}">@include('admin.academic-form-context')
                <label class="academic-field">اسم الصف<input name="grade_name" value="{{ old('grade_name') }}" minlength="2" maxlength="80" placeholder="مثلاً: الأول الثانوي" required></label>
                <label class="academic-field">المرحلة<select name="academic_stage_id" required><option value="">اختار المرحلة</option>@foreach($stages as $stage)<option value="{{ $stage->id }}" @selected((int) old('academic_stage_id', $selectedStage?->id) === (int) $stage->id)>{{ $stage->name }}</option>@endforeach</select></label>
                <button class="btn btn-outline">حفظ الصف</button>
            </form>
        </details>
    @endif
    <div class="academic-stack">@forelse($visibleGrades as $g)
        <div class="academic-row academic-actions"><strong>{{ $g->name }}</strong><span class="academic-label">{{ $g->academic_stage_id ? $g->stage : 'بدون تصنيف · '.$g->stage }}</span>
            <a class="btn btn-outline" href="{{ $stepUrl('sections', ['grade_id'=>$g->id, 'stage_id'=>$g->academic_stage_id, 'section'=>null]) }}">فصول الصف</a>
            @if($access['settings'])<details class="academic-details"><summary>تحديد المرحلة</summary>
                <form class="academic-actions" method="post" action="{{ route('admin.academic.change','classify-grade') }}">@include('admin.academic-form-context', ['omitGrade'=>true])
                    <input type="hidden" name="grade_id" value="{{ $g->id }}">
                    <select name="academic_stage_id" required aria-label="مرحلة {{ $g->name }}"><option value="">اختار المرحلة</option>@foreach($stages as $stage)<option value="{{ $stage->id }}" @selected($g->academic_stage_id === $stage->id)>{{ $stage->name }}</option>@endforeach</select><button class="btn btn-outline">حفظ التصنيف</button>
                </form>
            </details>@endif
        </div>
    @empty<p>ما في صفوف هنا لسه.</p>@endforelse</div>
    @if($selectedStage)<a href="{{ $stepUrl('grades',['stage_id'=>null,'grade_id'=>null]) }}">عرض كل الصفوف، بما فيها الصفوف غير المصنفة</a>@endif
</section>
@endif
@if(! $step || $step === 'year')
<section class="card academic-panel" id="academic-years-panel">
    <h2>السنة والفترات الدراسية</h2>
    @if($year)
        <p><bdi>{{ $year->starts_on }}</bdi> إلى <bdi>{{ $year->ends_on }}</bdi> · {{ $states[$year->state] }}</p>
        <div class="academic-stack">@forelse($periods as $period)<div class="academic-row"><strong>{{ $period->name }}</strong><p><bdi>{{ $period->starts_on }}</bdi> إلى <bdi>{{ $period->ends_on }}</bdi></p></div>@empty<p class="academic-quiet">لسه ما في فترات دراسية.</p>@endforelse</div>
        @if($access['settings'] && $year->state !== 'closed')
        <details class="academic-details"><summary>إضافة فترة دراسية</summary>
            <form class="academic-grid" method="post" action="{{ route('admin.academic.change','period') }}">@include('admin.academic-form-context')
                <label class="academic-field">اسم الفترة<input name="name" maxlength="80" placeholder="مثلاً: الفترة الأولى" required></label>
                <label class="academic-field">بداية الفترة<input type="date" name="starts_on" required min="{{ $year->starts_on }}" max="{{ $year->ends_on }}"></label>
                <label class="academic-field">نهاية الفترة<input type="date" name="ends_on" required min="{{ $year->starts_on }}" max="{{ $year->ends_on }}"></label>
                <button class="btn btn-outline">حفظ الفترة</button>
            </form>
        </details>
        @endif
    @else<p class="academic-quiet">لسه ما في سنة متجهزة للفرع.</p>@endif
    @if($access['settings'] && $year?->state === 'draft')
    <details class="academic-details"><summary>تعديل تواريخ السنة</summary>
        <form class="academic-grid" method="post" action="{{ route('admin.academic.change','year-dates') }}">@include('admin.academic-form-context')
            <label class="academic-field">بداية السنة<input type="date" name="starts_on" value="{{ $year->starts_on }}" required></label>
            <label class="academic-field">نهاية السنة<input type="date" name="ends_on" value="{{ $year->ends_on }}" required></label>
            <button class="btn btn-outline">حفظ التواريخ</button>
        </form>
    </details>
    @endif
    @if($access['settings'])
    <details class="academic-details" @if(! $year) open @endif><summary>تجهيز سنة للفرع</summary>
        <p>اسم السنة مشترك. المواعيد تخص الفرع ده فقط.</p>
        <form class="academic-grid" method="post" action="{{ route('admin.academic.change','year') }}">@include('admin.academic-form-context')
            <label class="academic-field">اسم السنة<input name="name" dir="ltr" list="academic-year-names" inputmode="text" maxlength="16" placeholder="2026-2027" required></label>
            <datalist id="academic-year-names">@foreach($labels as $name)<option value="{{ $name }}">@endforeach</datalist>
            <label class="academic-field">بداية السنة<input type="date" name="starts_on" required></label>
            <label class="academic-field">نهاية السنة<input type="date" name="ends_on" required></label>
            <button class="btn btn-outline">حفظ السنة</button>
        </form>
    </details>
    @endif
</section>
@endif
@if(! $step || $step === 'sections')
@if($year)
<section class="card academic-panel" id="academic-sections-panel">
    <h2>{{ $selectedGrade ? 'فصول '.$selectedGrade->name : 'الفصول في السنة' }}</h2><p>الفصل تابع للصف في السنة المعروضة، وبيأخذ مرحلته منه.</p>
    <div class="academic-stack">
    @forelse($visibleSections as $s)
        <div class="academic-row academic-actions"><strong>{{ $s->grade }} · {{ $s->name }}</strong><span class="academic-label">{{ $s->grade_stage }}</span>@if($s->archived)<span class="academic-label">مؤرشف</span>@endif
            @if($access['enroll'])<a class="btn btn-outline" href="{{ route('admin.academic', array_replace($link, ['section'=>$s->id, 'tab'=>'roster'])) }}">كشف الفصل</a>@endif
            @if($access['teach'])<a class="btn btn-outline" href="{{ route('admin.academic', array_replace($link, ['section'=>$s->id,'tab'=>'teaching','step'=>'subjects','stage_id'=>$s->academic_stage_id,'grade_id'=>$s->grade_id])) }}">إسناد المواد</a>@endif
            @if($access['settings'] && !$s->archived)
            <details class="academic-details"><summary>أرشفة</summary><form method="post" action="{{ route('admin.academic.change','archive') }}">@csrf<input type="hidden" name="branch_id" value="{{ $branch }}"><input type="hidden" name="year" value="{{ $yearId }}"><input type="hidden" name="section" value="{{ $s->id }}"><input type="hidden" name="tab" value="setup"><button class="btn btn-outline">أرشفة من غير حذف</button></form></details>
            @endif
        </div>
    @empty<p class="academic-quiet">أضف فصل للصف عشان يبدأ القيد.</p>@endforelse
    </div>
    @if($access['settings'] && $year->state !== 'closed')
    <details class="academic-details"><summary>إضافة فصل</summary>
        <form class="academic-grid" method="post" action="{{ route('admin.academic.change','section') }}">@include('admin.academic-form-context', ['omitGrade'=>true])
            <label class="academic-field">الصف<select name="grade_id" required><option value="">اختار الصف</option>@foreach($visibleGrades as $g)<option value="{{ $g->id }}" @selected($g->id === $selectedGrade?->id)>{{ $g->name }} · {{ $g->stage }}</option>@endforeach</select></label>
            <label class="academic-field">اسم الفصل<input name="name" maxlength="48" placeholder="مثلاً: أ" required></label>
            <button class="btn btn-outline">حفظ الفصل</button>
        </form>
    </details>
    @endif
</section>
@else<section class="card academic-panel"><h2>جهّز السنة أول</h2><a href="{{ $stepUrl('year') }}">افتح السنة والفترات</a></section>@endif
@endif
@if(! $step || $step === 'activate')@include('admin.academic-activation-panel')@endif
@endif

@if($tab !== 'setup' && !$section)<section class="card academic-panel">@if($sections->isNotEmpty())<h2>اختار الفصل أول</h2><p>حدّد الفصل من نطاق العمل فوق واضغط عرض.</p>@else<h2>ما في فصول هنا لسه</h2><p>اختار سنة عندها فصول، أو ارجع لشاشة السنة والفصول.</p>@endif</section>@endif
@if($tab === 'roster' && $section)
<section class="card academic-panel" id="academic-roster">
    <h2>كشف {{ $section->grade }} · {{ $section->name }}</h2>
    @if($preview)
    <div class="academic-note" id="promotion-preview"><h3>راجع الترفيع قبل الحفظ</h3>
        <p>{{ $preview['mode'] === 'repeat' ? 'إعادة الصف' : 'ترفيع' }} إلى {{ $preview['target_label'] }} · {{ $preview['target_branch_name'] }} · <bdi>{{ $preview['target_year_name'] }}</bdi></p>
        <p>بداية القيد الجديد: <bdi>{{ $preview['starts_on'] }}</bdi>. ما بيتغير الكشف الحالي هسع.</p>
        <ul>@foreach($preview['students'] as $p)<li>{{ $p['name'] }}</li>@endforeach</ul>
        <form method="post" action="{{ route('admin.academic.change','plan') }}">@include('admin.academic-form-context')<input type="hidden" name="preview_key" value="{{ $preview['key'] }}"><button class="btn">تأكيد القيد للسنة الجاية</button></form>
    </div>
    @endif
    <div class="academic-stack">
        @forelse($roster as $p)
            <div class="academic-row"><strong>{{ $p->full_name }}</strong> <bdi>{{ $p->academic_code }}</bdi> <span class="academic-label">{{ $placementStates[$p->state] }}</span>
                <p>من <bdi>{{ $p->starts_on }}</bdi> @if($p->ends_before) · انتهى قبل <bdi>{{ $p->ends_before }}</bdi>@endif</p>
                @if($p->state === 'current')
                @if($targets->where('state','active')->where('year',$year->name)->where('grade',$section->grade)->isNotEmpty())<details class="academic-details"><summary>نقل إلى فصل تاني</summary>
                    <form method="post" class="academic-grid" action="{{ route('admin.academic.change','move') }}">@include('admin.academic-form-context')
                        <input type="hidden" name="student" value="{{ $p->student_id }}">
                        <label class="academic-field">الفصل الجديد<select name="destination" required><option value="">اختار الفصل</option>@foreach($targets->where('state','active')->where('year',$year->name)->where('grade',$section->grade) as $dest)<option value="{{ $dest->id }}">{{ $dest->branch }} · {{ $dest->grade }} {{ $dest->name }}</option>@endforeach</select></label>
                        <label class="academic-field">تاريخ النقل<input name="starts_on" type="date" required max="{{ $today }}" value="{{ $today }}"></label><button class="btn btn-outline">حفظ النقل</button>
                    </form>
                </details>@endif
                @elseif($p->state === 'planned')
                <details class="academic-details"><summary>إلغاء القيد المجهز</summary><form method="post" action="{{ route('admin.academic.change','cancel-plan') }}">@include('admin.academic-form-context')<input type="hidden" name="placement" value="{{ $p->id }}"><button class="btn btn-outline">تأكيد الإلغاء</button></form></details>
                @endif
            </div>
        @empty<p class="academic-quiet">ما في قيود للفصل ده لسه.</p>@endforelse
    </div>
    @include('admin.academic-pages', ['pageList'=>$roster])
    @if($roster->getCollection()->where('state','current')->isNotEmpty() && $targets->where('state','draft')->where('year','>',$year->name)->isNotEmpty())
    <details class="academic-details" id="academic-promote-form"><summary>تجهيز القيد للسنة الجاية</summary>
    <form method="post" action="{{ route('admin.academic.change','preview') }}">@include('admin.academic-form-context')
        <p>اختار الطلاب المطلوبين فقط؛ الباقين ما بيتجهز ليهم قيد تلقائي.</p>
        <div class="academic-stack">@foreach($roster->getCollection()->where('state','current') as $p)<label><input type="checkbox" name="students[]" value="{{ $p->student_id }}"> {{ $p->full_name }}</label>@endforeach</div>
        <div class="academic-grid"><label class="academic-field">القرار<select name="mode"><option value="advance">ترفيع</option><option value="repeat">إعادة نفس الصف</option></select></label>
        <label class="academic-field">الفصل والسنة الجديدة<select name="destination" required><option value="">اختار الفصل والسنة</option>@foreach($targets->where('state','draft')->where('year','>',$year->name) as $dest)<option value="{{ $dest->id }}">{{ $dest->year }} · {{ $dest->branch }} · {{ $dest->grade }} {{ $dest->name }}</option>@endforeach</select></label><button class="btn btn-outline">معاينة الكشف</button></div>
    </form></details>
    @endif
</section>
@if($review && !$section->archived)
<section class="card academic-panel" id="academic-review"><h2>طلاب يحتاجوا مراجعة</h2><p>القائمة من نفس الفرع والصف، وما فيها اختيار فصل تلقائي. راجع الطالب والفصل قبل تثبيت القيد.</p>
    <div class="academic-stack">@forelse($review as $student)<div class="academic-row"><strong>{{ $student->full_name }}</strong> <bdi>{{ $student->academic_code }}</bdi>
        <form class="academic-grid" method="post" action="{{ route('admin.academic.change','place') }}">@include('admin.academic-form-context')
            <input type="hidden" name="student" value="{{ $student->id }}"><label class="academic-field">بداية القيد<input type="date" name="starts_on" value="{{ $today }}" min="{{ $year->starts_on }}" max="{{ min($today, $year->ends_on) }}" required></label><button class="btn btn-outline">تثبيت القيد في {{ $section->name }}</button>
        </form></div>@empty<p class="academic-quiet">ما في طلاب منتظرين مراجعة لهذا الصف.</p>@endforelse</div>
    @include('admin.academic-pages', ['pageList'=>$review])
</section>
@endif
@endif

@if($tab === 'teaching' && $section)
<section class="card academic-panel" id="academic-teaching">
    <h2>مواد {{ $section->grade }} · {{ $section->name }}</h2>
    <p>المواد تُجهّز للصف؛ المعلمون يُختاروا لكل فصل. ممكن أكتر من معلم لنفس المادة.</p>
    @if($step !== 'assignments')
    <div class="academic-actions">@foreach($subjects as $subject)<span class="academic-label">{{ $subject->name }}</span>@endforeach</div>
    @if($year->state !== 'closed' && !$section->archived)
    <details class="academic-details" id="academic-add-subject"><summary>إضافة مادة للصف</summary>
        <form method="post" class="academic-grid" action="{{ route('admin.academic.change','subject') }}">@include('admin.academic-form-context')
            <label class="academic-field">اسم المادة<input name="name" maxlength="120" list="academic-subject-names" required></label>
            <datalist id="academic-subject-names">@foreach($catalog as $name)<option value="{{ $name }}">@endforeach</datalist><button class="btn btn-outline">حفظ المادة</button>
        </form>
    </details>
    @endif
    @endif
    @if($step !== 'subjects')
    @if($year->state !== 'closed' && !$section->archived)
    @if($subjects->isNotEmpty() && $teachers->isNotEmpty())
    <details class="academic-details" id="academic-assign" @if($errors->hasAny(['employee', 'subject', 'starts_on', 'ends_before'])) open @endif><summary>إسناد معلم للمادة</summary>
        <p>الإسناد يظهر في مساحة المعلم خلال تواريخه وفي السنة المفعّلة، بحساب المعلم المرتبط بنفس ملف الموظف.</p>
        <form method="post" class="academic-grid academic-assignment-form" action="{{ route('admin.academic.change','assign') }}">@include('admin.academic-form-context')
            <label class="academic-field">المادة<select name="subject" required><option value="">اختار المادة</option>@foreach($subjects as $subject)<option value="{{ $subject->id }}" @selected((int) old('subject') === (int) $subject->id)>{{ $subject->name }}</option>@endforeach</select></label>
            <label class="academic-field">المعلم<select name="employee" required><option value="">اختار المعلم</option>@foreach($teachers as $teacher)<option value="{{ $teacher->id }}" @selected((int) old('employee') === (int) $teacher->id)>{{ $teacher->full_name }} · {{ $teacher->employee_code }}</option>@endforeach</select></label>
            <label class="academic-field">بداية الإسناد<input type="date" name="starts_on" value="{{ old('starts_on', max($today, $year->starts_on)) }}" required></label>
            <label class="academic-field">أول يوم بدون إسناد<input type="date" name="ends_before" value="{{ old('ends_before', \Carbon\CarbonImmutable::parse($year->ends_on)->addDay()->toDateString()) }}" required></label>
            <div class="academic-assignment-footer"><button class="btn">حفظ الإسناد</button></div>
        </form>
    </details>
    @endif
    @if($access['global'] && $otherTeachers->isNotEmpty())
    <details class="academic-details" id="academic-cross-teacher"><summary>إتاحة معلم من فرع تاني</summary><p>نفس ملف المعلم. الإتاحة للإسناد فقط وما بتغيّر الدخول أو الرواتب.</p>
        <form method="post" class="academic-grid" action="{{ route('admin.academic.change','teacher-branch') }}">@include('admin.academic-form-context')
            <label class="academic-field">المعلم<select name="employee" required><option value="">اختار المعلم</option>@foreach($otherTeachers as $teacher)<option value="{{ $teacher->id }}">{{ $teacher->full_name }} · {{ $teacher->employee_code }} · {{ $teacher->branch }}</option>@endforeach</select></label><button class="btn btn-outline">إتاحة للفرع ده</button>
        </form>
    </details>
    @endif
    @endif
    <div class="academic-stack">
        @forelse($assignments as $a)<div class="academic-row"><strong>{{ $a->subject }} · {{ $a->full_name }}</strong><p>من <bdi>{{ $a->starts_on }}</bdi> لحد قبل <bdi>{{ $a->ends_before }}</bdi></p>
        @if(!$a->has_teacher_login)<p class="academic-note">ما في حساب معلم مرتبط بملف الموظف ده. الإسناد محفوظ، لكنه ما حيظهر في التطبيق بحساب تاني.</p>@endif
        @if($year->state !== 'closed' && $a->ends_before > $today)<details class="academic-details"><summary>إنهاء الإسناد بتاريخ</summary><form method="post" class="academic-grid" action="{{ route('admin.academic.change','end-assignment') }}">@include('admin.academic-form-context')
            <input type="hidden" name="assignment" value="{{ $a->id }}"><label class="academic-field">أول يوم بدون إسناد<input type="date" name="ends_before" min="{{ $today }}" required></label><button class="btn btn-outline">حفظ تاريخ الانتهاء</button>
        </form></details>@endif</div>@empty<p class="academic-quiet">لسه ما في إسناد لهذا الفصل.</p>@endforelse
    </div>
    @include('admin.academic-pages', ['pageList'=>$assignments])
    @endif
</section>
@endif
@if($step && $tab !== 'roster')
    @php($stepIndex = array_search($step, array_keys($stepLabels), true))
    <div class="academic-step-footer">
        @if($stepIndex > 0)<a class="btn btn-outline" href="{{ $stepUrl(array_keys($stepLabels)[$stepIndex-1]) }}">السابق: {{ array_values($stepLabels)[$stepIndex-1] }}</a>@endif
        @if($stepIndex < count($stepLabels)-1)
            @php($nextStep = array_keys($stepLabels)[$stepIndex+1])
            @if(!in_array($nextStep,['subjects','assignments']) || $access['teach'])<a class="btn" href="{{ $stepUrl($nextStep) }}">التالي: {{ $stepLabels[$nextStep] }}</a>@endif
        @endif
    </div>
    </div></div>
@endif

</div>
<script>
{const scope = document.getElementById('academic-scope'); scope.querySelectorAll('[data-reset]').forEach(select => select.addEventListener('change', () => select.dataset.reset.split(',').forEach(name => { if(scope.elements[name]) scope.elements[name].value = ''; })));}
</script>
@endsection
