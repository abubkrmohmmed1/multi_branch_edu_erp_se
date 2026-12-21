<div class="round-checks" aria-label="الفصول والمواد الداخلة في الدورة">
    @foreach($selectChoices->groupBy('section_id') as $group)
        <fieldset><legend>{{ $group->first()['grade'] }} · {{ $group->first()['section'] }}</legend><div>
            @foreach($group as $option)
                <label class="check-line"><input type="checkbox" name="subjects[]" value="{{ $option['key'] }}" @checked(in_array($option['key'], old('subjects', $checkedSubjects), true))> {{ $option['subject'] }}</label>
            @endforeach
        </div></fieldset>
    @endforeach
</div>
