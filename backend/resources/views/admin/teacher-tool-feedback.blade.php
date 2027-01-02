@if(isset($pages))
    @if($pages->previousPageUrl() || $pages->nextPageUrl())
        <nav class="roster-links" aria-label="التنقل بين الصفحات">
            @if($pages->previousPageUrl())<a href="{{ $pages->previousPageUrl() }}">السابق</a>@endif
            @if($pages->nextPageUrl())<a href="{{ $pages->nextPageUrl() }}">التالي</a>@endif
        </nav>
    @endif
@endif
