@extends('admin.layout')
@section('title', 'القيد والفصول')
@section('content')
<style>
.academic-shell{max-width:1060px}.academic-head{padding:20px 22px;background:linear-gradient(120deg,var(--surface-2,#f1f5ef),var(--surface,#fff));margin-bottom:12px}
.academic-shell h1,.academic-shell h2,.academic-shell h3{margin:0 0 8px}.academic-shell h1{font-size:clamp(23px,3vw,32px)}.academic-shell h2{font-size:19px}.academic-shell h3{font-size:16px}.academic-shell p{margin:4px 0 10px}
.academic-actions{display:flex;flex-wrap:wrap;align-items:center;gap:8px}.academic-tabs{margin:12px 0}.academic-tabs a[aria-current]{background:#205a44;color:#fff;border-color:#205a44}
.academic-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,220px),1fr));gap:10px;align-items:end}.academic-panel{margin-bottom:10px;padding:16px}.academic-field{display:block;font-weight:650;min-width:0}.academic-field input:not([type=checkbox]),.academic-field select{display:block;width:100%;max-width:100%;min-height:42px;margin-top:4px;padding:7px 9px;color:inherit;background:var(--surface,#fff);border:1px solid var(--border);border-radius:8px;font:inherit}
.academic-shell .btn{min-height:40px;line-height:1.5;white-space:normal}.academic-stack{display:grid;gap:8px;margin:8px 0}.academic-row{border:1px solid var(--border);border-radius:10px;padding:10px 12px;min-width:0}.academic-row p{margin:3px 0}.academic-details{margin:10px 0;padding:10px 12px;border:1px solid var(--border);border-radius:10px}.academic-details summary{cursor:pointer;font-weight:700}.academic-details form{margin-top:8px}.academic-label{display:inline-block;border-radius:8px;background:var(--surface-2,#eef4ef);padding:4px 8px;font-size:13px}.academic-quiet{color:var(--muted,#4b6256)}.academic-note{border-inline-start:4px solid #478469;padding:8px 12px;background:var(--surface-2,#eef4ef);margin:8px 0 12px}.academic-shell .pagination{margin-top:8px}.academic-shell form{min-width:0}.academic-shell bdi{overflow-wrap:anywhere}
@media(max-width:600px){.academic-head,.academic-panel{padding:13px}.academic-grid{gap:8px}.academic-tabs{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:4px}.academic-tabs a{justify-content:center;text-align:center;padding:6px 4px;font-size:12px}.academic-shell input,.academic-shell select{font-size:16px}}
</style>
<div class="academic-shell" id="academic-workspace">
@php
 $link = ['branch_id' => $branch, 'year' => $yearId ?: null, 'section' => $sectionId ?: null];
 $states = ['draft'=>'تحت التجهيز', 'active'=>'السنة المفعّلة', 'closed'=>'مقفولة'];
 $placementStates = ['current'=>'قيد شغّال', 'planned'=>'مجهز للسنة الجاية', 'ended'=>'قيد سابق'];
 $today = \App\Services\Academics\Enrollment::today();
 $currentBranchName = $branches->firstWhere('id', $branch)?->name;
@endphp
<header class="card academic-head">
    <span class="section-tag">شؤون المدرسة</span>
    <h1>القيد والفصول</h1>
    <p>جهّز السنة لكل فرع، رتّب كشوف الفصول، واربط المواد بالمعلمين.</p>
    <div class="academic-actions"><span class="academic-label">{{ $currentBranchName }}</span>@if($year)<span class="academic-label"><bdi>{{ $year->name }}</bdi> · {{ $states[$year->state] }}</span>@endif</div>
</header>
<div class="card academic-panel">
    <form method="get" action="{{ route('admin.academic') }}" class="academic-grid" id="academic-scope">
        <input type="hidden" name="tab" value="{{ $tab }}">
        <label class="academic-field">الفرع <select name="branch_id" data-reset="year,section">@foreach($branches as $b)<option value="{{ $b->id }}" @selected((int) $b->id === $branch)>{{ $b->name }}</option>@endforeach</select></label>
        <label class="academic-field">السنة الدراسية <select name="year" data-reset="section"><option value="">السنة المفعّلة أو آخر سنة</option>@foreach($years as $y)<option value="{{ $y->id }}" @selected((int) $y->id === $yearId)>{{ $y->name }} · {{ $states[$y->state] }}</option>@endforeach</select></label>
        @if($tab !== 'setup')<label class="academic-field">الفصل <select name="section"><option value="">اختار الفصل</option>@foreach($sections as $s)<option value="{{ $s->id }}" @selected((int) $s->id === $sectionId)>{{ $s->grade }} · {{ $s->name }}{{ $s->archived ? ' (مؤرشف)' : '' }}</option>@endforeach</select></label>@endif
        <button class="btn btn-outline" type="submit">عرض</button>
    </form>
</div>
<nav class="academic-actions academic-tabs" aria-label="أقسام القيد والفصول">
    @foreach(['setup'=>'السنة والفصول', 'roster'=>'الطلاب والترفيع', 'teaching'=>'المواد والمعلمون'] as $page => $label)
        @if($page === 'setup' || ($page === 'roster' && $access['enroll']) || ($page === 'teaching' && $access['teach']))<a class="btn btn-outline" @if($tab === $page) aria-current="page" @endif href="{{ route('admin.academic', $link + ['tab'=>$page]) }}">{{ $label }}</a>@endif
    @endforeach
</nav>
@if($errors->any())<section class="card academic-panel" role="alert"><strong>راجع البيانات:</strong><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></section>@endif

@if($tab === 'setup')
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
        @if($access['settings'] && $year->state === 'draft')
        <details class="academic-details"><summary>تفعيل السنة لهذا الفرع</summary>
            <p>القيود المجهزة للسنة دي: {{ $plansCount }}. التفعيل يخص الفرع ده فقط. سنة الرسوم ما بتتغير هنا؛ راجعها في إعدادات المالية قبل إصدار فواتير السنة الجديدة.</p>
            <form class="academic-actions" method="post" action="{{ route('admin.academic.change','activate') }}">@include('admin.academic-form-context')
                <label><input type="checkbox" name="confirm" value="1" required> راجعت السنة والقيود المجهزة</label><button class="btn">تفعيل السنة</button>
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
@if($year)
<section class="card academic-panel" id="academic-sections-panel">
    <h2>الفصول</h2><p>الصف مستوى دراسي. الفصل مجموعة داخله، زي «الثالث أ».</p>
    <div class="academic-stack">
    @forelse($sections as $s)
        <div class="academic-row academic-actions"><strong>{{ $s->grade }} · {{ $s->name }}</strong>@if($s->archived)<span class="academic-label">مؤرشف</span>@endif
            @if($access['enroll'])<a class="btn btn-outline" href="{{ route('admin.academic', array_replace($link, ['section'=>$s->id, 'tab'=>'roster'])) }}">كشف الفصل</a>@endif
            @if($access['teach'])<a class="btn btn-outline" href="{{ route('admin.academic', array_replace($link, ['section'=>$s->id,'tab'=>'teaching'])) }}">إسناد المواد</a>@endif
            @if($access['settings'] && !$s->archived)
            <details class="academic-details"><summary>أرشفة</summary><form method="post" action="{{ route('admin.academic.change','archive') }}">@csrf<input type="hidden" name="branch_id" value="{{ $branch }}"><input type="hidden" name="year" value="{{ $yearId }}"><input type="hidden" name="section" value="{{ $s->id }}"><input type="hidden" name="tab" value="setup"><button class="btn btn-outline">أرشفة من غير حذف</button></form></details>
            @endif
        </div>
    @empty<p class="academic-quiet">أضف فصل للصف عشان يبدأ القيد.</p>@endforelse
    </div>
    @if($access['settings'] && $year->state !== 'closed')
    <details class="academic-details"><summary>إضافة فصل</summary>
        <form class="academic-grid" method="post" action="{{ route('admin.academic.change','section') }}">@include('admin.academic-form-context')
            <label class="academic-field">الصف<select name="grade_id" required><option value="">اختار الصف</option>@foreach($grades as $g)<option value="{{ $g->id }}">{{ $g->name }}</option>@endforeach</select></label>
            <label class="academic-field">اسم الفصل<input name="name" maxlength="48" placeholder="مثلاً: أ" required></label>
            <button class="btn btn-outline">حفظ الفصل</button>
        </form>
    </details>
    @endif
</section>
@endif
@endif

@if($tab !== 'setup' && !$section)<section class="card academic-panel"><h2>ما في فصول هنا لسه</h2><p>اختار سنة عندها فصول، أو ارجع لشاشة السنة والفصول.</p></section>@endif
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
    <div class="academic-actions">@foreach($subjects as $subject)<span class="academic-label">{{ $subject->name }}</span>@endforeach</div>
    @if($year->state !== 'closed' && !$section->archived)
    <details class="academic-details" id="academic-add-subject"><summary>إضافة مادة للصف</summary>
        <form method="post" class="academic-grid" action="{{ route('admin.academic.change','subject') }}">@include('admin.academic-form-context')
            <label class="academic-field">اسم المادة<input name="name" maxlength="120" list="academic-subject-names" required></label>
            <datalist id="academic-subject-names">@foreach($catalog as $name)<option value="{{ $name }}">@endforeach</datalist><button class="btn btn-outline">حفظ المادة</button>
        </form>
    </details>
    @if($subjects->isNotEmpty() && $teachers->isNotEmpty())
    <details class="academic-details" id="academic-assign"><summary>إسناد معلم للمادة</summary>
        <form method="post" class="academic-grid" action="{{ route('admin.academic.change','assign') }}">@include('admin.academic-form-context')
            <label class="academic-field">المادة<select name="subject" required><option value="">اختار المادة</option>@foreach($subjects as $subject)<option value="{{ $subject->id }}">{{ $subject->name }}</option>@endforeach</select></label>
            <label class="academic-field">المعلم<select name="employee" required><option value="">اختار المعلم</option>@foreach($teachers as $teacher)<option value="{{ $teacher->id }}">{{ $teacher->full_name }} · {{ $teacher->employee_code }}</option>@endforeach</select></label>
            <label class="academic-field">بداية الإسناد<input type="date" name="starts_on" value="{{ max($today,$year->starts_on) }}" required></label>
            <label class="academic-field">أول يوم بدون إسناد<input type="date" name="ends_before" value="{{ \Carbon\CarbonImmutable::parse($year->ends_on)->addDay()->toDateString() }}" required></label>
            <button class="btn btn-outline">حفظ الإسناد</button>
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
        @if($year->state !== 'closed' && $a->ends_before > $today)<details class="academic-details"><summary>إنهاء الإسناد بتاريخ</summary><form method="post" class="academic-grid" action="{{ route('admin.academic.change','end-assignment') }}">@include('admin.academic-form-context')
            <input type="hidden" name="assignment" value="{{ $a->id }}"><label class="academic-field">أول يوم بدون إسناد<input type="date" name="ends_before" min="{{ $today }}" required></label><button class="btn btn-outline">حفظ تاريخ الانتهاء</button>
        </form></details>@endif</div>@empty<p class="academic-quiet">لسه ما في إسناد لهذا الفصل.</p>@endforelse
    </div>
    @include('admin.academic-pages', ['pageList'=>$assignments])
</section>
@endif
</div>
<script>
{const scope = document.getElementById('academic-scope'); scope.querySelectorAll('[data-reset]').forEach(select => select.addEventListener('change', () => select.dataset.reset.split(',').forEach(name => { if(scope.elements[name]) scope.elements[name].value = ''; })));}
</script>
@endsection
