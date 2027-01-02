@extends('admin.layout')
@push('styles')@include('admin.partials.teacher-ui')@endpush
@section('title', 'درجات المادة')
@section('header-tools')<a href="{{ route('admin.teacher.home') }}" class="button">مساحة المعلم</a>@endsection
@section('content')
    @php($scope = ['section' => $pair->section_id, 'subject' => $pair->subject_id])
    <section class="hero"><h1>درجات المادة</h1><p>{{ $pair->grade }} · {{ $pair->section }} · {{ $pair->subject }} · {{ $pair->branch }} · <bdi>{{ $pair->school_year }}</bdi></p><p>كل كشف مربوط بدورة امتحانات، وبالطلاب المقيدين في تاريخ التقييم.</p></section>
    <div class="tool-grid">
        <section class="card" aria-labelledby="results-list"><h2 id="results-list">كشوف الدرجات</h2>
            @forelse($items as $item)
                <article class="saved-item"><h3><a href="{{ route('admin.teacher.results.sheet', $scope + ['assessment' => $item->id]) }}">{{ $item->title }}</a></h3>
                    <p>{{ $item->round }} · {{ $item->period }} · <bdi>{{ $item->assessed_on }}</bdi> · من <bdi>{{ $item->max_score }}</bdi> · {{ \App\Services\Academics\AcademicResults::STATES[$item->state] }}</p></article>
            @empty <p>لسه ما في كشف درجات للمادة دي.</p> @endforelse
        </section>
        <section class="card" aria-labelledby="create-result"><h2 id="create-result">كشف جديد</h2>
            @if($errors->any())<ul class="errors" role="alert">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>@endif
            @if($rounds->isEmpty())
                <p>إدارة الفرع لازم تجهّز دورة امتحانات قبل إنشاء الكشف.</p>
            @else
                <form action="{{ route('admin.teacher.results.create', $scope) }}" method="post" class="stack">@csrf
                    <label>دورة الامتحانات<select name="round_id" required><option value="">اختار الدورة</option>@foreach($rounds as $round)<option value="{{ $round->id }}" @selected((int)old('round_id') === (int)$round->id)>{{ $round->name }} · {{ $round->period }}</option>@endforeach</select></label>
                    <label>تاريخ التقييم<input type="date" name="assessed_on" max="{{ $today }}" value="{{ old('assessed_on', $today) }}" required></label>
                    @if($sources->isNotEmpty())<label>امتحان من مساحة المعلم (اختياري)<select name="source_item_id"><option value="">بدون ربط</option>@foreach($sources as $source)<option value="{{ $source->id }}" @selected((int)old('source_item_id') === (int)$source->id)>{{ $source->title }} ({{ $source->max_score }})</option>@endforeach</select></label>@endif
                    <label>عنوان التقييم (لو بدون ربط)<input name="title" maxlength="150" value="{{ old('title') }}"></label>
                    <label>الدرجة العظمى (لو بدون ربط)<input name="max_score" inputmode="decimal" maxlength="20" value="{{ old('max_score') }}"></label>
                    <button class="button primary">إنشاء كشف للرصد</button>
                </form>
            @endif
        </section>
    </div>
@endsection
