<?php

namespace App\Services\Academics;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class AcademicResultMarks
{
    public function __construct(private ResultScope $scope) {}

    public function sheet(object $pair, object $assessment): Collection
    {
        $saved = DB::table('academic_result_marks as rm')->join('academic_enrollments as en', 'en.id', '=', 'rm.enrollment_id')
            ->join('students as st', 'st.id', '=', 'en.student_id')->where('rm.assessment_id', $assessment->id);
        $fields = ['st.id as student_id', 'st.full_name', 'st.academic_code', 'rm.status', 'rm.score_hundredths'];
        if ($assessment->state === 'draft') {
            $students = $this->scope->roster($pair, $assessment->assessed_on)
                ->leftJoin('academic_result_marks as rm', fn ($j) => $j->on('rm.enrollment_id', '=', 'en.id')->where('rm.assessment_id', $assessment->id))
                ->orderBy('st.full_name')->orderBy('st.id')->get($fields);
            $moved = $saved->whereNotIn('en.student_id', $students->pluck('student_id'))->orderBy('st.full_name')->get($fields);
            $moved->each(fn ($row) => $row->outside_roster = true);
            $students = $students->concat($moved);
        } else {
            $students = $saved->orderBy('st.full_name')->orderBy('st.id')->get($fields);
        }

        return $students->map(function ($row) {
            $row->outside_roster ??= false;
            $row->score = $row->score_hundredths === null ? null : ResultScore::display((int) $row->score_hundredths);
            unset($row->score_hundredths);

            return $row;
        });
    }

    /** Called within the academic write guard, after permission and revision checks. */
    public function save(object $pair, object $assessment, int $actor, array $marks): array
    {
        $students = $this->scope->roster($pair, $assessment->assessed_on)
            ->whereIn('st.id', array_column($marks, 'student_id'))
            ->get(['st.id', 'p.id as placement_id', 'en.id as enrollment_id'])->keyBy('id');
        $changes = [];
        foreach ($marks as $index => $mark) {
            $student = $students->get((int) $mark['student_id']);
            $status = $mark['status'];
            if (!$student && $status === 'clear') {
                $student = DB::table('academic_result_marks as m')->join('academic_enrollments as en', 'en.id', '=', 'm.enrollment_id')
                    ->where(['m.assessment_id' => $assessment->id, 'en.student_id' => (int) $mark['student_id']])
                    ->first(['en.student_id as id', 'm.placement_id', 'm.enrollment_id']);
            }
            if (!$student) {
                throw ValidationException::withMessages(["marks.$index.student_id" => 'الطالب ما كان مقيد في الفصل في تاريخ التقييم.']);
            }
            $score = ResultScore::hundredths($mark['score'] ?? null);
            if (($status === 'scored' && ($score === null || $score > (int) $assessment->max_hundredths))
                || ($status !== 'scored' && ($mark['score'] ?? null) !== null)) {
                throw ValidationException::withMessages(["marks.$index.score" => 'اكتب درجة صحيحة بين صفر والدرجة العظمى، واتركها فارغة لو اخترت غائب أو مسح.']);
            }
            $keys = ['assessment_id' => $assessment->id, 'enrollment_id' => $student->enrollment_id];
            $before = DB::table('academic_result_marks')->where($keys)->first();
            if ($status === 'clear') {
                if ($before) {
                    DB::table('academic_result_marks')->where($keys)->delete();
                } else {
                    continue;
                }
            } elseif (!$before || $before->status !== $status || $before->score_hundredths !== $score || $before->placement_id !== $student->placement_id) {
                $fields = ['placement_id' => $student->placement_id, 'status' => $status, 'score_hundredths' => $score, 'recorded_by' => $actor, 'updated_at' => now()];
                if ($before) {
                    DB::table('academic_result_marks')->where($keys)->update($fields);
                } else {
                    DB::table('academic_result_marks')->insert($keys + $fields + ['created_at' => now()]);
                }
            } else {
                continue;
            }
            $changes[] = ['student_id' => (int) $student->id, 'before_status' => $before?->status, 'after_status' => $status === 'clear' ? null : $status,
                'before_score' => $before?->score_hundredths, 'after_score' => $score];
        }

        return $changes;
    }
}
