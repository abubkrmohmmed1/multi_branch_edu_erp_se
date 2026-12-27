<?php

namespace App\Services\Academics;

use App\Services\AuditLogger;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class AcademicResults
{
    public const STATES = ['draft' => 'مسودة، ما منشورة', 'submitted' => 'بانتظار المراجعة', 'approved' => 'معتمد، ما منشور', 'published' => 'منشور'];

    public function __construct(private Enrollment $enrollment, private ResultScope $scope, private AcademicResultMarks $marks, private ExamRounds $rounds) {}

    private function assessments(object $pair): Builder
    {
        return DB::table('academic_result_assessments as a')
            ->join('academic_exam_rounds as r', 'r.id', '=', 'a.round_id')
            ->join('academic_periods as p', fn ($j) => $j->on('p.id', '=', 'r.period_id')->where('p.branch_year_id', $pair->branch_year_id))
            ->where(['a.section_id' => $pair->section_id, 'a.grade_subject_id' => $pair->subject_id]);
    }

    private function selected(object $pair, int $id): object
    {
        $assessment = $this->assessments($pair)->where('a.id', $id)->first(['a.*', 'p.name as period', 'r.name as round']) ?? abort(404);
        $assessment->max_score = ResultScore::display((int) $assessment->max_hundredths);

        return $assessment;
    }

    private function teacherRounds(object $pair): Builder
    {
        return $this->scope->rounds($pair)->join('academic_exam_round_subjects as plan', 'plan.round_id', '=', 'r.id')
            ->where(['plan.section_id' => $pair->section_id, 'plan.grade_subject_id' => $pair->subject_id]);
    }

    public function teacherIndex(object $actor, int $section, int $subject): array
    {
        $pair = $this->scope->teacher($actor, $section, $subject);
        $rounds = $this->teacherRounds($pair)->where('r.starts_on', '<=', Enrollment::today())->whereNull('r.published_at')->orderByDesc('r.starts_on')
            ->get(['r.id', 'r.name', 'r.starts_on', 'r.ends_on', 'p.name as period']);
        $items = $this->assessments($pair)->orderByDesc('a.assessed_on')->orderByDesc('a.id')->limit(150)
            ->get(['a.id', 'a.title', 'a.state', 'a.assessed_on', 'a.max_hundredths', 'p.name as period', 'r.name as round'])
            ->map(function ($a) {
                $a->max_score = ResultScore::display((int) $a->max_hundredths);
                unset($a->max_hundredths);

                return $a;
            });
        $sources = DB::table('academic_teacher_items as t')->leftJoin('academic_result_assessments as a', 'a.source_item_id', '=', 't.id')
            ->where(['t.section_id' => $section, 't.grade_subject_id' => $subject, 't.kind' => 'exams'])
            ->whereNull('a.id')->orderByDesc('t.id')->limit(50)->get(['t.id', 't.title', 't.scheduled_on', 't.max_score']);
        $today = Enrollment::today();

        return compact('pair', 'rounds', 'items', 'sources', 'today');
    }

    public function teacherSheet(object $actor, int $section, int $subject, int $id): array
    {
        $pair = $this->scope->teacher($actor, $section, $subject);

        return $this->sheet($pair, $id);
    }

    public function staffSheet(object $actor, int $section, int $subject, int $id): array
    {
        abort_unless($this->rounds->canManage($actor), 403);
        $pair = $this->scope->pair($section, $subject);
        $this->rounds->authorizeSection($actor, (int) $pair->branch_id, $section);

        return $this->sheet($pair, $id) + ['canReview' => $this->rounds->canReview($actor, (int) $pair->branch_id, $section)];
    }

    private function sheet(object $pair, int $id): array
    {
        $assessment = $this->selected($pair, $id);
        $students = $this->marks->sheet($pair, $assessment);
        $writable = $this->scope->writable($pair);

        return compact('pair', 'assessment', 'students', 'writable');
    }

    public function create(Request $request, object $actor, int $section, int $subject): int
    {
        return $this->enrollment->atomic(function () use ($request, $actor, $section, $subject): int {
            $pair = $this->scope->teacher($actor, $section, $subject);
            $data = $request->validate([
                'round_id' => 'required|integer|min:1', 'assessed_on' => 'required|date_format:Y-m-d',
                'title' => 'required_without:source_item_id|nullable|string|max:150', 'source_item_id' => 'nullable|integer|min:1',
            ]);
            $round = $this->teacherRounds($pair)->whereNull('r.published_at')->where('r.id', $data['round_id'])->first(['r.*', 'p.starts_on as period_start', 'p.ends_on as period_end']) ?? abort(404);
            if ($this->assessments($pair)->where('a.round_id', $round->id)->exists()) {
                throw ValidationException::withMessages(['round_id' => 'في كشف موجود للمادة دي في دورة الامتحانات المختارة.']);
            }
            $day = $data['assessed_on'];
            if ($day < max($round->starts_on, $round->period_start, $pair->starts_on) || $day > min($round->ends_on, $round->period_end, $pair->ends_on, Enrollment::today())) {
                throw ValidationException::withMessages(['assessed_on' => 'اختار تاريخ تقييم داخل دورة الامتحانات، وما يكون بعد اليوم.']);
            }
            $source = null;
            if (! empty($data['source_item_id'])) {
                $source = DB::table('academic_teacher_items')->where(['id' => $data['source_item_id'], 'section_id' => $section, 'grade_subject_id' => $subject, 'kind' => 'exams'])->first() ?? abort(404);
                if (DB::table('academic_result_assessments')->where('source_item_id', $source->id)->exists()) {
                    throw ValidationException::withMessages(['source_item_id' => 'ورقة الامتحان دي مرتبطة بكشف موجود.']);
                }
            }
            $max = ResultScore::hundredths($source?->max_score ?? $request->input('max_score'));
            if ($max === null || $max < 1 || $max > 100000) {
                throw ValidationException::withMessages(['max_score' => 'اكتب الدرجة العظمى أكبر من صفر ولحد 1000.']);
            }
            $id = DB::table('academic_result_assessments')->insertGetId([
                'round_id' => $round->id, 'section_id' => $section, 'grade_subject_id' => $subject, 'source_item_id' => $source?->id,
                'title' => $source?->title ?? $data['title'], 'assessed_on' => $day, 'max_hundredths' => $max,
                'created_by' => $actor->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->audit($request, $pair, $id, 'created', ['round_id' => (int) $round->id, 'source_item_id' => $source?->id]);

            return $id;
        });
    }

    public function save(Request $request, object $actor, int $section, int $subject, int $id): int
    {
        return $this->enrollment->atomic(function () use ($request, $actor, $section, $subject, $id): int {
            $pair = $this->scope->teacher($actor, $section, $subject);
            $assessment = $this->selected($pair, $id);
            abort_unless($assessment->state === 'draft', 409, 'الكشف ده مقفول للتعديل.');
            $revision = $this->revision($request, $assessment);
            $data = $request->validate(['marks' => 'required|array|max:300', 'marks.*.student_id' => 'required|integer|min:1|distinct',
                'marks.*.status' => 'required|in:scored,absent,clear']);
            // Preserve actual scalar score inputs for exact parsing, without accepting unknown payload fields.
            $marks = array_map(fn ($mark, $i) => $mark + ['score' => $request->input("marks.$i.score")], $data['marks'], array_keys($data['marks']));
            $changes = $this->marks->save($pair, $assessment, (int) $actor->id, $marks);
            if ($changes !== []) {
                DB::table('academic_result_assessments')->where('id', $id)->update(['revision' => ++$revision, 'updated_at' => now()]);
                $this->audit($request, $pair, $id, 'marks_saved', ['changed_count' => count($changes)]);
            }

            return $revision;
        });
    }

    public function submit(Request $request, object $actor, int $section, int $subject, int $id): void
    {
        $this->enrollment->atomic(function () use ($request, $actor, $section, $subject, $id): void {
            $pair = $this->scope->teacher($actor, $section, $subject);
            $assessment = $this->selected($pair, $id);
            abort_unless($assessment->state === 'draft', 409, 'الكشف ده ما مسودة قابلة للإرسال.');
            $revision = $this->revision($request, $assessment);
            $expected = $this->scope->roster($pair, $assessment->assessed_on)->pluck('p.id', 'en.id')->all();
            $graded = DB::table('academic_result_marks')->where('assessment_id', $id)->pluck('placement_id', 'enrollment_id')->all();
            ksort($expected);
            ksort($graded);
            if ($expected === [] || $expected != $graded) {
                throw ValidationException::withMessages(['marks' => 'لازم ترصد درجة أو غياب لكل طالب مقيد قبل إرسال الكشف. لو القيد اتعدل، راجع كشف الطلاب أول.']);
            }
            DB::table('academic_result_assessments')->where('id', $id)->update(['state' => 'submitted', 'revision' => $revision + 1, 'updated_at' => now()]);
            $this->audit($request, $pair, $id, 'submitted', ['student_count' => count($graded)]);
        });
    }

    public function review(Request $request, object $actor, int $section, int $subject, int $id, string $decision): string
    {
        return $this->enrollment->atomic(function () use ($request, $actor, $section, $subject, $id, $decision): string {
            abort_unless($this->rounds->canManage($actor), 403);
            $pair = $this->scope->pair($section, $subject);
            $this->rounds->authorize($actor, (int) $pair->branch_id);
            abort_unless($this->rounds->canReview($actor, (int) $pair->branch_id, $section), 403);
            abort_unless($this->scope->writable($pair), 403, 'السنة دي مقفولة للتعديل.');
            $a = $this->selected($pair, $id);
            $rev = $this->revision($request, $a);
            $note = null;
            if ($decision === 'return') {
                abort_unless(in_array($a->state, ['submitted', 'approved'], true), 409, 'ما ممكن ترجع الكشف بعد النشر.');
                $note = $request->validate(['note' => 'required|string|max:400'])['note'];
                $state = 'draft';
            } else {
                abort_unless($decision === 'approve' && $a->state === 'submitted', 409, 'الكشف ما في مرحلة المراجعة.');
                $state = 'approved';
            }
            DB::table('academic_result_assessments')->where('id', $id)->update(['state' => $state, 'revision' => $rev + 1, 'review_note' => $note, 'updated_at' => now()]);
            $this->audit($request, $pair, $id, $decision, ['before' => $a->state, 'after' => $state]);

            return $state;
        });
    }

    private function revision(Request $request, object $assessment): int
    {
        $rev = (int) $request->validate(['revision' => 'required|integer|min:0'])['revision'];
        if ($rev !== (int) $assessment->revision) {
            throw ValidationException::withMessages(['revision' => 'الكشف اتحدّث. افتحه تاني قبل الحفظ.']);
        }

        return $rev;
    }

    private function audit(Request $request, object $pair, int $id, string $action, array $payload): void
    {
        AuditLogger::logAction($request, 'academic_result_'.$action, 'academic_result_assessment', $id, $payload + [
            'section_id' => (int) $pair->section_id, 'grade_subject_id' => (int) $pair->subject_id,
        ], (int) $pair->branch_id);
    }
}
