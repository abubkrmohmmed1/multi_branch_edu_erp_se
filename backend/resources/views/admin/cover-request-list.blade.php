<ul class="people" aria-label="طلبات تغطية وتبديل الحصص">
@forelse($requests['data'] as $item)
    <li><div><strong>{{ $item['kind'] === 'cover' ? 'تغطية نفس المادة' : 'تبديل حصتين' }}</strong><p>{{ $item['from_teacher'] }} ← {{ $item['to_teacher'] }}</p>
        <p>{{ $item['first']->grade }} · {{ $item['first']->section }} · {{ $item['first']->subject }} · <bdi>{{ $item['first']->date }}</bdi></p>
        <p>{{ $item['expired'] ? 'فات وقت الحصة' : \App\Services\Academics\TeacherCover::STATES[$item['state']] }}</p></div>
        <a href="{{ route($detailRoute, ['id' => $item['id']]) }}" aria-label="عرض طلب {{ $item['kind'] === 'cover' ? 'التغطية' : 'التبديل' }} {{ $item['id'] }}">عرض الطلب</a></li>
@empty <li>لسه ما في طلبات.</li> @endforelse
</ul>
<nav class="roster-links" aria-label="صفحات الطلبات">
    @if($requests['prev_page_url'])<a href="{{ $requests['prev_page_url'] }}">السابق</a>@endif
    @if($requests['next_page_url'])<a href="{{ $requests['next_page_url'] }}">التالي</a>@endif
</nav>
