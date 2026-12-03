<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Traits\EnforcesBranchIsolation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CourseController extends Controller
{
    use EnforcesBranchIsolation;

    public function index(Request $request): JsonResponse
    {
        $query = DB::table('courses')
            ->join('branches', 'courses.branch_id', '=', 'branches.id')
            ->select('courses.*', 'branches.name as branch_name');

        $branchId = $this->resolveScopedBranchId($request);
        if ($branchId !== null) {
            $query->where('courses.branch_id', $branchId);
        }

        if ($request->filled('grade_level')) {
            $query->where('courses.grade_level', $request->input('grade_level'));
        }

        $courses = $query->orderBy('courses.id')->get();
        $courseIds = $courses->pluck('id')->all();

        $lessonsByCourse = empty($courseIds)
            ? collect()
            : DB::table('lessons')
                ->whereIn('course_id', $courseIds)
                ->orderBy('lesson_order')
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

        $assignmentsByCourse = $assignments
            ->map(function ($a) use ($submissionCounts) {
                $a->has_attachment = !empty($a->attachment_path);
                $a->attachment_name = $a->attachment_name ?? null;
                $a->submission_count = (int) $submissionCounts->get($a->id, 0);
                unset($a->attachment_path);
                return $a;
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

        $materialsByCourse = empty($courseIds)
            ? collect()
            : DB::table('course_materials')
                ->whereIn('course_id', $courseIds)
                ->orderByDesc('id')
                ->get(['id', 'course_id', 'branch_id', 'title', 'file_name', 'file_size', 'created_at'])
                ->groupBy('course_id');

        $allVisuals = empty($courseIds)
            ? collect()
            : DB::table('lesson_visual_assets')
                ->whereIn('course_id', $courseIds)
                ->where('status', 'approved')
                ->orderByDesc('id')
                ->get()
                ->map(function ($v) {
                    $v->payload = $v->payload_json ? json_decode($v->payload_json, true) : null;
                    $v->image_url = !empty($v->file_path)
                        ? "/api/v1/courses/{$v->course_id}/visuals/{$v->id}/image"
                        : null;
                    return $v;
                });

        $visualsByCourse = $allVisuals->groupBy('course_id');
        $visualsByLesson = $allVisuals->filter(fn ($v) => $v->lesson_id !== null)->groupBy('lesson_id');

        $result = $courses->map(function ($c) use ($lessonsByCourse, $assignmentsByCourse, $flashcardsByCourse, $materialsByCourse, $visualsByCourse, $visualsByLesson) {
            $c->lessons = $lessonsByCourse->get($c->id, collect())->map(function ($lesson) use ($visualsByLesson) {
                $lesson->visual_assets = $visualsByLesson->get($lesson->id, collect())->values();
                return $lesson;
            })->values();
            $c->assignments = $assignmentsByCourse->get($c->id, collect())->values();
            $c->flashcards = $flashcardsByCourse->get($c->id, collect())->values();
            $c->materials = $materialsByCourse->get($c->id, collect())->values();
            $c->visual_assets = $visualsByCourse->get($c->id, collect())->values();
            return $c;
        });

        return response()->json(['data' => $result]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'branch_id' => ['required', 'integer', 'exists:branches,id'],
            'grade_level' => ['required', 'string', 'max:80'],
            'subject_name' => ['required', 'string', 'max:120'],
            'teacher_name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:255'],
            'color_token' => ['nullable', 'in:finance,academic,hr,inventory'],
        ]);

        if ($deny = $this->assertBranchAccess($request, (int) $validated['branch_id'])) {
            return $deny;
        }

        $id = DB::table('courses')->insertGetId([
            ...$validated,
            'color_token' => $validated['color_token'] ?? 'academic',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json(['id' => $id, ...$validated], 201);
    }

    public function addLesson(Request $request, int $courseId): JsonResponse
    {
        $course = DB::table('courses')->where('id', $courseId)->first();
        if (!$course) {
            return response()->json(['message' => 'المادة غير موجودة.'], 404);
        }
        if ($deny = $this->assertBranchAccess($request, (int) $course->branch_id)) {
            return $deny;
        }

        $validated = $request->validate([
            'unit_name' => ['nullable', 'string', 'max:120'],
            'title' => ['required', 'string', 'max:180'],
            'content_summary' => ['nullable', 'string'],
            'lesson_order' => ['nullable', 'integer', 'min:1'],
        ]);

        $id = DB::table('lessons')->insertGetId([
            'course_id' => $course->id,
            'unit_name' => $validated['unit_name'] ?? 'الوحدة الأولى',
            'title' => $validated['title'],
            'content_summary' => $validated['content_summary'] ?? null,
            'lesson_order' => $validated['lesson_order'] ?? 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json(['id' => $id, 'course_id' => $course->id, ...$validated], 201);
    }

    public function addAssignment(Request $request, int $courseId): JsonResponse
    {
        $course = DB::table('courses')->where('id', $courseId)->first();
        if (!$course) {
            return response()->json(['message' => 'المادة غير موجودة.'], 404);
        }
        if ($deny = $this->assertBranchAccess($request, (int) $course->branch_id)) {
            return $deny;
        }

        $validated = $request->validate([
            'title' => ['required', 'string', 'max:180'],
            'description' => ['nullable', 'string'],
            'due_date' => ['required', 'date'],
            'max_score' => ['nullable', 'numeric', 'min:1', 'max:100'],
            'attachment_base64' => ['nullable', 'string', 'max:11200000'],
            'attachment_name' => ['nullable', 'string', 'max:180'],
        ]);

        $attachmentPath = null;
        $attachmentName = null;
        $attachmentMime = null;
        if (!empty($validated['attachment_base64'])) {
            $stored = self::storeMediaBase64(
                (string) $validated['attachment_base64'],
                "assignments/{$course->id}",
                $validated['attachment_name'] ?? null
            );
            if (isset($stored['error'])) {
                return response()->json(['message' => $stored['error']], 422);
            }
            $attachmentPath = $stored['path'];
            $attachmentName = $stored['name'];
            $attachmentMime = $stored['mime'];
        }

        $id = DB::table('assignments')->insertGetId([
            'branch_id' => $course->branch_id,
            'course_id' => $course->id,
            'title' => $validated['title'],
            'description' => $validated['description'] ?? null,
            'due_date' => $validated['due_date'],
            'max_score' => $validated['max_score'] ?? 20.00,
            'attachment_path' => $attachmentPath,
            'attachment_name' => $attachmentName,
            'attachment_mime' => $attachmentMime,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json([
            'id' => $id,
            'course_id' => $course->id,
            'title' => $validated['title'],
            'description' => $validated['description'] ?? null,
            'due_date' => $validated['due_date'],
            'max_score' => $validated['max_score'] ?? 20.00,
            'has_attachment' => $attachmentPath !== null,
            'attachment_name' => $attachmentName,
        ], 201);
    }

    public function downloadAssignmentAttachment(Request $request, int $courseId, int $assignmentId): JsonResponse|StreamedResponse
    {
        $assignment = DB::table('assignments')
            ->where('id', $assignmentId)
            ->where('course_id', $courseId)
            ->first();

        if (!$assignment) {
            return response()->json(['message' => 'الواجب غير موجود.'], 404);
        }
        if ($deny = $this->assertBranchAccess($request, (int) $assignment->branch_id)) {
            return $deny;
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

    public function assignmentSubmissions(Request $request, int $courseId, int $assignmentId): JsonResponse
    {
        $assignment = DB::table('assignments')
            ->where('id', $assignmentId)
            ->where('course_id', $courseId)
            ->first();

        if (!$assignment) {
            return response()->json(['message' => 'الواجب غير موجود.'], 404);
        }
        if ($deny = $this->assertBranchAccess($request, (int) $assignment->branch_id)) {
            return $deny;
        }

        $submissions = DB::table('assignment_submissions')
            ->join('students', 'assignment_submissions.student_id', '=', 'students.id')
            ->select(
                'assignment_submissions.id',
                'assignment_submissions.branch_id',
                'assignment_submissions.assignment_id',
                'assignment_submissions.student_id',
                'students.full_name as student_name',
                'students.academic_code',
                'students.grade_level',
                'assignment_submissions.notes',
                'assignment_submissions.file_path',
                'assignment_submissions.file_name',
                'assignment_submissions.file_mime',
                'assignment_submissions.file_size',
                'assignment_submissions.submitted_at'
            )
            ->where('assignment_submissions.assignment_id', $assignment->id)
            ->orderByDesc('assignment_submissions.submitted_at')
            ->orderByDesc('assignment_submissions.id')
            ->get()
            ->map(function ($s) {
                $s->has_file = !empty($s->file_path);
                unset($s->file_path);
                return $s;
            });

        return response()->json(['data' => $submissions]);
    }

    public function downloadSubmission(Request $request, int $courseId, int $assignmentId, int $submissionId): JsonResponse|StreamedResponse
    {
        $assignment = DB::table('assignments')
            ->where('id', $assignmentId)
            ->where('course_id', $courseId)
            ->first();

        if (!$assignment) {
            return response()->json(['message' => 'الواجب غير موجود.'], 404);
        }
        if ($deny = $this->assertBranchAccess($request, (int) $assignment->branch_id)) {
            return $deny;
        }

        $submission = DB::table('assignment_submissions')
            ->where('id', $submissionId)
            ->where('assignment_id', $assignment->id)
            ->first();

        if (!$submission) {
            return response()->json(['message' => 'التسليم غير موجود.'], 404);
        }
        if (empty($submission->file_path) || !Storage::disk('local')->exists($submission->file_path)) {
            return response()->json(['message' => 'ملف التسليم غير متوفر.'], 404);
        }

        return Storage::disk('local')->download(
            $submission->file_path,
            $submission->file_name ?: 'submission',
            ['Content-Type' => $submission->file_mime ?: 'application/octet-stream']
        );
    }

    /**
     * Validate magic bytes for PDF/PNG/JPEG/WebP (up to 8MB) and store on local disk.
     */
    public static function storeMediaBase64(string $base64, string $directory, ?string $originalName = null): array
    {
        $raw = preg_replace('/^data:(application\/pdf|image\/(png|jpeg|jpg|webp));base64,/i', '', trim($base64)) ?? '';
        $bytes = base64_decode($raw, true);
        if ($bytes === false || strlen($bytes) < 5) {
            return ['error' => 'الملف المرفق غير صالح.'];
        }
        if (strlen($bytes) > 8 * 1024 * 1024) {
            return ['error' => 'حجم الملف يتجاوز الحد الأقصى المسموح (8 ميجابايت).'];
        }

        $ext = null;
        $mime = null;
        if (str_starts_with($bytes, '%PDF')) {
            $ext = 'pdf';
            $mime = 'application/pdf';
        } elseif (strlen($bytes) >= 8 && str_starts_with($bytes, "\x89PNG\r\n\x1a\n")) {
            $ext = 'png';
            $mime = 'image/png';
        } elseif (str_starts_with($bytes, "\xFF\xD8\xFF")) {
            $ext = 'jpg';
            $mime = 'image/jpeg';
        } elseif (strlen($bytes) >= 12 && str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP') {
            $ext = 'webp';
            $mime = 'image/webp';
        }

        if ($ext === null || $mime === null) {
            return ['error' => 'صيغة الملف يجب أن تكون PDF أو PNG أو JPEG أو WebP.'];
        }

        $safeName = $originalName ? basename(trim($originalName)) : "attachment.{$ext}";
        if ($safeName === '') {
            $safeName = "attachment.{$ext}";
        }

        $path = trim($directory, '/') . '/' . Str::uuid() . ".{$ext}";
        Storage::disk('local')->put($path, $bytes);

        return [
            'path' => $path,
            'name' => $safeName,
            'mime' => $mime,
            'size' => strlen($bytes),
        ];
    }

    public function uploadPdf(Request $request, int $courseId): JsonResponse
    {
        $course = DB::table('courses')->where('id', $courseId)->first();
        if (!$course) {
            return response()->json(['message' => 'المادة غير موجودة.'], 404);
        }
        if ($deny = $this->assertBranchAccess($request, (int) $course->branch_id)) {
            return $deny;
        }

        $validated = $request->validate([
            'title' => ['required', 'string', 'max:180'],
            'pdf' => ['required_without:pdf_base64', 'file', 'mimes:pdf', 'max:8192'],
            'pdf_base64' => ['required_without:pdf', 'string', 'max:11200000'],
            'file_name' => ['nullable', 'string', 'max:200'],
        ]);

        if ($request->hasFile('pdf')) {
            $file = $request->file('pdf');
            $bytes = (string) file_get_contents($file->getRealPath());
            $origName = $file->getClientOriginalName() ?: 'material.pdf';
        } else {
            $rawB64 = preg_replace('/^data:application\/pdf;base64,/i', '', (string) $validated['pdf_base64']) ?? '';
            $bytes = base64_decode($rawB64, true);
            if ($bytes === false || strlen($bytes) < 5 || !str_starts_with($bytes, '%PDF')) {
                return response()->json(['message' => 'الملف المرفق ليس PDF صالحاً.'], 422);
            }
            if (strlen($bytes) > 8 * 1024 * 1024) {
                return response()->json(['message' => 'حجم ملف PDF يتجاوز الحد الأقصى المسموح (8 ميجابايت).'], 422);
            }
            $origName = $validated['file_name'] ?? 'material.pdf';
        }

        $fileHash = hash('sha256', $bytes);
        $path = "course_materials/{$course->id}/" . Str::uuid() . '.pdf';
        Storage::disk('local')->put($path, $bytes);

        $erpUser = $request->attributes->get('erp_user');
        $matId = DB::table('course_materials')->insertGetId([
            'branch_id' => $course->branch_id,
            'course_id' => $course->id,
            'title' => $validated['title'],
            'file_name' => basename($origName),
            'file_path' => $path,
            'file_size' => strlen($bytes),
            'file_hash' => $fileHash,
            'extracted_text' => null,
            'uploaded_by_user_id' => $erpUser['id'] ?? 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json([
            'id' => $matId,
            'course_id' => $course->id,
            'title' => $validated['title'],
            'file_name' => basename($origName),
            'file_size' => strlen($bytes),
            'message' => 'تم رفع ملف المقرر (PDF) بنجاح وأصبح متاحاً للمعلم والـ AI.',
        ], 201);
    }

    public function downloadPdf(Request $request, int $courseId, int $materialId): JsonResponse|StreamedResponse
    {
        $material = DB::table('course_materials')
            ->where('id', $materialId)
            ->where('course_id', $courseId)
            ->first();

        if (!$material) {
            return response()->json(['message' => 'ملف المقرر غير موجود.'], 404);
        }
        if ($deny = $this->assertBranchAccess($request, (int) $material->branch_id)) {
            return $deny;
        }
        if (!Storage::disk('local')->exists($material->file_path)) {
            return response()->json(['message' => 'الملف غير متوفر على الخادم.'], 404);
        }

        return Storage::disk('local')->download($material->file_path, $material->file_name, [
            'Content-Type' => 'application/pdf',
        ]);
    }

    public function visuals(Request $request, int $courseId): JsonResponse
    {
        $course = DB::table('courses')->where('id', $courseId)->first();
        if (!$course) {
            return response()->json(['message' => 'المادة غير موجودة.'], 404);
        }
        if ($deny = $this->assertBranchAccess($request, (int) $course->branch_id)) {
            return $deny;
        }

        $visuals = DB::table('lesson_visual_assets')
            ->where('course_id', $course->id)
            ->orderByDesc('id')
            ->get()
            ->map(function ($v) {
                $v->payload = $v->payload_json ? json_decode($v->payload_json, true) : null;
                $v->image_url = !empty($v->file_path)
                    ? "/api/v1/courses/{$v->course_id}/visuals/{$v->id}/image"
                    : null;
                return $v;
            });

        return response()->json(['data' => $visuals]);
    }

    public function visualImage(Request $request, int $courseId, int $visualId): JsonResponse|Response
    {
        $asset = DB::table('lesson_visual_assets')
            ->where('id', $visualId)
            ->where('course_id', $courseId)
            ->first();

        if (!$asset) {
            return response()->json(['message' => 'الوسيلة البصرية غير موجودة.'], 404);
        }
        if ($deny = $this->assertBranchAccess($request, (int) $asset->branch_id)) {
            return $deny;
        }
        if (empty($asset->file_path) || !Storage::disk('local')->exists($asset->file_path)) {
            return response()->json(['message' => 'ملف الصورة غير متوفر على الخادم.'], 404);
        }

        $bytes = (string) Storage::disk('local')->get($asset->file_path);
        return response($bytes, 200, [
            'Content-Type' => BankReconciliationController::detectImageMime($bytes),
            'Cache-Control' => 'private, max-age=3600',
        ]);
    }
}
