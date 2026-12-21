<form method="get" action="{{ $url }}" class="lesson-form">
    <label>تاريخ {{ \App\Services\Academics\AcademicSchedule::DAYS[$slot->weekday] }}<input type="date" name="date" onchange="const day = new Date(this.value + 'T00:00:00Z').getUTCDay(); this.setCustomValidity(!this.value || day === {{ $slot->weekday % 7 }} ? '' : 'اختار تاريخ نفس يوم الحصة.');" min="{{ max($slot->starts_on,$slot->assigned_from) }}" max="{{ $slot->latest_lesson_date }}" value="{{ $slot->latest_lesson_date }}" required></label>
    <button type="submit" class="button">فتح درس الحصة</button>
</form>
