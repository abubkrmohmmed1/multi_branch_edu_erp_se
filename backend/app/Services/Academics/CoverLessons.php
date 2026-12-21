<?php

namespace App\Services\Academics;

use App\Services\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class CoverLessons
{
    public function __construct(private Enrollment $enrollment, private CoverOccurrences $dates) {}

    private function scope(object $actor, int $slotId, string $day): array
    {
        $employee = $this->dates->teacher($actor);
        $slot = $this->dates->get($slotId, $day);
        $override = $this->dates->override($slotId, $day);
        abort_unless($override && (int) $override->effective_employee_id === $employee
            && $this->dates->eligibleBranch($employee, (int) $slot->branch_id), 404);
        $slot->subject = $override->subject;
        $slot->teacher = $override->teacher;

        return [$slot, $override];
    }

    private function key(object $override): array
    {
        return ['slot_id' => $override->slot_id, 'lesson_date' => $override->lesson_date, 'request_id' => $override->request_id];
    }

    public function sheet(object $actor, int $slotId, string $day): array
    {
        [$slot, $override] = $this->scope($actor, $slotId, $day);
        $lesson = DB::table('academic_cover_lesson_sessions as l')->leftJoin('employees as e', 'e.id', '=', 'l.actual_employee_id')
            ->where($this->key($override))->first(['l.title', 'l.notes', 'l.state', 'l.revision', 'e.full_name as actual_teacher']);
        $revision = (int) ($lesson?->revision ?? 0);
        $canMarkTaught = !$this->dates->future($slot);
        $date = $day;

        return compact('slot', 'override', 'lesson', 'revision', 'date', 'canMarkTaught');
    }

    public function record(Request $request, object $actor, int $slotId, string $day): void
    {
        $this->enrollment->atomic(function () use ($request, $actor, $slotId, $day): void {
            [$slot, $override] = $this->scope($actor, $slotId, $day);
            $d = $request->validate(['title' => 'required|string|max:160', 'notes' => 'nullable|string|max:1000', 'state' => 'required|in:planned,taught', 'revision' => 'required|integer|min:0']);
            $key = $this->key($override);
            $old = DB::table('academic_cover_lesson_sessions')->where($key)->first();
            if ((int) $d['revision'] !== (int) ($old?->revision ?? 0)) {
                $this->enrollment->fail('درس الحصة اتعدّل. افتحه تاني قبل الحفظ.');
            }
            if ($d['state'] === 'taught' && $this->dates->future($slot)) {
                $this->enrollment->fail('ممكن تجهز الدرس هسع، لكن سجّله كمقدّم بعد بداية الحصة.');
            }
            if ($old?->state === 'taught' && $d['state'] === 'planned') {
                $this->enrollment->fail('ما ممكن ترجع الحصة لمسودة بعد تسجيلها كمقدّمة.');
            }
            $values = ['title' => $d['title'], 'notes' => $d['notes'] ?? null, 'state' => $d['state'],
                'actual_employee_id' => $d['state'] === 'taught' ? $override->effective_employee_id : null,
                'recorded_by' => $actor->id, 'revision' => (int) $d['revision'] + 1, 'updated_at' => now()];
            if ($old) {
                DB::table('academic_cover_lesson_sessions')->where('id', $old->id)->update($values);
            } else {
                DB::table('academic_cover_lesson_sessions')->insert($key + $values + ['created_at' => now()]);
            }
            AuditLogger::logAction($request, 'academic_cover_lesson_recorded', 'academic_cover_request', (int) $override->request_id,
                ['slot_id' => $slotId, 'lesson_date' => $day, 'state' => $d['state'], 'effective_grade_subject_id' => (int) $override->effective_grade_subject_id], (int) $slot->branch_id);
        });
    }
}
