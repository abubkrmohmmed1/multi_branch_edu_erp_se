<section class="card academic-panel" id="academic-activation-panel">
    <span class="section-tag">الخطوة الأخيرة</span>
    <h2>راجع قبل تفعيل السنة</h2>
    <p>السنة المعروضة: <bdi>{{ $year?->name ?? 'غير محددة' }}</bdi> · الفرع: {{ $currentBranchName }}</p>
    <div class="academic-stack">
        <div class="academic-row">الفصول غير المؤرشفة: {{ $sections->where('archived', false)->count() }}</div>
        @if(($reviewState['unlinked_assignments'] ?? 0) > 0)<div class="academic-row">تنبيه: {{ $reviewState['unlinked_assignments'] }} إسناد بدون حساب معلم مرتبط. <a href="{{ $stepUrl('assignments') }}">راجع الإسنادات</a>.</div>@endif
        <div class="academic-row">القيود المجهزة لهذه السنة: {{ $plansCount }}. راجعها في الطلاب والترفيع.</div>
    </div>
    <p class="academic-note">التفعيل إجراء منفصل للفرع ده. لو في سنة سابقة، بتتقفل عند تفعيل الجديدة. بيتثبّت القيد المجهز بعد المراجعة، من غير ترفيع تلقائي لبقية الطلاب. سنة الرسوم ما بتتغير هنا.</p>
    @if($year?->state === 'active')
        <p class="academic-quiet" role="status">السنة دي مفعّلة للفرع.</p>
    @elseif(! $reviewState['eligible'])
        <p class="academic-quiet" role="status">{{ $reviewState['reason'] }}</p>
    @elseif($access['settings'])
        <form class="academic-actions" method="post" action="{{ route('admin.academic.change','activate') }}">@include('admin.academic-form-context')
            <label><input type="checkbox" name="confirm" value="1" required> راجعت السنة والقيود المجهزة</label><button class="btn">تفعيل السنة</button>
        </form>
    @endif
    @if($year?->state === 'active')
        <div class="academic-actions">
            @if(!empty($navVisibility['admissions']))<a class="btn btn-outline" href="{{ url('/admin/admissions') }}?branch_id={{ $branch }}">القيد والتسجيل</a>@endif
            @if(!empty($navVisibility['academic_schedule']))<a class="btn btn-outline" href="{{ route('admin.academic-schedule.index', ['branch'=>$branch, 'year'=>$yearId]) }}">الجدول والحضور</a>@endif
        </div>
    @endif
</section>
