<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Academics\PublishedResults;
use App\Services\Accounting\BankPaymentService;
use App\Services\Accounting\PaymentAmount;
use App\Services\Ai\GeminiProxyService;
use App\Services\InvoicePrintMetadata;
use App\Services\PermissionCatalog;
use App\Services\Portal\GuardianPortalAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Dedicated portal endpoints for Guardians (أولياء الأمور) and Students (الطلاب).
 */
class PortalController extends Controller
{
    public const STUDENT_DAILY_AI_LIMIT = 5;
    public function overview(Request $request, PublishedResults $results): JsonResponse
    {
        $erpUser = $request->attributes->get('erp_user');
        $userRow = DB::table('users')->where('id', $erpUser['id'])->first();

        if ($erpUser['role'] === 'guardian') {
            $addons = PermissionCatalog::addonFeatures();
            if (($addons['guardian_portal'] ?? true) !== true) {
                return response()->json(['message' => 'بوابة ولي الأمر غير مفعّلة في باقة المؤسسة الحالية.'], 403);
            }
            $students = GuardianPortalAccess::constrain(DB::table('students'), $userRow)
                ->join('branches', 'students.branch_id', '=', 'branches.id')
                ->leftJoin('transport_routes', 'students.transport_route_id', '=', 'transport_routes.id')
                ->select(
                    'students.*',
                    'branches.name as branch_name',
                    'transport_routes.route_name as transport_route_name',
                    'transport_routes.driver_name',
                    'transport_routes.driver_phone'
                )
                ->get();

            $students->each(fn ($student) => $this->hideProfileInternals($student));
            $studentIds = $students->pluck('id')->all();

            $invoices = empty($studentIds) ? collect() : DB::table('invoices')
                ->whereIn('student_id', $studentIds)
                ->where(fn ($q) => $q->whereNull('state')->orWhere('state', '!=', 'draft'))
                ->orderByDesc('id')
                ->get(['id', 'branch_id', 'student_id', 'invoice_number', 'academic_year', 'gross_amount',
                    'discount_amount', 'net_amount', 'paid_amount', 'currency_code', 'status', 'state', 'due_date',
                    'billing_kind', 'issued_by_name', 'print_lines', 'move_id', 'created_at', 'updated_at']);

            $attendances = empty($studentIds) ? collect() : DB::table('attendances')
                ->whereIn('student_id', $studentIds)
                ->orderByDesc('attendance_date')
                ->limit(20)
                ->get();

            $grades = empty($studentIds) ? collect() : DB::table('exam_grades')
                ->join('exams', 'exam_grades.exam_id', '=', 'exams.id')
                ->select('exam_grades.*', 'exams.title as exam_title', 'exams.max_score')
                ->whereIn('exam_grades.student_id', $studentIds)
                ->get();

            $behaviors = empty($studentIds) ? collect() : DB::table('behavior_records')
                ->whereIn('student_id', $studentIds)
                ->orderByDesc('id')
                ->limit(20)
                ->get();

            $notices = DB::table('payment_notices')
                ->where('guardian_id', $userRow->guardian_id)
                ->whereIn('invoice_id', DB::table('invoices')->select('id')->whereIn('student_id', $studentIds))
                ->orderByDesc('id')
                ->get();
            $confirmedNotices = DB::table('bank_reconciliation_matches as links')
                ->join('bank_statements as statements', 'statements.id', '=', 'links.bank_statement_id')
                ->whereColumn('links.branch_id', 'statements.branch_id')
                ->whereIn('links.payment_notice_id', $notices->where('status', 'approved')->pluck('id'))
                ->whereNotNull('statements.confirmed_at')->pluck('links.payment_notice_id')->flip();
            $notices->each(function ($notice) use ($confirmedNotices) {
                $notice->has_receipt_image = !empty($notice->receipt_image_path);
                $notice->receipt_image_url = $notice->has_receipt_image ? "/api/v1/portal/payment-notices/{$notice->id}/receipt" : null;
                $notice->match_confirmed = $confirmedNotices->has($notice->id);
                $notice->receipt_reference_missing = (bool) $notice->receipt_reference_missing;
                $notice->manually_confirmed = $notice->status === 'approved' && $notice->manual_payment_id !== null;
                unset($notice->manual_payment_id, $notice->manual_evidence_source, $notice->manual_account_ref);
            });

            return response()->json([
                'role' => 'guardian',
                'students' => $students,
                'invoices' => InvoicePrintMetadata::attach($invoices)->map(function ($invoice) { unset($invoice->move_id); return $invoice; }),
                'attendances' => $attendances,
                'grades' => $grades,
                'classroom_learning' => (PermissionCatalog::addonFeatures()['courses'] ?? false) === true,
                'published_results' => $results->forStudents($studentIds),
                'behaviors' => $behaviors,
                'payment_notices' => $notices,
            ])->header('Cache-Control', 'private, no-store');
        }

        // Student role
        $addons = PermissionCatalog::addonFeatures();
        if (($addons['student_portal'] ?? true) !== true) {
            return response()->json(['message' => 'بوابة الطالب غير مفعّلة في باقة المؤسسة الحالية.'], 403);
        }
        $student = DB::table('students')
            ->join('branches', 'students.branch_id', '=', 'branches.id')
            ->leftJoin('transport_routes', 'students.transport_route_id', '=', 'transport_routes.id')
            ->select(
                'students.*',
                'branches.name as branch_name',
                'transport_routes.route_name as transport_route_name'
            )
            ->where('students.id', $userRow->student_id)
            ->first();

        if (!$student) {
            return response()->json(['message' => 'ملف الطالب غير مرتبط بهذا الحساب.'], 404);
        }

        $this->hideProfileInternals($student);

        $timetable = DB::table('timetable_slots')
            ->where('branch_id', $student->branch_id)
            ->where('grade_level', $student->grade_level)
            ->orderBy('day_of_week')
            ->orderBy('period_number')
            ->get();

        $attendances = DB::table('attendances')
            ->where('student_id', $student->id)
            ->orderByDesc('attendance_date')
            ->limit(20)
            ->get();

        $grades = DB::table('exam_grades')
            ->join('exams', 'exam_grades.exam_id', '=', 'exams.id')
            ->select('exam_grades.*', 'exams.title as exam_title', 'exams.max_score')
            ->where('exam_grades.student_id', $student->id)
            ->get();

        $courses = DB::table('courses')
            ->where('branch_id', $student->branch_id)
            ->where('grade_level', $student->grade_level)
            ->orderBy('id')
            ->get();

        $courseIds = $courses->pluck('id')->all();
        $lessonsByCourse = empty($courseIds)
            ? collect()
            : DB::table('lessons')
                ->whereIn('course_id', $courseIds)
                ->orderBy('lesson_order')
                ->get()
                ->map(function ($lesson) {
                    if (!(bool) ($lesson->ai_summary_approved ?? false)) {
                        $lesson->ai_summary = null;
                    }
                    return $lesson;
                })
                ->groupBy('course_id');

        $flashcardsByCourse = empty($courseIds)
            ? collect()
            : DB::table('flashcards')
                ->whereIn('course_id', $courseIds)
                ->where('is_approved', true)
                ->orderBy('id')
                ->get()
                ->groupBy('course_id');

        $assignments = empty($courseIds)
            ? collect()
            : DB::table('assignments')
                ->whereIn('course_id', $courseIds)
                ->orderBy('due_date')
                ->get();

        $assignmentIds = $assignments->pluck('id')->all();
        $submissionCounts = empty($assignmentIds)
            ? collect()
            : DB::table('assignment_submissions')
                ->whereIn('assignment_id', $assignmentIds)
                ->select('assignment_id', DB::raw('COUNT(*) as total'))
                ->groupBy('assignment_id')
                ->pluck('total', 'assignment_id');

        $mySubmissions = empty($assignmentIds)
            ? collect()
            : DB::table('assignment_submissions')
                ->whereIn('assignment_id', $assignmentIds)
                ->where('student_id', $student->id)
                ->get(['id', 'assignment_id', 'notes', 'file_name', 'file_mime', 'file_size', 'submitted_at'])
                ->keyBy('assignment_id');

        $assignmentsByCourse = $assignments
            ->map(function ($a) use ($submissionCounts, $mySubmissions) {
                $a->has_attachment = !empty($a->attachment_path);
                $a->attachment_name = $a->attachment_name ?? null;
                $a->submission_count = (int) ($submissionCounts->get($a->id, 0));
                $a->my_submission = $mySubmissions->get($a->id);
                unset($a->attachment_path);
                return $a;
            })
            ->groupBy('course_id');

        $materialsByCourse = empty($courseIds)
            ? collect()
            : DB::table('course_materials')
                ->whereIn('course_id', $courseIds)
                ->orderByDesc('id')
                ->get(['id', 'course_id', 'title', 'file_name', 'file_size'])
                ->groupBy('course_id');

        $visualsByCourse = empty($courseIds)
            ? collect()
            : DB::table('lesson_visual_assets')
                ->whereIn('course_id', $courseIds)
                ->where('status', 'approved')
                ->orderByDesc('id')
                ->get()
                ->map(function ($v) {
                    $v->payload = $v->payload_json ? json_decode($v->payload_json, true) : null;
                    $lid = (int) ($v->lesson_id ?? 0);
                    $v->image_url = !empty($v->file_path)
                        ? "/api/v1/portal/lessons/{$lid}/visuals/{$v->id}/image"
                        : null;
                    return $v;
                })
                ->groupBy('course_id');

        $courses = $courses->map(function ($c) use ($lessonsByCourse, $assignmentsByCourse, $flashcardsByCourse, $materialsByCourse, $visualsByCourse) {
            $c->lessons = $lessonsByCourse->get($c->id, collect())->values();
            $c->assignments = $assignmentsByCourse->get($c->id, collect())->values();
            $c->flashcards = $flashcardsByCourse->get($c->id, collect())->values();
            $c->materials = $materialsByCourse->get($c->id, collect())->values();
            $c->visual_assets = $visualsByCourse->get($c->id, collect())->values();
            return $c;
        });

        // Student sees ONLY fee payment clearance status (never full financial ledger/amounts).
        $studentInvoices = DB::table('invoices')
            ->where('student_id', $student->id)
            ->where(fn ($q) => $q->whereNull('state')->orWhereNotIn('state', ['draft', 'cancel']))
            ->get(['status', 'paid_amount', 'net_amount']);

        if ($studentInvoices->isEmpty()) {
            $feeStatus = [
                'status' => 'no_invoices',
                'is_cleared' => true,
                'label_ar' => 'لا توجد فواتير رسوم مستحقة حالياً',
            ];
        } elseif ($studentInvoices->every(fn ($inv) => $inv->status === 'paid')) {
            $feeStatus = [
                'status' => 'paid',
                'is_cleared' => true,
                'label_ar' => 'تم سداد الرسوم الدراسية بالكامل',
            ];
        } elseif ($studentInvoices->contains(fn ($inv) => (float) $inv->paid_amount > 0 || $inv->status === 'partial')) {
            $feeStatus = [
                'status' => 'partial',
                'is_cleared' => false,
                'label_ar' => 'السداد جزئي — يتبقى قسط قيد المتابعة مع ولي الأمر',
            ];
        } else {
            $feeStatus = [
                'status' => 'unpaid',
                'is_cleared' => false,
                'label_ar' => 'الرسوم الدراسية غير مسددة',
            ];
        }

        $exams = DB::table('exams')
            ->where('branch_id', $student->branch_id)
            ->where('grade_level', $student->grade_level)
            ->orderByDesc('id')
            ->get(['id', 'title', 'subject_name', 'grade_level', 'exam_date', 'duration_minutes', 'max_score', 'academic_year']);

        $behaviors = DB::table('behavior_records')
            ->where('student_id', $student->id)
            ->orderByDesc('id')
            ->limit(10)
            ->get(['id', 'type', 'title', 'notes', 'created_at']);

        $addons = PermissionCatalog::addonFeatures();
        $aiEnabled = !empty($addons['ai_assistant']);
        $todayUsed = (int) (DB::table('ai_student_daily_usages')
            ->where('student_id', $student->id)
            ->where('usage_date', now()->toDateString())
            ->value('requests_used') ?? 0);

        return response()->json([
            'role' => 'student',
            'student' => $student,
            'fee_status' => $feeStatus,
            'timetable' => $timetable,
            'attendances' => $attendances,
            'exams' => $exams,
            'grades' => $grades,
            'classroom_learning' => (PermissionCatalog::addonFeatures()['courses'] ?? false) === true,
            'published_results' => $results->forStudents([(int) $student->id]),
            'behaviors' => $behaviors,
            'courses' => $courses,
            'student_ai_quota' => [
                'enabled' => $aiEnabled,
                'daily_limit' => self::STUDENT_DAILY_AI_LIMIT,
                'used_today' => $todayUsed,
                'remaining_today' => max(0, self::STUDENT_DAILY_AI_LIMIT - $todayUsed),
            ],
        ])->header('Cache-Control', 'private, no-store');
    }

    /**
     * Limited, curriculum-locked AI study assistant for Students on a specific lesson.
     */
    public function lessonAiStudy(Request $request, int $lessonId, GeminiProxyService $gemini): JsonResponse
    {
        $erpUser = $request->attributes->get('erp_user');
        if (($erpUser['role'] ?? '') !== 'student') {
            return response()->json(['message' => 'هذه الأداة مخصصة لحسابات الطلاب فقط.'], 403);
        }

        $addons = PermissionCatalog::addonFeatures();
        if (empty($addons['ai_assistant'])) {
            return response()->json(['message' => 'ميزة المساعد الذكي غير مفعّلة لهذه المؤسسة.'], 403);
        }

        $userRow = DB::table('users')->where('id', $erpUser['id'])->first();
        $student = $userRow?->student_id
            ? DB::table('students')->where('id', $userRow->student_id)->first()
            : null;
        if (!$student) {
            return response()->json(['message' => 'ملف الطالب غير مرتبط بهذا الحساب.'], 404);
        }

        $lesson = DB::table('lessons')
            ->join('courses', 'lessons.course_id', '=', 'courses.id')
            ->select(
                'lessons.*',
                'courses.branch_id',
                'courses.grade_level',
                'courses.subject_name'
            )
            ->where('lessons.id', $lessonId)
            ->first();

        if (!$lesson || (int) $lesson->branch_id !== (int) $student->branch_id || $lesson->grade_level !== $student->grade_level) {
            return response()->json(['message' => 'غير مصرح لك بالوصول إلى هذا الدرس.'], 403);
        }

        $validated = $request->validate([
            'action_type' => ['required', 'in:explain_simple,lesson_quiz,ask_question'],
            'question' => ['required_if:action_type,ask_question', 'nullable', 'string', 'min:4', 'max:250'],
        ]);

        $actionType = $validated['action_type'];
        $questionText = trim((string) ($validated['question'] ?? ''));
        $normalizedQuestion = $this->normalizeArabicForHash($questionText);
        $questionHash = hash('sha256', "{$lesson->id}|{$actionType}|{$normalizedQuestion}");

        // 1) Serve from DB cache across classmates with 0 external cost and 0 quota consumption
        $cached = DB::table('ai_student_study_caches')
            ->where('lesson_id', $lesson->id)
            ->where('action_type', $actionType)
            ->where('question_hash', $questionHash)
            ->first();

        $today = now()->toDateString();
        $usedToday = (int) (DB::table('ai_student_daily_usages')
            ->where('student_id', $student->id)
            ->where('usage_date', $today)
            ->value('requests_used') ?? 0);

        if ($cached) {
            return response()->json([
                'cached' => true,
                'result' => json_decode($cached->result_payload, true),
                'model' => $cached->model_name,
                'quota' => [
                    'enabled' => true,
                    'daily_limit' => self::STUDENT_DAILY_AI_LIMIT,
                    'used_today' => $usedToday,
                    'remaining_today' => max(0, self::STUDENT_DAILY_AI_LIMIT - $usedToday),
                ],
            ]);
        }

        if (GeminiProxyService::isCircuitOpen()) {
            return response()->json(['message' => 'الذكاء الاصطناعي في وضع التهدئة المؤقتة، حاول بعد قليل.'], 503);
        }

        if ($usedToday >= self::STUDENT_DAILY_AI_LIMIT) {
            return response()->json([
                'message' => 'لقد استهلكت الحد اليومي المسموح للمذاكرة الذكية (' . self::STUDENT_DAILY_AI_LIMIT . ' طلبات يومياً). يمكنك مراجعة ملخصات المعلم وبطاقات المذاكرة.',
            ], 429);
        }

        // 2) Atomic daily student quota + monthly student-pool quota check
        $settings = DB::table('institution_settings')->first();
        $reqLimit = (int) ($settings?->ai_student_monthly_request_limit ?? 200);
        $tokLimit = (int) ($settings?->ai_student_monthly_token_limit ?? 250000);
        $enforceQuota = (bool) ($settings?->ai_enforce_monthly_quota ?? true);
        $usageMonth = now()->format('Y-m');
        $estimatedTokens = 900;

        $reserved = DB::transaction(function () use ($student, $today, $usageMonth, $reqLimit, $tokLimit, $enforceQuota, $estimatedTokens) {
            $daily = DB::table('ai_student_daily_usages')
                ->where('student_id', $student->id)
                ->where('usage_date', $today)
                ->lockForUpdate()
                ->first();

            if ($daily && (int) $daily->requests_used >= self::STUDENT_DAILY_AI_LIMIT) {
                return 'daily_exceeded';
            }

            $monthly = DB::table('ai_monthly_usages')
                ->where('usage_month', $usageMonth)
                ->where('pool', 'student')
                ->lockForUpdate()
                ->first();
            if (!$monthly) {
                DB::table('ai_monthly_usages')->insertOrIgnore([
                    'usage_month' => $usageMonth,
                    'pool' => 'student',
                    'requests_used' => 0,
                    'tokens_used' => 0,
                    'visuals_used' => 0,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $monthly = DB::table('ai_monthly_usages')
                    ->where('usage_month', $usageMonth)
                    ->where('pool', 'student')
                    ->lockForUpdate()
                    ->first();
            }

            if ($enforceQuota && ((int) $monthly->requests_used >= $reqLimit || ((int) $monthly->tokens_used + $estimatedTokens) > $tokLimit)) {
                return 'monthly_exceeded';
            }

            if ($daily) {
                DB::table('ai_student_daily_usages')->where('id', $daily->id)->increment('requests_used');
            } else {
                DB::table('ai_student_daily_usages')->insert([
                    'student_id' => $student->id,
                    'usage_date' => $today,
                    'requests_used' => 1,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            DB::table('ai_monthly_usages')->where('id', $monthly->id)->update([
                'requests_used' => (int) $monthly->requests_used + 1,
                'tokens_used' => (int) $monthly->tokens_used + $estimatedTokens,
                'updated_at' => now(),
            ]);

            return 'ok';
        });

        if ($reserved === 'daily_exceeded') {
            return response()->json(['message' => 'بلغت الحد اليومي المسموح للمذاكرة الذكية.'], 429);
        }
        if ($reserved === 'monthly_exceeded') {
            return response()->json(['message' => 'استنفدت الحصة الشهرية للمساعد الذكي في المدرسة.'], 429);
        }

        $lessonBody = trim(implode("\n", array_filter([
            $lesson->unit_name,
            $lesson->title,
            $lesson->content_summary,
            ((bool) ($lesson->ai_summary_approved ?? false)) ? $lesson->ai_summary : null,
        ])));

        try {
            $res = $gemini->generateStudentLessonHelp(
                actionType: $actionType,
                subjectName: $lesson->subject_name,
                gradeLevel: $lesson->grade_level,
                lessonTitle: $lesson->title,
                lessonContent: $lessonBody,
                studentQuestion: $questionText ?: null
            );

            DB::table('ai_student_study_caches')->insertOrIgnore([
                'lesson_id' => $lesson->id,
                'action_type' => $actionType,
                'question_hash' => $questionHash,
                'result_payload' => json_encode($res['payload'], JSON_UNESCAPED_UNICODE),
                'model_name' => $res['model'],
                'prompt_tokens' => $res['prompt_tokens'],
                'output_tokens' => $res['output_tokens'],
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $newUsed = $usedToday + 1;
            return response()->json([
                'cached' => false,
                'result' => $res['payload'],
                'model' => $res['model'],
                'quota' => [
                    'enabled' => true,
                    'daily_limit' => self::STUDENT_DAILY_AI_LIMIT,
                    'used_today' => $newUsed,
                    'remaining_today' => max(0, self::STUDENT_DAILY_AI_LIMIT - $newUsed),
                ],
            ]);
        } catch (\Throwable $e) {
            // Refund student & monthly slots on upstream failure
            DB::transaction(function () use ($student, $today, $usageMonth, $estimatedTokens) {
                DB::table('ai_student_daily_usages')
                    ->where('student_id', $student->id)
                    ->where('usage_date', $today)
                    ->where('requests_used', '>', 0)
                    ->decrement('requests_used');
                $monthlyRow = DB::table('ai_monthly_usages')
                    ->where('usage_month', $usageMonth)
                    ->where('pool', 'student')
                    ->lockForUpdate()
                    ->first();
                if ($monthlyRow) {
                    DB::table('ai_monthly_usages')
                        ->where('id', $monthlyRow->id)
                        ->update([
                            'requests_used' => max(0, (int) $monthlyRow->requests_used - 1),
                            'tokens_used' => max(0, (int) $monthlyRow->tokens_used - $estimatedTokens),
                            'updated_at' => now(),
                        ]);
                }
            });

            return response()->json(['message' => $e->getMessage()], 502);
        }
    }

    public function lessonVisualImage(Request $request, int $lessonId, int $visualId): JsonResponse|Response
    {
        $erpUser = $request->attributes->get('erp_user');
        if (($erpUser['role'] ?? '') !== 'student') {
            return response()->json(['message' => 'هذه الوسيلة مخصصة لحسابات الطلاب فقط.'], 403);
        }

        $userRow = DB::table('users')->where('id', $erpUser['id'])->first();
        $student = $userRow?->student_id
            ? DB::table('students')->where('id', $userRow->student_id)->first()
            : null;
        if (!$student) {
            return response()->json(['message' => 'ملف الطالب غير مرتبط بهذا الحساب.'], 404);
        }

        $asset = DB::table('lesson_visual_assets')
            ->join('courses', 'lesson_visual_assets.course_id', '=', 'courses.id')
            ->select('lesson_visual_assets.*', 'courses.branch_id as course_branch_id', 'courses.grade_level as course_grade_level')
            ->where('lesson_visual_assets.id', $visualId)
            ->where('lesson_visual_assets.status', 'approved')
            ->first();

        if (!$asset) {
            return response()->json(['message' => 'الوسيلة البصرية غير موجودة أو غير معتمدة.'], 404);
        }
        if ($lessonId > 0 && $asset->lesson_id !== null && (int) $asset->lesson_id !== $lessonId) {
            return response()->json(['message' => 'الوسيلة البصرية لا تتبع لهذا الدرس.'], 404);
        }
        if ((int) $asset->course_branch_id !== (int) $student->branch_id || $asset->course_grade_level !== $student->grade_level) {
            return response()->json(['message' => 'غير مصرح لك بالوصول إلى هذه الوسيلة البصرية.'], 403);
        }
        if (empty($asset->file_path) || !Storage::disk('local')->exists($asset->file_path)) {
            return response()->json(['message' => 'ملف الصورة غير متوفر.'], 404);
        }

        $bytes = (string) Storage::disk('local')->get($asset->file_path);
        return response($bytes, 200, [
            'Content-Type' => BankReconciliationController::detectImageMime($bytes),
            'Cache-Control' => 'private, max-age=3600',
        ]);
    }

    private function hideProfileInternals(object $student): void
    {
        unset($student->national_id_lookup, $student->profile_version);
    }

    public function submitPaymentNotice(Request $request, BankPaymentService $payments): JsonResponse
    {
        $erpUser = $request->attributes->get('erp_user');
        if ($erpUser['role'] !== 'guardian') {
            return response()->json(['message' => 'إرسال إشعارات الدفع متاح لأولياء الأمور فقط.'], 403);
        }

        $validated = $request->validate([
            'invoice_id' => ['required', 'integer', 'exists:invoices,id'],
            'amount' => ['bail', 'required', PaymentAmount::positiveRule()],
            'reference_no' => ['required', 'string', 'max:64'],
            'bank_name' => ['nullable', 'string', 'max:100'],
            'receipt_image_base64' => ['nullable', 'string', 'max:5600000'],
        ]);

        $userRow = DB::table('users')->where('id', $erpUser['id'])->first();
        $invoice = DB::table('invoices')->where('id', $validated['invoice_id'])->first();
        if (! $invoice || ! GuardianPortalAccess::allows($userRow, (int) $invoice->student_id)) {
            return response()->json(['message' => 'غير مصرح لك بإرسال إشعار دفع لفاتورة لا تخص أبناءك.'], 403);
        }

        $result = $payments->submitNotice((int) $invoice->branch_id, (int) $invoice->id, $validated, (int) $userRow->guardian_id,
            fn () => empty($validated['receipt_image_base64']) ? [] : BankReconciliationController::storeReceiptImageBase64(
                $validated['receipt_image_base64'], (int) $invoice->branch_id,
            ),
        );
        if (isset($result['error'])) {
            return response()->json(['message' => $result['error']], $result['code']);
        }

        return response()->json($result + ['message' => 'تم استلام الإشعار للمطابقة. لم يُرحّل أي سداد.'], 201);
    }

    public function guardianReceiptImage(Request $request, int $id): JsonResponse|Response
    {
        $erpUser = $request->attributes->get('erp_user');
        if (($erpUser['role'] ?? '') !== 'guardian') {
            return response()->json(['message' => 'عرض هذا الإيصال مخصص لحسابات أولياء الأمور فقط.'], 403);
        }

        $userRow = DB::table('users')->where('id', $erpUser['id'])->first();
        $notice = DB::table('payment_notices')->join('invoices', 'invoices.id', '=', 'payment_notices.invoice_id')
            ->where('payment_notices.id', $id)->first(['payment_notices.*', 'invoices.student_id']);
        if (!$notice) {
            return response()->json(['message' => 'إشعار الدفع غير موجود.'], 404);
        }
        if ((int) $notice->guardian_id !== (int) ($userRow?->guardian_id ?? 0)
            || ! GuardianPortalAccess::allows($userRow, (int) $notice->student_id)) {
            return response()->json(['message' => 'غير مصرح لك بعرض إيصال لا يخصك.'], 403);
        }
        if (empty($notice->receipt_image_path) || !Storage::disk('local')->exists($notice->receipt_image_path)) {
            return response()->json(['message' => 'لا توجد صورة إيصال مرفقة لهذا الإشعار.'], 404);
        }

        $bytes = (string) Storage::disk('local')->get($notice->receipt_image_path);
        return response($bytes, 200, [
            'Content-Type' => BankReconciliationController::detectImageMime($bytes),
            'Cache-Control' => 'private, max-age=3600',
        ]);
    }

    public function downloadCourseMaterial(Request $request, int $courseId, int $materialId): JsonResponse|StreamedResponse
    {
        [$student, $deny] = $this->resolvePortalStudent($request, 'تنزيل ملفات المقررات متاح لحسابات الطلاب فقط.');
        if ($deny !== null) {
            return $deny;
        }

        $material = DB::table('course_materials')
            ->join('courses', 'course_materials.course_id', '=', 'courses.id')
            ->select(
                'course_materials.*',
                'courses.branch_id as course_branch_id',
                'courses.grade_level as course_grade_level'
            )
            ->where('course_materials.id', $materialId)
            ->where('course_materials.course_id', $courseId)
            ->first();

        if (!$material) {
            return response()->json(['message' => 'ملف المقرر غير موجود.'], 404);
        }
        if ((int) $material->course_branch_id !== (int) $student->branch_id || $material->course_grade_level !== $student->grade_level) {
            return response()->json(['message' => 'غير مصرح لك بتنزيل ملف لا يخص فرعك أو صفك الدراسي.'], 403);
        }
        if (empty($material->file_path) || !Storage::disk('local')->exists($material->file_path)) {
            return response()->json(['message' => 'الملف غير متوفر على الخادم.'], 404);
        }

        return Storage::disk('local')->download($material->file_path, $material->file_name, [
            'Content-Type' => 'application/pdf',
        ]);
    }

    public function downloadAssignmentAttachment(Request $request, int $assignmentId): JsonResponse|StreamedResponse
    {
        [$student, $deny] = $this->resolvePortalStudent($request, 'تنزيل مرفقات الواجبات متاح لحسابات الطلاب فقط.');
        if ($deny !== null) {
            return $deny;
        }

        $assignment = DB::table('assignments')
            ->join('courses', 'assignments.course_id', '=', 'courses.id')
            ->select(
                'assignments.*',
                'courses.branch_id as course_branch_id',
                'courses.grade_level as course_grade_level'
            )
            ->where('assignments.id', $assignmentId)
            ->first();

        if (!$assignment) {
            return response()->json(['message' => 'الواجب غير موجود.'], 404);
        }
        if ((int) $assignment->course_branch_id !== (int) $student->branch_id || $assignment->course_grade_level !== $student->grade_level) {
            return response()->json(['message' => 'غير مصرح لك بتنزيل مرفق لا يخص فرعك أو صفك الدراسي.'], 403);
        }
        if (empty($assignment->attachment_path) || !Storage::disk('local')->exists($assignment->attachment_path)) {
            return response()->json(['message' => 'لا يوجد مرفق لهذا الواجب.'], 404);
        }

        return Storage::disk('local')->download(
            $assignment->attachment_path,
            $assignment->attachment_name ?: 'attachment',
            ['Content-Type' => $assignment->attachment_mime ?: 'application/octet-stream']
        );
    }

    public function submitAssignment(Request $request, int $assignmentId): JsonResponse
    {
        [$student, $deny] = $this->resolvePortalStudent($request, 'تسليم الواجبات متاح لحسابات الطلاب فقط.');
        if ($deny !== null) {
            return $deny;
        }

        $assignment = DB::table('assignments')
            ->join('courses', 'assignments.course_id', '=', 'courses.id')
            ->select(
                'assignments.*',
                'courses.branch_id as course_branch_id',
                'courses.grade_level as course_grade_level'
            )
            ->where('assignments.id', $assignmentId)
            ->first();

        if (!$assignment) {
            return response()->json(['message' => 'الواجب غير موجود.'], 404);
        }
        if ((int) $assignment->course_branch_id !== (int) $student->branch_id || $assignment->course_grade_level !== $student->grade_level) {
            return response()->json(['message' => 'غير مصرح لك بتسليم واجب لا يخص فرعك أو صفك الدراسي.'], 403);
        }

        $validated = $request->validate([
            'notes' => ['nullable', 'string', 'max:2000'],
            'file_base64' => ['nullable', 'string', 'max:11200000'],
            'file_name' => ['nullable', 'string', 'max:180'],
        ]);

        $notes = isset($validated['notes']) ? trim((string) $validated['notes']) : null;
        if (($notes === null || $notes === '') && empty($validated['file_base64'])) {
            return response()->json(['message' => 'يجب إرفاق ملف الحل أو كتابة ملاحظات التسليم.'], 422);
        }

        $existing = DB::table('assignment_submissions')
            ->where('assignment_id', $assignment->id)
            ->where('student_id', $student->id)
            ->first();

        $filePath = $existing?->file_path;
        $fileName = $existing?->file_name;
        $fileMime = $existing?->file_mime;
        $fileSize = $existing?->file_size;

        if (!empty($validated['file_base64'])) {
            $stored = CourseController::storeMediaBase64(
                (string) $validated['file_base64'],
                "assignment_submissions/{$assignment->id}",
                $validated['file_name'] ?? null
            );
            if (isset($stored['error'])) {
                return response()->json(['message' => $stored['error']], 422);
            }
            if (!empty($existing?->file_path) && Storage::disk('local')->exists($existing->file_path)) {
                Storage::disk('local')->delete($existing->file_path);
            }
            $filePath = $stored['path'];
            $fileName = $stored['name'];
            $fileMime = $stored['mime'];
            $fileSize = $stored['size'];
        }

        $now = now();
        if ($existing) {
            DB::table('assignment_submissions')
                ->where('id', $existing->id)
                ->update([
                    'notes' => $notes ?? $existing->notes,
                    'file_path' => $filePath,
                    'file_name' => $fileName,
                    'file_mime' => $fileMime,
                    'file_size' => $fileSize,
                    'submitted_at' => $now,
                    'updated_at' => $now,
                ]);
            $submissionId = (int) $existing->id;
            $statusCode = 200;
        } else {
            $submissionId = DB::table('assignment_submissions')->insertGetId([
                'branch_id' => $assignment->branch_id,
                'assignment_id' => $assignment->id,
                'student_id' => $student->id,
                'notes' => $notes,
                'file_path' => $filePath,
                'file_name' => $fileName,
                'file_mime' => $fileMime,
                'file_size' => $fileSize,
                'submitted_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $statusCode = 201;
        }

        return response()->json([
            'id' => $submissionId,
            'assignment_id' => $assignment->id,
            'student_id' => $student->id,
            'notes' => $notes ?? $existing?->notes,
            'file_name' => $fileName,
            'file_mime' => $fileMime,
            'file_size' => $fileSize,
            'submitted_at' => $now->toIso8601String(),
            'message' => 'تم تسليم الواجب بنجاح.',
        ], $statusCode);
    }

    /**
     * @return array{0: object|null, 1: JsonResponse|null}
     */
    private function resolvePortalStudent(Request $request, string $roleErrorMessage): array
    {
        $erpUser = $request->attributes->get('erp_user');
        if (($erpUser['role'] ?? '') !== 'student') {
            return [null, response()->json(['message' => $roleErrorMessage], 403)];
        }

        $userRow = DB::table('users')->where('id', $erpUser['id'])->first();
        $student = $userRow?->student_id
            ? DB::table('students')->where('id', $userRow->student_id)->first()
            : null;
        if (!$student) {
            return [null, response()->json(['message' => 'ملف الطالب غير مرتبط بهذا الحساب.'], 404)];
        }

        return [$student, null];
    }

    private function normalizeArabicForHash(string $text): string
    {
        $text = preg_replace('/[\x{064B}-\x{065F}\x{0670}\x{0640}]/u', '', $text) ?? $text;
        $text = str_replace(['أ', 'إ', 'آ'], 'ا', $text);
        $text = str_replace(['ى'], 'ي', $text);
        $text = str_replace(['ة'], 'ه', $text);
        $text = preg_replace('/\s+/u', ' ', trim($text)) ?? trim($text);
        return mb_strtolower($text, 'UTF-8');
    }
}
