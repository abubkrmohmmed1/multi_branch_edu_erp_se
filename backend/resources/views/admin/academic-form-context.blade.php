@csrf
<input type="hidden" name="branch_id" value="{{ $branch }}">
@if($yearId)<input type="hidden" name="year" value="{{ $yearId }}">@endif
@if($sectionId)<input type="hidden" name="section" value="{{ $sectionId }}">@endif
<input type="hidden" name="tab" value="{{ $tab }}">
@if($step ?? null)<input type="hidden" name="step" value="{{ $step }}">@endif
@if(($selectedStage ?? null))<input type="hidden" name="stage_id" value="{{ $selectedStage->id }}">@endif
@if(($selectedGrade ?? null) && empty($omitGrade))<input type="hidden" name="grade_id" value="{{ $selectedGrade->id }}">@endif
