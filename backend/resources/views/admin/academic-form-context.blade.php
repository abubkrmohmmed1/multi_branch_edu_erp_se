@csrf
<input type="hidden" name="branch_id" value="{{ $branch }}">
@if($yearId)<input type="hidden" name="year" value="{{ $yearId }}">@endif
@if($sectionId)<input type="hidden" name="section" value="{{ $sectionId }}">@endif
<input type="hidden" name="tab" value="{{ $tab }}">
