@if($pager->previousPageUrl() || $pager->nextPageUrl())
<nav class="action-row" style="padding:12px 18px;" aria-label="{{ $label }}">
    @if($pager->previousPageUrl())<a class="btn btn-outline btn-sm" href="{{ $pager->previousPageUrl() }}">السابق</a>@endif
    @if($pager->nextPageUrl())<a class="btn btn-outline btn-sm" href="{{ $pager->nextPageUrl() }}">التالي</a>@endif
</nav>
@endif
