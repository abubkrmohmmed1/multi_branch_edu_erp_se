<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\PermissionCatalog;
use App\Traits\EnforcesBranchIsolation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

class ExamController extends Controller
{
    use EnforcesBranchIsolation;

    public function index(Request $request): JsonResponse
    {
        $query = DB::table('exams')
            ->join('branches', 'exams.branch_id', '=', 'branches.id')
            ->leftJoin('exam_questions', 'exams.id', '=', 'exam_questions.exam_id')
            ->select(
                'exams.*',
                'branches.name as branch_name',
                DB::raw('COUNT(exam_questions.id) as questions_count')
            )
            ->groupBy('exams.id', 'branches.name');

        if ($branchId = $this->resolveScopedBranchId($request)) {
            $query->where('exams.branch_id', $branchId);
        }

        return response()->json(['data' => $query->orderByDesc('exams.id')->get()]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'branch_id' => ['required', 'integer', 'exists:branches,id'],
            'title' => ['required', 'string', 'max:150'],
            'subject_name' => ['nullable', 'string', 'max:100'],
            'academic_year' => ['nullable', 'string', 'max:16'],
            'grade_level' => ['required', 'string', 'max:80'],
            'exam_date' => ['nullable', 'date'],
            'duration_minutes' => ['nullable', 'integer', 'min:15', 'max:360'],
            'max_score' => ['nullable', 'numeric', 'min:10', 'max:1000'],
            'allow_exam_office_print' => ['nullable', 'boolean'],
            'teacher_notes' => ['nullable', 'string', 'max:1000'],
        ]);

        if ($deny = $this->assertBranchAccess($request, (int) $validated['branch_id'])) {
            return $deny;
        }

        $erpUser = $request->attributes->get('erp_user');
        $allowPrint = (bool) ($validated['allow_exam_office_print'] ?? false);

        $id = DB::table('exams')->insertGetId([
            'branch_id' => $validated['branch_id'],
            'title' => $validated['title'],
            'subject_name' => $validated['subject_name'] ?? null,
            'academic_year' => $validated['academic_year'] ?? '2026-2027',
            'grade_level' => $validated['grade_level'],
            'exam_date' => $validated['exam_date'] ?? null,
            'duration_minutes' => $validated['duration_minutes'] ?? 90,
            'max_score' => $validated['max_score'] ?? 100.00,
            'created_by_user_id' => $erpUser['id'] ?? null,
            'allow_exam_office_print' => $allowPrint,
            'teacher_notes' => $validated['teacher_notes'] ?? null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json([
            'id' => $id,
            'allow_exam_office_print' => $allowPrint,
            ...$validated,
        ], 201);
    }

    public function questions(Request $request, int $id): JsonResponse
    {
        $exam = $this->findExamWithBranch($id);
        if (!$exam) {
            return response()->json(['message' => 'الامتحان غير موجود.'], 404);
        }
        if ($deny = $this->assertBranchAccess($request, (int) $exam->branch_id)) {
            return $deny;
        }
        if ($deny = $this->assertPaperReadable($request, $exam)) {
            return $deny;
        }

        return response()->json([
            'exam' => $exam,
            'institution' => $this->institutionHeader(),
            'templates' => PermissionCatalog::QUESTION_TEMPLATES,
            'questions' => $this->loadExamQuestions($exam->id),
        ]);
    }

    public function addQuestion(Request $request, int $id): JsonResponse
    {
        $exam = DB::table('exams')->where('id', $id)->first();
        if (!$exam) {
            return response()->json(['message' => 'الامتحان غير موجود.'], 404);
        }
        if ($deny = $this->assertBranchAccess($request, (int) $exam->branch_id)) {
            return $deny;
        }

        $validated = $request->validate([
            'question_type' => ['required', 'in:mcq,true_false,short_answer,essay,matching'],
            'section_title' => ['nullable', 'string', 'max:120'],
            'question_text' => ['required', 'string', 'max:4000'],
            'options' => ['nullable', 'array'],
            'correct_answer' => ['nullable', 'string', 'max:1000'],
            'marks' => ['nullable', 'numeric', 'min:0.5', 'max:100'],
            'lines_count' => ['nullable', 'integer', 'min:1', 'max:15'],
            'question_order' => ['nullable', 'integer', 'min:1'],
        ]);

        $nextOrder = $validated['question_order']
            ?? ((int) DB::table('exam_questions')->where('exam_id', $exam->id)->max('question_order') + 1);

        $qId = DB::table('exam_questions')->insertGetId([
            'exam_id' => $exam->id,
            'branch_id' => $exam->branch_id,
            'question_order' => $nextOrder,
            'question_type' => $validated['question_type'],
            'section_title' => $validated['section_title'] ?? null,
            'question_text' => $validated['question_text'],
            'options' => isset($validated['options']) ? json_encode($validated['options'], JSON_UNESCAPED_UNICODE) : null,
            'correct_answer' => $validated['correct_answer'] ?? null,
            'marks' => $validated['marks'] ?? PermissionCatalog::QUESTION_TEMPLATES[$validated['question_type']]['default_marks'],
            'lines_count' => $validated['lines_count'] ?? 3,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json([
            'id' => $qId,
            'exam_id' => $exam->id,
            'question_order' => $nextOrder,
            'question_type' => $validated['question_type'],
            'message' => 'تم حفظ السؤال في ورقة الامتحان.',
        ], 201);
    }

    public function deleteQuestion(Request $request, int $id, int $questionId): JsonResponse
    {
        $exam = DB::table('exams')->where('id', $id)->first();
        if (!$exam) {
            return response()->json(['message' => 'الامتحان غير موجود.'], 404);
        }
        if ($deny = $this->assertBranchAccess($request, (int) $exam->branch_id)) {
            return $deny;
        }

        $deleted = DB::table('exam_questions')
            ->where('id', $questionId)
            ->where('exam_id', $exam->id)
            ->delete();

        if (!$deleted) {
            return response()->json(['message' => 'السؤال غير موجود.'], 404);
        }

        return response()->json(['message' => 'تم حذف السؤال من ورقة الامتحان.']);
    }

    public function importFromQuestionBank(Request $request, int $id): JsonResponse
    {
        $exam = DB::table('exams')->where('id', $id)->first();
        if (!$exam) {
            return response()->json(['message' => 'الامتحان غير موجود.'], 404);
        }
        if ($deny = $this->assertBranchAccess($request, (int) $exam->branch_id)) {
            return $deny;
        }

        $validated = $request->validate([
            'question_ids' => ['required', 'array', 'min:1'],
            'question_ids.*' => ['integer', 'exists:question_bank,id'],
            'marks' => ['nullable', 'numeric', 'min:0.5', 'max:100'],
        ]);

        $bankRows = DB::table('question_bank')
            ->where('branch_id', $exam->branch_id)
            ->whereIn('id', $validated['question_ids'])
            ->get();

        $order = (int) DB::table('exam_questions')->where('exam_id', $exam->id)->max('question_order');
        $imported = 0;

        foreach ($bankRows as $row) {
            $order++;
            DB::table('exam_questions')->insert([
                'exam_id' => $exam->id,
                'branch_id' => $exam->branch_id,
                'question_order' => $order,
                'question_type' => $row->question_type ?? 'essay',
                'section_title' => 'أسئلة مستوردة من بنك الأسئلة',
                'question_text' => $row->question_text,
                'options' => $row->options ?? null,
                'correct_answer' => $row->answer_key ?? null,
                'marks' => (float) ($validated['marks'] ?? 2),
                'lines_count' => 3,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $imported++;
        }

        return response()->json([
            'imported_count' => $imported,
            'message' => "تم استيراد {$imported} سؤالاً من بنك الأسئلة إلى ورقة الامتحان بنجاح.",
        ], 201);
    }

    public function togglePrintAccess(Request $request, int $id): JsonResponse
    {
        $exam = DB::table('exams')->where('id', $id)->first();
        if (!$exam) {
            return response()->json(['message' => 'الامتحان غير موجود.'], 404);
        }
        if ($deny = $this->assertBranchAccess($request, (int) $exam->branch_id)) {
            return $deny;
        }

        $validated = $request->validate([
            'allow_exam_office_print' => ['required', 'boolean'],
        ]);

        $allow = (bool) $validated['allow_exam_office_print'];
        DB::table('exams')->where('id', $exam->id)->update([
            'allow_exam_office_print' => $allow,
            'updated_at' => now(),
        ]);

        DB::table('audit_logs')->insert([
            'branch_id' => $exam->branch_id,
            'action' => 'exam_print_access_updated',
            'entity_type' => 'exam',
            'entity_id' => $exam->id,
            'payload' => json_encode(['allow_exam_office_print' => $allow], JSON_UNESCAPED_UNICODE),
            'created_at' => now(),
        ]);

        return response()->json([
            'exam_id' => $exam->id,
            'allow_exam_office_print' => $allow,
            'message' => $allow
                ? 'تم تمكين مكتب الامتحانات من طباعة وحفظ ورقة الامتحان.'
                : 'تم إغلاق صلاحية الطباعة والحفظ عن مكتب الامتحانات (مسودة لدى المعلم فقط).',
        ]);
    }

    public function paper(Request $request, int $id): JsonResponse|Response
    {
        $exam = $this->findExamWithBranch($id);
        if (!$exam) {
            return response()->json(['message' => 'الامتحان غير موجود.'], 404);
        }
        if ($deny = $this->assertBranchAccess($request, (int) $exam->branch_id)) {
            return $deny;
        }
        if ($deny = $this->assertPaperReadable($request, $exam)) {
            return $deny;
        }

        $erpUser = $request->attributes->get('erp_user');
        $canManage = in_array('exams.manage', $erpUser['permissions'] ?? [], true);
        $includeAnswers = $canManage && $request->boolean('include_answers');

        $institution = $this->institutionHeader();
        $questions = $this->loadExamQuestions($exam->id);
        $html = $this->buildPrintableExamHtml($exam, $institution, $questions, $includeAnswers);
        $filename = "exam-{$exam->id}.html";

        if ($request->input('format') === 'html') {
            return response($html, 200, [
                'Content-Type' => 'text/html; charset=UTF-8',
                'Content-Disposition' => 'attachment; filename="' . $filename . '"',
            ]);
        }

        return response()->json([
            'exam' => $exam,
            'institution' => $institution,
            'questions' => $questions,
            'filename' => $filename,
            'html' => $html,
        ]);
    }

    public function recordGrade(Request $request, int $id): JsonResponse
    {
        $exam = DB::table('exams')->where('id', $id)->first();
        if (!$exam) {
            return response()->json(['message' => 'الامتحان غير موجود.'], 404);
        }
        if ($deny = $this->assertBranchAccess($request, (int) $exam->branch_id)) {
            return $deny;
        }

        $validated = $request->validate([
            'student_id' => ['required', 'integer', 'exists:students,id'],
            'subject_name' => ['required', 'string', 'max:100'],
            'score' => ['required', 'numeric', 'min:0'],
        ]);

        $student = DB::table('students')->where('id', $validated['student_id'])->first();
        if (!$student || (int) $student->branch_id !== (int) $exam->branch_id) {
            return response()->json(['message' => 'الطالب المحدد لا ينتمي إلى فرع هذا الامتحان.'], 422);
        }

        if ((float) $validated['score'] > (float) $exam->max_score) {
            return response()->json([
                'message' => "الدرجة المرصودة تتجاوز الدرجة العظمى للامتحان ({$exam->max_score}).",
            ], 422);
        }

        $percent = ((float) $validated['score'] / (float) $exam->max_score) * 100;
        $letter = match (true) {
            $percent >= 90 => 'ممتاز',
            $percent >= 80 => 'جيد جداً',
            $percent >= 70 => 'جيد',
            $percent >= 50 => 'مقبول',
            default => 'راسب',
        };

        DB::table('exam_grades')->updateOrInsert(
            [
                'exam_id' => $exam->id,
                'student_id' => $validated['student_id'],
                'subject_name' => $validated['subject_name'],
            ],
            [
                'branch_id' => $exam->branch_id,
                'score' => $validated['score'],
                'grade_letter' => $letter,
                'created_at' => now(),
                'updated_at' => now(),
            ]
        );

        DB::table('audit_logs')->insert([
            'branch_id' => $exam->branch_id,
            'action' => 'exam_grade_recorded',
            'entity_type' => 'exam_grade',
            'entity_id' => $exam->id,
            'payload' => json_encode([
                'student_id' => $validated['student_id'],
                'subject' => $validated['subject_name'],
                'score' => $validated['score'],
            ], JSON_UNESCAPED_UNICODE),
            'created_at' => now(),
        ]);

        return response()->json([
            'exam_id' => $exam->id,
            'student_id' => $validated['student_id'],
            'subject_name' => $validated['subject_name'],
            'score' => (float) $validated['score'],
            'grade_letter' => $letter,
        ], 201);
    }

    public function certificate(Request $request, int $studentId): JsonResponse
    {
        $student = DB::table('students')
            ->join('branches', 'students.branch_id', '=', 'branches.id')
            ->select('students.*', 'branches.name as branch_name')
            ->where('students.id', $studentId)
            ->first();

        if (!$student) {
            return response()->json(['message' => 'الطالب غير موجود.'], 404);
        }
        if ($deny = $this->assertBranchAccess($request, (int) $student->branch_id)) {
            return $deny;
        }

        $grades = DB::table('exam_grades')
            ->join('exams', 'exam_grades.exam_id', '=', 'exams.id')
            ->select('exam_grades.subject_name', 'exam_grades.score', 'exam_grades.grade_letter', 'exams.max_score', 'exams.title as exam_title')
            ->where('exam_grades.student_id', $studentId)
            ->get();

        $totalScore = $grades->sum('score');
        $totalMax = $grades->sum('max_score');
        $averagePercent = $totalMax > 0 ? round(($totalScore / $totalMax) * 100, 2) : 0.0;

        return response()->json([
            'student' => [
                'id' => $student->id,
                'full_name' => $student->full_name,
                'academic_code' => $student->academic_code,
                'grade_level' => $student->grade_level,
                'branch_name' => $student->branch_name,
            ],
            'subjects' => $grades,
            'summary' => [
                'total_score' => $totalScore,
                'total_max' => $totalMax,
                'average_percent' => $averagePercent,
                'standing' => $averagePercent >= 50 ? 'ناجح' : 'يحتاج مراجعة',
            ],
        ]);
    }

    private function findExamWithBranch(int $id): ?object
    {
        return DB::table('exams')
            ->join('branches', 'exams.branch_id', '=', 'branches.id')
            ->select('exams.*', 'branches.name as branch_name')
            ->where('exams.id', $id)
            ->first();
    }

    private function assertPaperReadable(Request $request, object $exam): ?JsonResponse
    {
        $erpUser = $request->attributes->get('erp_user');
        $perms = $erpUser['permissions'] ?? [];
        if (in_array('exams.manage', $perms, true)) {
            return null;
        }
        if ((bool) $exam->allow_exam_office_print) {
            return null;
        }

        return response()->json([
            'message' => 'غير مصرح بالطباعة أو التحفظ: لم يقم أستاذ المادة بإتاحة هذا الامتحان لمكتب الامتحانات بعد.',
        ], 403);
    }

    private function institutionHeader(): array
    {
        $settings = DB::table('institution_settings')->first();
        return [
            'name' => $settings?->institution_name ?? 'المؤسسة التعليمية',
            'logo_url' => $settings?->logo_url ?? null,
            'exam_header_subtitle' => $settings?->exam_header_subtitle ?? 'إدارة الشؤون الأكاديمية ومكتب الامتحانات',
        ];
    }

    private function loadExamQuestions(int $examId): array
    {
        return DB::table('exam_questions')
            ->where('exam_id', $examId)
            ->orderBy('question_order')
            ->orderBy('id')
            ->get()
            ->map(function ($q) {
                $q->options = $q->options ? json_decode($q->options, true) : [];
                return $q;
            })
            ->all();
    }

    private function buildPrintableExamHtml(object $exam, array $institution, array $questions, bool $includeAnswers): string
    {
        $logoUrl = trim((string) ($institution['logo_url'] ?? ''));
        $safeLogo = '';
        if ($logoUrl !== '' && preg_match('/^(https?:\/\/|data:image\/(png|jpeg|jpg|webp|svg\+xml);base64,)/i', $logoUrl)) {
            $safeLogo = '<img src="' . htmlspecialchars($logoUrl, ENT_QUOTES, 'UTF-8') . '" alt="شعار المؤسسة" class="logo-img" />';
        } else {
            $safeLogo = '<div class="logo-badge">شعار المؤسسة</div>';
        }

        $instName = htmlspecialchars((string) $institution['name'], ENT_QUOTES, 'UTF-8');
        $instSub = htmlspecialchars((string) ($institution['exam_header_subtitle'] ?? ''), ENT_QUOTES, 'UTF-8');
        $branchName = htmlspecialchars((string) ($exam->branch_name ?? ''), ENT_QUOTES, 'UTF-8');
        $title = htmlspecialchars((string) $exam->title, ENT_QUOTES, 'UTF-8');
        $subject = htmlspecialchars((string) ($exam->subject_name ?? 'مادة عامة'), ENT_QUOTES, 'UTF-8');
        $grade = htmlspecialchars((string) $exam->grade_level, ENT_QUOTES, 'UTF-8');
        $year = htmlspecialchars((string) $exam->academic_year, ENT_QUOTES, 'UTF-8');
        $examDate = htmlspecialchars((string) ($exam->exam_date ?? '____ / ____ / ______'), ENT_QUOTES, 'UTF-8');
        $duration = (int) ($exam->duration_minutes ?? 90);
        $maxScore = htmlspecialchars((string) $exam->max_score, ENT_QUOTES, 'UTF-8');
        $teacherNotes = htmlspecialchars((string) ($exam->teacher_notes ?? ''), ENT_QUOTES, 'UTF-8');

        $questionsHtml = '';
        $lastSection = null;
        foreach ($questions as $idx => $q) {
            $section = trim((string) ($q->section_title ?? ''));
            if ($section !== '' && $section !== $lastSection) {
                $questionsHtml .= '<h3 class="section-title">' . htmlspecialchars($section, ENT_QUOTES, 'UTF-8') . '</h3>';
                $lastSection = $section;
            }

            $qNum = $idx + 1;
            $qText = nl2br(htmlspecialchars((string) $q->question_text, ENT_QUOTES, 'UTF-8'));
            $marks = htmlspecialchars((string) $q->marks, ENT_QUOTES, 'UTF-8');
            $questionsHtml .= "<div class=\"q-block\"><div class=\"q-head\"><span>س{$qNum}: {$qText}</span><span class=\"marks\">({$marks} درجات)</span></div>";

            if ($q->question_type === 'mcq' && is_array($q->options)) {
                $letters = ['أ', 'ب', 'ج', 'د', 'هـ', 'و'];
                $questionsHtml .= '<div class="mcq-grid">';
                foreach ($q->options as $i => $opt) {
                    $lbl = $letters[$i] ?? ($i + 1);
                    $optText = htmlspecialchars(is_string($opt) ? $opt : json_encode($opt, JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8');
                    $questionsHtml .= "<div class=\"mcq-opt\"><strong>({$lbl})</strong> {$optText}</div>";
                }
                $questionsHtml .= '</div>';
            } elseif ($q->question_type === 'true_false') {
                $questionsHtml .= '<div class="tf-row">( &nbsp;&nbsp; ) صح &nbsp;&nbsp;&nbsp;&nbsp;&nbsp; ( &nbsp;&nbsp; ) خطأ</div>';
            } elseif ($q->question_type === 'matching' && is_array($q->options)) {
                $questionsHtml .= '<table class="match-table"><tr><th>العمود (أ)</th><th>الإجابة</th><th>العمود (ب)</th></tr>';
                foreach ($q->options as $i => $pair) {
                    $left = htmlspecialchars((string) ($pair['left'] ?? ''), ENT_QUOTES, 'UTF-8');
                    $right = htmlspecialchars((string) ($pair['right'] ?? ''), ENT_QUOTES, 'UTF-8');
                    $questionsHtml .= '<tr><td>' . ($i + 1) . ". {$left}</td><td>( &nbsp;&nbsp;&nbsp; )</td><td>{$right}</td></tr>";
                }
                $questionsHtml .= '</table>';
            } else {
                $lines = max(1, min(12, (int) ($q->lines_count ?? ($q->question_type === 'short_answer' ? 2 : 4))));
                $questionsHtml .= str_repeat('<div class="answer-line"></div>', $lines);
            }

            if ($includeAnswers && !empty($q->correct_answer)) {
                $ans = htmlspecialchars((string) $q->correct_answer, ENT_QUOTES, 'UTF-8');
                $questionsHtml .= "<div class=\"answer-key\">نموذج الإجابة: {$ans}</div>";
            }

            $questionsHtml .= '</div>';
        }

        if ($questionsHtml === '') {
            $questionsHtml = '<p style="text-align:center;color:#64748b;">لم تتم إضافة أسئلة لهذه الورقة بعد.</p>';
        }

        $notesBanner = $teacherNotes !== '' ? "<div class=\"teacher-notes\"><strong>تعليمات للمتقدمين:</strong> {$teacherNotes}</div>" : '';

        return <<<HTML
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
<meta charset="UTF-8" />
<title>{$title} — {$instName}</title>
<style>
  @page { size: A4; margin: 16mm; }
  body { font-family: "Segoe UI", Tahoma, Arial, sans-serif; color: #0f172a; background: #fff; margin: 0; padding: 20px; line-height: 1.7; }
  .paper { max-width: 820px; margin: 0 auto; border: 2px solid #1e293b; padding: 20px 24px; border-radius: 6px; }
  .header { display: flex; justify-content: space-between; align-items: center; border-bottom: 2px solid #0284c7; padding-bottom: 12px; gap: 16px; }
  .header-right, .header-left { width: 32%; font-size: 13px; }
  .header-left { text-align: left; }
  .header-center { text-align: center; flex: 1; }
  .logo-img { max-height: 68px; max-width: 110px; object-fit: contain; }
  .logo-badge { display: inline-block; padding: 10px 14px; border: 1px dashed #64748b; border-radius: 6px; font-size: 12px; color: #475569; }
  .inst-title { font-size: 19px; font-weight: 700; margin: 4px 0; color: #0f172a; }
  .inst-sub { font-size: 13px; color: #475569; margin: 0; }
  .exam-banner { text-align: center; background: #f1f5f9; padding: 8px 12px; margin: 12px 0; border-radius: 6px; font-weight: 700; font-size: 16px; }
  .meta-table { width: 100%; border-collapse: collapse; margin-bottom: 14px; font-size: 13px; }
  .meta-table td { border: 1px solid #cbd5e1; padding: 6px 10px; }
  .teacher-notes { background: #fefce8; border: 1px solid #fde047; padding: 8px 12px; border-radius: 4px; font-size: 13px; margin-bottom: 14px; }
  .section-title { background: #e0f2fe; color: #0369a1; padding: 6px 12px; border-right: 4px solid #0284c7; font-size: 15px; margin: 16px 0 10px; }
  .q-block { margin-bottom: 14px; page-break-inside: avoid; }
  .q-head { display: flex; justify-content: space-between; gap: 12px; font-weight: 600; margin-bottom: 6px; }
  .marks { color: #0369a1; white-space: nowrap; font-size: 13px; }
  .mcq-grid { display: grid; grid-template-columns: repeat(2, 1fr); gap: 6px 16px; padding-right: 18px; font-size: 14px; }
  .tf-row { padding-right: 18px; font-size: 14px; }
  .answer-line { border-bottom: 1px dotted #64748b; height: 24px; margin: 4px 0; }
  .match-table { width: 95%; margin: 6px auto; border-collapse: collapse; font-size: 13px; }
  .match-table th, .match-table td { border: 1px solid #cbd5e1; padding: 5px 8px; text-align: right; }
  .answer-key { margin-top: 6px; background: #ecfdf5; color: #065f46; padding: 4px 8px; border-radius: 4px; font-size: 12px; }
  .no-print { text-align: center; margin-bottom: 14px; }
  @media print { .no-print { display: none; } body { padding: 0; } }
</style>
</head>
<body>
  <div class="no-print">
    <button onclick="window.print()" style="padding:8px 18px;background:#0284c7;color:#fff;border:none;border-radius:6px;cursor:pointer;font-size:14px;">طباعة / حفظ كـ PDF</button>
  </div>
  <div class="paper">
    <div class="header">
      <div class="header-right">
        <div><strong>الفرع:</strong> {$branchName}</div>
        <div><strong>العام الدراسي:</strong> {$year}</div>
        <div><strong>التاريخ:</strong> {$examDate}</div>
      </div>
      <div class="header-center">
        {$safeLogo}
        <div class="inst-title">{$instName}</div>
        <p class="inst-sub">{$instSub}</p>
      </div>
      <div class="header-left">
        <div><strong>المادة:</strong> {$subject}</div>
        <div><strong>الصف:</strong> {$grade}</div>
        <div><strong>الزمن:</strong> {$duration} دقيقة • <strong>الدرجة:</strong> {$maxScore}</div>
      </div>
    </div>
    <div class="exam-banner">{$title}</div>
    <table class="meta-table">
      <tr>
        <td style="width:45%;"><strong>اسم الطالب الرباعي:</strong> ....................................................</td>
        <td style="width:28%;"><strong>الرقم الأكاديمي / الجلوس:</strong> .....................</td>
        <td style="width:27%;"><strong>الدرجة المستحقة:</strong> ....... / {$maxScore}</td>
      </tr>
    </table>
    {$notesBanner}
    {$questionsHtml}
  </div>
</body>
</html>
HTML;
    }
}
