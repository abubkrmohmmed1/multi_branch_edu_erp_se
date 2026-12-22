@props(['href', 'title', 'description' => null, 'marker' => null, 'current' => null])
<a class="work-card" href="{{ $href }}" @if($current) aria-current="{{ $current }}" @endif>
    @if($marker !== null)<span class="work-card-marker" aria-hidden="true">{{ $marker }}</span>@endif
    <span class="work-card-title">{{ $title }}</span>
    @if($description)<span class="work-card-description">{{ $description }}</span>@endif
    <span class="work-card-chevron" aria-hidden="true">←</span>
</a>
