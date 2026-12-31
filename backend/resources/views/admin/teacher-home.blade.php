@extends('admin.layout')
@push('styles')@include('admin.partials.teacher-ui')@endpush
@section('header-tools')
    <a class="button" href="{{ route('admin.staff.password') }}">تغيير كلمة المرور</a>
@endsection
@section('content')
    <section class="hero teacher-home-hero" aria-labelledby="overview-heading">
        <h1 id="overview-heading">مساحة المعلم</h1>
        @if($workspace['sections'] === [])
            <p>{{ $workspace['attendance_duties'] !== [] ? 'ما عندك إسناد تدريس حالياً.' : 'لسه ما اتسند ليك أي فصل أو مادة' }}</p>
        @else
            <p>حصص اليوم والمهام الخاصة بفصولك وموادك المسندة في السنة النشطة.</p>
            <div class="stats">
                <div class="stat"><strong>{{ $workspace['overview']['section_count'] }}</strong>الفصول</div>
                <div class="stat"><strong>{{ $workspace['overview']['subject_assignment_count'] }}</strong>إسنادات المواد</div>
            </div>
        @endif
    </section>
    @if($todaySlots !== null)
        <section class="work-section" aria-labelledby="teacher-agenda-title" id="teacher-agenda">
            <h2 id="teacher-agenda-title">حصصي اليوم <bdi class="work-context">{{ $schoolDate }}</bdi></h2>
            <div class="teacher-agenda">
                @forelse($todaySlots as $slot)
                    <article class="card">
                        <h3>{{ $slot->effective_subject ?? $slot->subject }} · {{ $slot->grade }} {{ $slot->section }}</h3>
                        <p>{{ $slot->branch }} · الحصة {{ $slot->period_number }} · <bdi>{{ substr($slot->starts_at, 0, 5) }} - {{ substr($slot->ends_at, 0, 5) }}</bdi></p>
                        @if(isset($slot->request_id))
                            <p class="notice">تغطية أو تبديل مؤكد</p>
                            <a href="{{ route('admin.teacher.cover.lesson', ['slot' => $slot->slot_id, 'date' => $schoolDate]) }}">فتح درس الحصة</a>
                        @else
                            <a href="{{ route('admin.teacher.schedule.sheet', ['section' => $slot->section_id, 'subject' => $slot->grade_subject_id, 'slot' => $slot->slot_id, 'date' => $schoolDate]) }}">فتح درس الحصة</a>
                        @endif
                    </article>
                @empty
                    <p class="card">ما عندك حصص في جدول اليوم.</p>
                @endforelse
            </div>
        </section>
    @endif
    @if(array_key_exists('cover_inbox', $workspace) || $workspace['attendance_duties'] !== [])
        <section class="work-section" aria-labelledby="teacher-actions-title">
            <h2 id="teacher-actions-title">مهام اليوم</h2>
            <div class="work-grid">
                @if($workspace['attendance_duties'] !== [])
                    <x-work-card :href="route('admin.attendance-duty.index')" title="فتح فصول التحضير المكلّف بيها" description="حضّر الطلاب في فصول التكليف اليومي." />
                @endif
                @if(array_key_exists('cover_inbox', $workspace))
                    <x-work-card :href="route('admin.teacher.cover.index')" title="تغطية وتبديل الحصص" :description="$workspace['cover_inbox'] ? 'طلبات بانتظار ردك: '.$workspace['cover_inbox'] : 'اطلب تغطية أو تبديل، وتابع الردود.'" />
                @endif
            </div>
        </section>
    @endif
    @if($workspace['sections'] !== [])
        <h2 id="teacher-subjects-title">فصولي وموادي</h2>
        <div class="section-grid teacher-home-sections" aria-labelledby="teacher-subjects-title">
            @foreach($workspace['sections'] as $section)
                <section class="card" aria-labelledby="section-{{ $section['id'] }}">
                    <h3 id="section-{{ $section['id'] }}">{{ $section['grade'] }} · {{ $section['name'] }}</h3>
                    <p>{{ $section['branch'] }} · <bdi>{{ $section['school_year'] }}</bdi></p>
                    <div class="subject-grid">
                        @foreach($section['subjects'] as $subject)
                            @php($pair = ['section' => $section['id'], 'subject' => $subject['id']])
                            <section class="subject" aria-label="{{ $subject['name'] }}">
                                <strong>{{ $subject['name'] }}</strong>
                                <div class="teacher-tools">
                                    @if($workspace['tools']['learning'] ?? false)
                                        <x-work-card :href="route('admin.teacher.learning.index', $pair)" title="الدروس والواجبات المنشورة" />
                                    @endif
                                    @if($workspace['tools']['schedule'] ?? false)
                                        <x-work-card :href="route('admin.teacher.schedule.index', $pair)" title="الجدول ودرس الحصة" />
                                    @endif
                                    @if($workspace['tools']['roster'])
                                        <x-work-card :href="route('admin.teacher.roster', $pair)" title="كشف الطلاب" />
                                    @endif
                                    @if($workspace['tools']['results'] ?? false)
                                        <x-work-card :href="route('admin.teacher.results.index', $pair)" title="درجات المادة" />
                                    @endif
                                </div>
                                @if(array_intersect_key(array_filter($workspace['tools']), \App\Services\Academics\TeacherTools::LABELS))
                                    <details><summary>أدوات المادة</summary><div class="teacher-tools">
                                        @foreach(\App\Services\Academics\TeacherTools::LABELS as $kind => $label)
                                            @if($workspace['tools'][$kind] ?? false)
                                                <x-work-card :href="route('admin.teacher.tools.index', $pair + ['kind' => $kind])" :title="$label" />
                                            @endif
                                        @endforeach
                                    </div></details>
                                @endif
                            </section>
                        @endforeach
                    </div>
                </section>
            @endforeach
        </div>
    @endif
@endsection
