<?php

namespace App\Services\Academics;

use App\Services\PermissionCatalog;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class TeacherTools
{
    public const LABELS = ['bank' => 'بنك الأسئلة', 'homework' => 'الواجبات', 'exams' => 'الامتحانات'];

    private const PERMISSIONS = ['bank' => 'questions.manage', 'homework' => 'courses.manage', 'exams' => 'exams.manage'];

    public function __construct(private TeacherWorkspace $workspace, private Enrollment $enrollment) {}

    public static function visibility(array $permissions, bool $assigned): array
    {
        $visible = [];
        foreach (self::PERMISSIONS as $kind => $permission) {
            $visible[$kind] = $assigned && self::allowed($kind, $permissions);
        }

        return $visible;
    }

    private static function allowed(string $kind, array $permissions): bool
    {
        return isset(self::PERMISSIONS[$kind]) && in_array(self::PERMISSIONS[$kind], $permissions, true)
            && match ($kind) {
                'bank' => PermissionCatalog::addonFeatures()['question_bank'] ?? false,
                'homework' => PermissionCatalog::addonFeatures()['courses'] ?? false,
                default => true,
            };
    }

    private function scope(object $user, int $section, int $subject, string $kind): array
    {
        abort_unless(isset(self::LABELS[$kind]), 404);
        abort_unless($user->role === 'teacher' && self::allowed($kind, PermissionCatalog::permissionsForRole($user->role)), 403);
        $query = $this->workspace->pair($user, $section, $subject);
        $pair = (clone $query)->first(['s.name as section', 'g.name as grade', 'm.name as subject', 'b.name as branch', 'y.ends_on as year_ends']);
        abort_unless($pair, 404);
        $pair->school_today = Enrollment::today();

        return [$query, $pair];
    }

    private function items(int $section, int $subject, string $kind, Builder $scope): Builder
    {
        return DB::table('academic_teacher_items')->where(['section_id' => $section, 'grade_subject_id' => $subject, 'kind' => $kind])
            ->whereExists((clone $scope)->selectRaw('1'));
    }

    public function list(object $user, int $section, int $subject, string $kind): array
    {
        [$scope, $pair] = $this->scope($user, $section, $subject, $kind);
        $items = $this->items($section, $subject, $kind, $scope)->orderByDesc('id')->simplePaginate(15,
            ['id', 'title', 'body', 'scheduled_on', 'max_score', 'duration_minutes', 'question_type', 'difficulty', 'answer_key']);

        return compact('pair', 'items', 'kind', 'section', 'subject');
    }

    public function create(Request $request, object $user, int $section, int $subject, string $kind): int
    {
        return $this->enrollment->atomic(function () use ($request, $user, $section, $subject, $kind): int {
            [, $pair] = $this->scope($user, $section, $subject, $kind);
            $rules = $kind === 'bank' ? [
                'body' => ['required', 'string', 'min:4', 'max:4000'],
                'question_type' => ['required', 'in:mcq,essay,true_false'],
                'difficulty' => ['required', 'in:easy,medium,hard'],
                'answer_key' => ['nullable', 'string', 'max:1000'],
            ] : [
                'title' => ['required', 'string', 'max:150'],
                'body' => ['nullable', 'string', 'max:4000'],
                'scheduled_on' => [$kind === 'homework' ? 'required' : 'nullable', 'date_format:Y-m-d', 'after_or_equal:'.Enrollment::today(), 'before_or_equal:'.$pair->year_ends],
                'max_score' => ['required', 'numeric', 'min:1', 'max:1000', 'decimal:0,2'],
            ];
            if ($kind === 'exams') {
                $rules['duration_minutes'] = ['required', 'integer', 'min:15', 'max:360'];
            }
            $data = $request->validate($rules);
            $id = DB::table('academic_teacher_items')->insertGetId($data + [
                'section_id' => $section, 'grade_subject_id' => $subject, 'kind' => $kind, 'created_by' => $user->id,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->audit($request, 'teacher_tool_created', $id, $section, $subject);

            return $id;
        });
    }

    public function exam(object $user, int $section, int $subject, int $exam): array
    {
        [$scope, $pair] = $this->scope($user, $section, $subject, 'exams');
        $record = $this->items($section, $subject, 'exams', $scope)->where('id', $exam)
            ->first(['id', 'title', 'body', 'scheduled_on', 'max_score', 'duration_minutes']) ?? abort(404);
        $questions = DB::table('academic_teacher_exam_questions')->where('exam_id', $exam)
            ->whereExists((clone $scope)->selectRaw('1'))->orderBy('id')->simplePaginate(20, ['id', 'body', 'question_type', 'answer_key', 'marks']);
        $canImport = self::allowed('bank', PermissionCatalog::permissionsForRole($user->role));
        $bank = $canImport ? $this->items($section, $subject, 'bank', $scope)->orderByDesc('id')->limit(50)->get(['id', 'body']) : collect();

        return compact('pair', 'record', 'questions', 'bank', 'section', 'subject');
    }

    public function addExamQuestion(Request $request, object $user, int $section, int $subject, int $exam): int
    {
        return $this->enrollment->atomic(function () use ($request, $user, $section, $subject, $exam): int {
            [$scope] = $this->scope($user, $section, $subject, 'exams');
            $record = $this->items($section, $subject, 'exams', $scope)->where('id', $exam)->first(['max_score']) ?? abort(404);
            $marks = $request->validate(['marks' => ['required', 'numeric', 'min:0.5', 'max:1000', 'decimal:0,2']])['marks'];
            $counted = DB::table('academic_teacher_exam_questions')->where('exam_id', $exam)->sum('marks');
            if ((int) round(((float) $counted + (float) $marks) * 100) > (int) round((float) $record->max_score * 100)) {
                throw \Illuminate\Validation\ValidationException::withMessages(['marks' => 'مجموع درجات الأسئلة ما ممكن يتجاوز درجة الامتحان.']);
            }
            if ($request->filled('bank_id')) {
                $this->scope($user, $section, $subject, 'bank');
                $bankId = $request->validate(['bank_id' => ['required', 'integer', 'min:1']])['bank_id'];
                $source = $this->items($section, $subject, 'bank', $scope)->where('id', $bankId)->first(['body', 'question_type', 'answer_key']) ?? abort(404);
                $data = (array) $source;
            } else {
                $data = $request->validate([
                    'body' => ['required', 'string', 'min:4', 'max:4000'],
                    'question_type' => ['required', 'in:mcq,essay,true_false,short_answer'],
                    'answer_key' => ['nullable', 'string', 'max:1000'],
                ]);
            }
            $question = DB::table('academic_teacher_exam_questions')->insertGetId($data + [
                'exam_id' => $exam, 'marks' => $marks, 'added_by' => $user->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->audit($request, 'teacher_exam_question_added', $exam, $section, $subject);

            return $question;
        });
    }

    private function audit(Request $request, string $action, int $id, int $section, int $subject): void
    {
        \App\Services\AuditLogger::logAction($request, $action, 'academic_teacher_item', $id, ['section_id' => $section, 'grade_subject_id' => $subject]);
    }
}
