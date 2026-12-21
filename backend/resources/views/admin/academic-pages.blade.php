@if($pageList && ($pageList->previousPageUrl() || $pageList->nextPageUrl()))
<nav class="academic-actions pagination" aria-label="صفحات الكشف">
    @if($pageList->previousPageUrl())<a class="btn btn-outline" href="{{ $pageList->previousPageUrl() }}">السابق</a>@endif
    @if($pageList->nextPageUrl())<a class="btn btn-outline" href="{{ $pageList->nextPageUrl() }}">التالي</a>@endif
</nav>
@endif
