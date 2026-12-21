@extends('admin.teacher-layout')
@section('header-tools')
    <a class="button" href="{{ route('admin.staff.password') }}">تغيير كلمة المرور</a>
@endsection
@section('content')
    <section class="hero" aria-labelledby="overview-heading">
        <h1 id="overview-heading">نظرة عامة</h1>
        @if($workspace['sections'] === [])
            <p>{{ $workspace['attendance_duties'] !== [] ? 'ما عندك إسناد تدريس حالياً.' : 'لسه ما اتسند ليك أي فصل أو مادة' }}</p>
        @else
            <p>الفصول والمواد المسندة ليك في السنة النشطة.</p>
            <div class="stats">
                <div class="stat"><strong>{{ $workspace['overview']['section_count'] }}</strong>الفصول</div>
                <div class="stat"><strong>{{ $workspace['overview']['subject_assignment_count'] }}</strong>إسنادات المواد</div>
            </div>
        @endif
    </section>
    @if(array_key_exists('cover_inbox', $workspace))
        <section class="card" style="margin-bottom:16px"><h2>تغطية وتبديل الحصص</h2><p>اطلب تغطية، اتفق على التبديل، وتابع الردود في مكان واحد.</p>
            <a href="{{ route('admin.teacher.cover.index') }}">فتح تغطية وتبديل الحصص</a>
            @if($workspace['cover_inbox'])<p role="status">طلبات بانتظار ردك: {{ $workspace['cover_inbox'] }}</p>@endif
        </section>
    @endif
    @if($workspace['attendance_duties'] !== [])
        <section class="card" style="margin-bottom:16px"><h2>تكليف حضور اليوم</h2><p>عندك تكليف بالتحضير اليومي لفصل أو أكتر.</p>
            <a href="{{ route('admin.attendance-duty.index') }}">فتح فصول التحضير المكلّف بيها</a>
        </section>
    @endif
    @if($workspace['sections'] !== [])
        <h2>فصولي وموادي</h2>
        <div class="section-grid">
            @foreach($workspace['sections'] as $section)
                <section class="card" aria-labelledby="section-{{ $section['id'] }}">
                    <h3 id="section-{{ $section['id'] }}">{{ $section['grade'] }} · {{ $section['name'] }}</h3>
                    <p>{{ $section['branch'] }} · <bdi>{{ $section['school_year'] }}</bdi></p>
                    <div class="subject-grid">
                        @foreach($section['subjects'] as $subject)
                            <div class="subject">
                                <strong>{{ $subject['name'] }}</strong>
                                @if($workspace['tools']['roster'])
                                    <div><a href="{{ route('admin.teacher.roster', ['section' => $section['id'], 'subject' => $subject['id']]) }}" aria-label="كشف الطلاب: {{ $section['grade'] }} {{ $section['name'] }}، {{ $subject['name'] }}">كشف الطلاب</a></div>
                                @endif
                                @foreach(\App\Services\Academics\TeacherTools::LABELS as $kind => $label)
                                    @if($workspace['tools'][$kind] ?? false)
                                        <div><a href="{{ route('admin.teacher.tools.index', ['section' => $section['id'], 'subject' => $subject['id'], 'kind' => $kind]) }}" aria-label="{{ $label }}: {{ $section['grade'] }} {{ $section['name'] }}، {{ $subject['name'] }}">{{ $label }}</a></div>
                                    @endif
                                @endforeach
                                @if($workspace['tools']['learning'] ?? false)
                                    <div><a href="{{ route('admin.teacher.learning.index', ['section' => $section['id'], 'subject' => $subject['id']]) }}" aria-label="الدروس والواجبات: {{ $section['grade'] }} {{ $section['name'] }}، {{ $subject['name'] }}">الدروس والواجبات المنشورة</a></div>
                                @endif
                                @if($workspace['tools']['results'] ?? false)
                                    <div><a href="{{ route('admin.teacher.results.index', ['section' => $section['id'], 'subject' => $subject['id']]) }}" aria-label="درجات المادة: {{ $section['grade'] }} {{ $section['name'] }}، {{ $subject['name'] }}">درجات المادة</a></div>
                                @endif
                                @if($workspace['tools']['schedule'] ?? false)
                                    <div><a href="{{ route('admin.teacher.schedule.index', ['section' => $section['id'], 'subject' => $subject['id']]) }}" aria-label="الجدول ودرس الحصة: {{ $section['grade'] }} {{ $section['name'] }}، {{ $subject['name'] }}">الجدول ودرس الحصة</a></div>
                                @endif
                            </div>
                        @endforeach
                    </div>
                </section>
            @endforeach
        </div>
    @endif
@endsection
