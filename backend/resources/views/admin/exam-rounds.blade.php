@extends('admin.layout')
@push('styles')@include('admin.partials.teacher-ui')@endpush
@section('brand', 'شؤون المدرسة')
@section('title', 'دورات الامتحانات والنتائج')
@section('header-tools')<a href="{{ route('admin.teacher.home') }}" class="button">لوحة الإدارة</a>@endsection
@section('content')
    <style>
        .round-filter{display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:12px;margin-bottom:14px}
        .round-filter form{display:grid;gap:5px}.round-space{margin-top:14px}.round-checks{display:grid;gap:10px;padding:10px 0}
        .round-checks fieldset{border:1px solid var(--line);border-radius:10px;padding:8px 12px}.round-checks fieldset div{display:flex;flex-wrap:wrap;gap:8px 16px}
        .check-line{display:flex;align-items:center;gap:8px;width:fit-content}.check-line input{width:auto;min-width:1.1rem;min-height:1.1rem;margin:0}
        .round-table .people li{align-items:center}.round-table .people div{min-width:0}.round-table .people a{flex:none}
    </style>
    <section class="hero"><h1>دورات الامتحانات والنتائج</h1><p>جهّز دورة للامتحانات الفعلية، اعتمد كشوف المواد، وبعدها انشر نتائج الدورة كاملة في الوقت المناسب.</p></section>
    <section class="card round-filter" aria-label="اختيار دورة الامتحانات">
        @if($branches->count() > 1)<form action="{{ route('admin.academic-results.index') }}">
            <label>الفرع<select name="branch">@foreach($branches as $option)<option value="{{ $option->id }}" @selected((int)$option->id === $branch)>{{ $option->name }}</option>@endforeach</select></label>
            <button class="button">عرض الفرع</button>
        </form>@endif
        @if($year)<form action="{{ route('admin.academic-results.index') }}"><input type="hidden" name="branch" value="{{ $branch }}">
            <label>السنة الدراسية<select name="year">@foreach($years as $option)<option value="{{ $option->id }}" @selected($option->id === $year->id)>{{ $option->name }}</option>@endforeach</select></label>
            <button class="button">عرض السنة</button>
        </form>@endif
        @if($round)<form action="{{ route('admin.academic-results.index') }}"><input type="hidden" name="branch" value="{{ $branch }}"><input type="hidden" name="year" value="{{ $year->id }}">
            <label>الدورة<select name="round">@foreach($rounds as $option)<option value="{{ $option->id }}" @selected($option->id === $round->id)>{{ $option->name }}</option>@endforeach</select></label>
            <button class="button">عرض الدورة</button>
        </form>
        <form action="{{ route('admin.academic-results.index') }}"><input type="hidden" name="branch" value="{{ $branch }}"><input type="hidden" name="year" value="{{ $year->id }}"><input type="hidden" name="round" value="{{ $round->id }}">
            <label>تصفية الكشوف حسب الفصل<select name="section"><option value="">كل الفصول</option>@foreach($sections as $option)<option value="{{ $option->id }}" @selected($option->id === $section?->id)>{{ $option->grade }} · {{ $option->name }}</option>@endforeach</select></label>
            <button class="button">عرض الكشوف</button>
        </form>@endif
    </section>
    @if(session('teacher_notice'))<p class="notice" role="status">{{ session('teacher_notice') }}</p>@endif
    @if($errors->any())<ul class="errors" role="alert">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>@endif
    @if($enforced && $problems !== [])<ul class="errors" role="alert">@foreach($problems as $problem)<li>{{ $problem }}</li>@endforeach</ul>@endif
    @if($enforced && !$canPlan)<p class="notice">{{ $scoped ? 'بتشوف كشوف الفصول المسندة ليك بس.' : 'متابعة فقط. اعتماد الكشوف من مشرف الفصل.' }} إنشاء الدورة ونشر النتائج من مكتب الامتحانات.</p>@endif
    @if($round)
        @if($planned->isNotEmpty())<section class="card round-space" aria-label="طلاب ومواد الدورة"><h2>طلاب ومواد الدورة</h2>
            <ul class="people">@foreach($planned->groupBy('section_id') as $sectionKey => $rows)<li><div><strong>{{ $rows->first()['grade'] }} · {{ $rows->first()['section'] }}</strong><p>{{ $rows->pluck('subject')->implode('، ') }}</p></div>
                <a href="{{ route('admin.academic-results.students', ['round' => $round->id, 'section' => $sectionKey]) }}">قائمة الطلاب</a></li>@endforeach</ul>
        </section>@endif
        <div class="tool-grid round-space">
            <section class="card round-table"><h2>{{ $round->name }}</h2><p>{{ $round->period }} · <bdi>{{ $round->starts_on }}</bdi> إلى <bdi>{{ $round->ends_on }}</bdi></p>
                <ul class="people" aria-label="كشوف المواد">@forelse($assessments as $a)
                    <li><div><strong>{{ $a->grade }} · {{ $a->section }} · {{ $a->subject }}</strong><p>{{ $a->title }} · {{ \App\Services\Academics\AcademicResults::STATES[$a->state] }}</p></div>
                        <a href="{{ route('admin.academic-results.sheet', ['section' => $a->section_id, 'subject' => $a->grade_subject_id, 'assessment' => $a->id]) }}" aria-label="فتح كشف {{ $a->grade }} {{ $a->section }}، {{ $a->subject }}">فتح الكشف</a></li>
                @empty <li>لسه ما في كشوف للفصول المعروضة.</li> @endforelse</ul>{{ $assessments->links('pagination::simple-tailwind') }}
            </section>
            <section class="card"><h2>{{ $canPlan ? 'نشر الدورة كاملة' : 'حالة الكشوف' }}</h2>
                @if($round->published_at)
                    <p class="notice">النتائج منشورة للطلاب وأولياء الأمور المرتبطين بيهم. عدد الكشوف: {{ $totalPlanned }}.</p>
                    @if($section && $planned->contains('section_id', $section->id))
                        <a href="{{ route('admin.academic-results.report', ['round' => $round->id, 'section' => $section->id]) }}">فتح تقرير الفصل القابل للطباعة</a>
                    @else <p>اختار فصل من القائمة لعرض تقريره القابل للطباعة.</p>@endif
                @else
                    <p>الكشوف المعتمدة: {{ $approved }} من {{ $totalPlanned }} في {{ $scoped ? 'فصولك' : 'كل فصول الدورة. النشر ما بيتأثر بتصفية الفصل' }}.</p>
                    @if($pending->isNotEmpty())<details class="round-space"><summary>الكشوف المتبقية</summary><ul>@foreach($pending as $p)
                        <li>{{ $p['grade'] }} · {{ $p['section'] }} · {{ $p['subject'] }}: {{ \App\Services\Academics\AcademicResults::STATES[$p['state']] ?? 'لسه ما اتفتح كشف' }}</li>
                    @endforeach</ul></details>@endif
                    @if($canPublish)
                        <form action="{{ route('admin.academic-results.publish', ['round' => $round->id]) }}" method="post" class="stack">@csrf
                            <input type="hidden" name="revision" value="{{ $round->revision }}"><label class="check-line"><input type="checkbox" required name="confirm" value="1"> جاهز أعرض كل كشوف الدورة للطلاب وأولياء أمورهم</label>
                            <button class="button primary">نشر نتائج الدورة كاملة</button>
                        </form>
                    @elseif($canPlan) <p class="round-space">زر النشر بيفتح بعد اعتماد كل الكشوف المخطط ليها.</p>@endif
                @endif
            </section>
        </div>
        @if($canCreate && !$round->published_at)
            <details class="card round-space" @if($errors->has('subjects')) open @endif><summary>تعديل المواد والفصول المخطط ليها</summary><p>ما ممكن تشيل مادة بدأ فيها الرصد. النشر بيشمل القائمة كلها.</p>
                <form action="{{ route('admin.academic-results.plan', ['round' => $round->id]) }}" method="post" class="stack">@csrf
                    <input type="hidden" name="revision" value="{{ $round->revision }}">
                    @include('admin.exam-round-subjects', ['selectChoices' => $choices->concat($planned)->unique('key'), 'checkedSubjects' => $planned->pluck('key')->all()])
                    <button class="button">حفظ خطة الدورة</button>
                </form>
            </details>
        @endif
    @else <section class="card"><p>لسه ما في دورة امتحانات في السنة المختارة.</p></section>@endif
    @if($canCreate && $periods->isNotEmpty() && $choices->isNotEmpty())
        <details class="card round-space" @if(!$round || $errors->has('name') || $errors->has('starts_on')) open @endif><summary>تجهيز دورة امتحانات جديدة</summary>
            <p>حدّد الفصول والمواد الداخلة في الدورة. كل كشف مخطط ليه لازم يتعمد قبل إعلان النتائج.</p>
            <form action="{{ route('admin.academic-results.create') }}" method="post" class="stack">@csrf
                <div class="form-row"><label>اسم الدورة<input name="name" required maxlength="100" value="{{ old('name') }}"></label>
                    <label>الفترة الدراسية<select name="period_id" required>@foreach($periods as $period)<option value="{{ $period->id }}">{{ $period->name }}</option>@endforeach</select></label>
                    <label>أول يوم<input name="starts_on" type="date" required value="{{ old('starts_on') }}"></label><label>آخر يوم<input name="ends_on" type="date" required value="{{ old('ends_on') }}"></label>
                </div>
                @include('admin.exam-round-subjects', ['selectChoices' => $choices, 'checkedSubjects' => $enforced ? $choices->pluck('key')->all() : []])
                <button class="button primary">تجهيز الدورة</button>
            </form>
        </details>
    @elseif($canCreate)<p class="round-space">جهّز الفترات الدراسية وفصول ومواد السنة أولاً من شاشة القيد والفصول.</p>@endif
@endsection
