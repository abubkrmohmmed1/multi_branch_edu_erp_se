@php
    use App\Services\Accounting\OtherRevenueCorrectionService;
    $isReclass = $kind === OtherRevenueCorrectionService::RECLASS;
@endphp
<form method="POST" action="{{ route('admin.other-revenue.correct', ['id' => $row->id]) }}">
    @csrf
    <input type="hidden" name="kind" value="{{ $kind }}">
    <input type="hidden" name="request_key" value="{{ \Illuminate\Support\Str::uuid() }}">
    <input type="hidden" name="expected_correction" value="{{ $lastCorrection->id ?? 0 }}">
    @if($isReclass)
        <div class="field" style="margin-bottom:8px;"><label for="correction-category">التصنيف الصحيح</label>
            <select id="correction-category" name="to_category_id" required>
                <option value="">اختر التصنيف</option>
                @foreach($categories as $category)
                    @if($category->is_active && !$category->is_external && (int) $category->id !== $currentCategory)
                        <option value="{{ $category->id }}">{{ $category->name }}</option>
                    @endif
                @endforeach
            </select>
        </div>
    @endif
    <div class="form-grid">
        <div class="field"><label for="correction-date-{{ $kind }}">تاريخ التصحيح (فترة مفتوحة)</label>
            <input class="revenue-correction-date" id="correction-date-{{ $kind }}" type="date" name="effective_on" min="{{ $lastCorrection->effective_on ?? $row->received_on }}" max="{{ now()->toDateString() }}" value="{{ now()->toDateString() }}" required></div>
        <div class="field"><label for="correction-reason-{{ $kind }}">سبب التصحيح</label>
            <input id="correction-reason-{{ $kind }}" type="text" name="reason" maxlength="255" required></div>
    </div>
    <label style="display:flex;align-items:flex-start;gap:8px;margin:10px 0;">
        <input type="checkbox" name="correct_without_refund" value="1" required><span>{{ $isReclass ? 'راجعت التصنيف. لا يوجد ردّ مبلغ أو تحويل أموال.' : 'تأكدت أن السند لا يثبت قبضاً حقيقياً منفصلاً، وأن هذا العكس ليس ردّاً لمبلغ.' }}</span>
    </label>
    <button type="submit" class="btn {{ $isReclass ? '' : 'btn-outline' }}">{{ $isReclass ? 'اعتماد تصحيح التصنيف' : 'اعتماد العكس المحاسبي' }}</button>
</form>
