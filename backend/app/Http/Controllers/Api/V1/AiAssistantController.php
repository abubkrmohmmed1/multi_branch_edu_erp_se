<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Jobs\ProcessAiGenerationJob;
use App\Services\Ai\GeminiProxyService;
use App\Traits\EnforcesBranchIsolation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AiAssistantController extends Controller
{
    use EnforcesBranchIsolation;

    public function index(Request $request): JsonResponse
    {
        $query = DB::table('ai_generations')
            ->leftJoin('courses', 'ai_generations.course_id', '=', 'courses.id')
            ->select('ai_generations.*', 'courses.subject_name', 'courses.grade_level');

        if ($branchId = $this->resolveScopedBranchId($request)) {
            $query->where('ai_generations.branch_id', $branchId);
        }

        if ($request->filled('course_id')) {
            $query->where('ai_generations.course_id', (int) $request->input('course_id'));
        }

        $generations = $query->orderByDesc('ai_generations.id')->limit(30)->get();
        $visualGenIds = $generations
            ->filter(fn ($g) => in_array($g->action_type, ['visual_diagram', 'visual_illustration'], true))
            ->pluck('id')
            ->all();
        $visualAssetsByGen = empty($visualGenIds)
            ? collect()
            : DB::table('lesson_visual_assets')
                ->whereIn('ai_generation_id', $visualGenIds)
                ->get()
                ->keyBy('ai_generation_id');

        $generations = $generations->map(fn ($g) => $this->hydrateGenerationPayload($g, $visualAssetsByGen->get($g->id)));

        $settings = DB::table('institution_settings')->first();
        $usageMonth = now()->format('Y-m');
        $usage = DB::table('ai_monthly_usages')
            ->where('usage_month', $usageMonth)
            ->where('pool', 'staff')
            ->first();

        return response()->json([
            'data' => $generations,
            'quota' => [
                'usage_month' => $usageMonth,
                'pool' => 'staff',
                'requests_used' => (int) ($usage?->requests_used ?? 0),
                'requests_limit' => (int) ($settings?->ai_monthly_request_limit ?? 100),
                'tokens_used' => (int) ($usage?->tokens_used ?? 0),
                'tokens_limit' => (int) ($settings?->ai_monthly_token_limit ?? 250000),
                'visuals_used' => (int) ($usage?->visuals_used ?? 0),
                'visuals_limit' => (int) ($settings?->ai_monthly_visual_limit ?? 100),
                'max_input_chars' => (int) ($settings?->ai_max_input_chars ?? 12000),
            ],
        ]);
    }

    public function generate(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'course_id' => ['required', 'integer', 'exists:courses,id'],
            'lesson_id' => ['nullable', 'integer', 'exists:lessons,id'],
            'material_id' => ['nullable', 'integer', 'exists:course_materials,id'],
            'action_type' => ['required', 'in:divide_lessons,lesson_summary,flashcards,exam_questions,visual_diagram,visual_illustration'],
            'source_text' => ['required_without:material_id', 'nullable', 'string'],
            'question_count' => ['nullable', 'integer', 'min:1', 'max:15'],
            'page_from' => ['nullable', 'integer', 'min:1'],
            'page_to' => ['nullable', 'integer', 'min:1'],
        ]);

        $pageFrom = isset($validated['page_from']) ? (int) $validated['page_from'] : null;
        $pageTo = isset($validated['page_to']) ? (int) $validated['page_to'] : null;
        if ($pageFrom !== null && $pageTo !== null && $pageTo < $pageFrom) {
            return response()->json(['message' => 'رقم الصفحة النهائية يجب أن يكون أكبر من أو يساوي صفحة البداية.'], 422);
        }

        $course = DB::table('courses')->where('id', $validated['course_id'])->first();
        if ($deny = $this->assertBranchAccess($request, (int) $course->branch_id)) {
            return $deny;
        }

        $material = null;
        if (!empty($validated['material_id'])) {
            $material = DB::table('course_materials')
                ->where('id', $validated['material_id'])
                ->where('course_id', $course->id)
                ->first();
            if (!$material) {
                return response()->json(['message' => 'ملف الـ PDF المحدد لا يتبع لهذه المادة.'], 422);
            }
            if ((int) $material->file_size > 5 * 1024 * 1024) {
                return response()->json(['message' => 'حجم ملف PDF للمعالجة بالذكاء الاصطناعي يجب ألا يتجاوز 5 ميجابايت لحماية الرصيد.'], 422);
            }
        }

        $settings = DB::table('institution_settings')->first();
        $maxChars = (int) ($settings?->ai_max_input_chars ?? config('services.gemini.max_input_chars', 12000));
        $sourceText = trim((string) ($validated['source_text'] ?? ''));

        if ($material === null && mb_strlen($sourceText) < 20) {
            return response()->json(['message' => 'أدخل نص الدرس (20 حرفاً على الأقل) أو اختر ملف PDF للمادة.'], 422);
        }

        if (mb_strlen($sourceText) > $maxChars) {
            return response()->json([
                'message' => "طول النص المدخل يتجاوز الحد المسموح به للحماية ({$maxChars} حرف).",
            ], 422);
        }

        $questionCount = (int) ($validated['question_count'] ?? 5);
        $lessonId = $validated['lesson_id'] ?? null;
        $materialId = $material?->id;
        $materialHash = $material?->file_hash ?? 'no-pdf';
        $actionType = $validated['action_type'];
        $inputHash = hash('sha256', "{$course->id}|{$lessonId}|{$materialId}|{$materialHash}|{$pageFrom}|{$pageTo}|{$actionType}|{$questionCount}|{$sourceText}");

        // Generate-Once DB Cache: zero upstream cost when same curriculum content was already processed
        $cached = DB::table('ai_generations')
            ->where('course_id', $course->id)
            ->where('action_type', $actionType)
            ->where('input_hash', $inputHash)
            ->whereIn('status', ['draft', 'approved'])
            ->orderByDesc('id')
            ->first();

        if ($cached) {
            $cached = $this->hydrateGenerationPayload($cached);
            return response()->json([
                'cached' => true,
                'message' => 'تم استرجاع المخرجات المحفوظة مسبقاً من الكاش بدون استهلاك رصيد جديد.',
                'generation' => $cached,
            ]);
        }

        // Expire any stale zombie jobs (> 90s) caused by crashed/killed PHP workers
        DB::table('ai_generations')
            ->whereIn('status', ['pending', 'processing'])
            ->where('updated_at', '<', now()->subSeconds(90))
            ->update([
                'status' => 'failed',
                'error_message' => 'انتهت مهلة معالجة الطلب السابق، يمكنك المحاولة مجدداً.',
                'updated_at' => now(),
            ]);

        // Deduplicate concurrent identical in-flight requests
        $inFlight = DB::table('ai_generations')
            ->where('course_id', $course->id)
            ->where('action_type', $actionType)
            ->where('input_hash', $inputHash)
            ->whereIn('status', ['pending', 'processing'])
            ->first();

        if ($inFlight) {
            return response()->json([
                'deduplicated' => true,
                'message' => 'الطلب قيد المعالجة بالفعل.',
                'generation' => $inFlight,
            ], 202);
        }

        if (GeminiProxyService::isCircuitOpen()) {
            return response()->json([
                'message' => 'الذكاء الاصطناعي في وضع التهدئة المؤقتة لحماية المفاتيح والميزانية. حاول بعد دقائق.',
            ], 503);
        }

        $erpUser = $request->attributes->get('erp_user');
        $reqLimit = (int) ($settings?->ai_monthly_request_limit ?? 100);
        $tokLimit = (int) ($settings?->ai_monthly_token_limit ?? 250000);
        $visualLimit = (int) ($settings?->ai_monthly_visual_limit ?? 100);
        $enforceQuota = (bool) ($settings?->ai_enforce_monthly_quota ?? true);
        $isVisual = in_array($actionType, ['visual_diagram', 'visual_illustration'], true);
        $usageMonth = now()->format('Y-m');
        $pdfTokenEstimate = $material ? min(20000, max(1000, (int) ceil(($material->file_size ?? 0) / 150))) : 0;
        $estimatedTokens = min(
            (int) config('services.gemini.max_output_tokens', 2048) + (int) ceil(mb_strlen($sourceText) / 3) + $pdfTokenEstimate,
            24000
        );

        // Atomic Budget Reservation BEFORE Queue Dispatch (EDoS Race Protection)
        $reservation = DB::transaction(function () use (
            $usageMonth,
            $reqLimit,
            $tokLimit,
            $visualLimit,
            $enforceQuota,
            $isVisual,
            $estimatedTokens,
            $course,
            $lessonId,
            $material,
            $pageFrom,
            $pageTo,
            $erpUser,
            $actionType,
            $inputHash,
            $sourceText
        ) {
            $usage = DB::table('ai_monthly_usages')
                ->where('usage_month', $usageMonth)
                ->where('pool', 'staff')
                ->lockForUpdate()
                ->first();
            if (!$usage) {
                DB::table('ai_monthly_usages')->insertOrIgnore([
                    'usage_month' => $usageMonth,
                    'pool' => 'staff',
                    'requests_used' => 0,
                    'tokens_used' => 0,
                    'visuals_used' => 0,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $usage = DB::table('ai_monthly_usages')
                    ->where('usage_month', $usageMonth)
                    ->where('pool', 'staff')
                    ->lockForUpdate()
                    ->first();
            }

            if (
                $enforceQuota
                && (
                    (int) $usage->requests_used >= $reqLimit
                    || ((int) $usage->tokens_used + $estimatedTokens) > $tokLimit
                    || ($isVisual && (int) ($usage->visuals_used ?? 0) >= $visualLimit)
                )
            ) {
                return ['quota_exceeded' => true];
            }

            DB::table('ai_monthly_usages')->where('id', $usage->id)->update([
                'requests_used' => (int) $usage->requests_used + 1,
                'tokens_used' => (int) $usage->tokens_used + $estimatedTokens,
                'visuals_used' => (int) ($usage->visuals_used ?? 0) + ($isVisual ? 1 : 0),
                'updated_at' => now(),
            ]);

            $preview = $material
                ? "PDF: {$material->title}" . ($sourceText !== '' ? " — " . mb_substr($sourceText, 0, 120) : '')
                : mb_substr($sourceText, 0, 180);

            $genId = DB::table('ai_generations')->insertGetId([
                'branch_id' => $course->branch_id,
                'course_id' => $course->id,
                'lesson_id' => $lessonId,
                'material_id' => $material?->id,
                'page_from' => $pageFrom,
                'page_to' => $pageTo,
                'created_by_user_id' => $erpUser['id'],
                'action_type' => $actionType,
                'input_hash' => $inputHash,
                'input_preview' => $preview,
                'status' => 'pending',
                'model_name' => (string) config('services.gemini.model', 'gemini-flash-lite-latest'),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return ['quota_exceeded' => false, 'id' => $genId];
        });

        if ($reservation['quota_exceeded']) {
            return response()->json([
                'message' => 'تم استنفاد حصة الذكاء الاصطناعي الشهرية للمؤسسة. يرجى التواصل مع مقدم الخدمة (المطور).',
            ], 429);
        }

        ProcessAiGenerationJob::dispatch(
            (int) $reservation['id'],
            $sourceText,
            $estimatedTokens,
            $questionCount
        );

        $fresh = DB::table('ai_generations')->where('id', $reservation['id'])->first();
        if ($fresh) {
            $fresh = $this->hydrateGenerationPayload($fresh);
        }

        $status = $fresh?->status ?? 'pending';
        if (in_array($status, ['pending', 'processing'], true)) {
            $statusCode = 202;
            $msg = 'تمت جدولة الطلب في طابور المعالجة وسيظهر فور الانتهاء.';
        } elseif ($status === 'failed') {
            $statusCode = 502;
            $msg = $fresh?->error_message ?: 'تعذر إتمام التوليد من مزود الذكاء الاصطناعي.';
        } else {
            $statusCode = 201;
            $msg = 'تم توليد المسودة بنجاح وتحتاج لمراجعتك واعتمادها.';
        }

        return response()->json([
            'cached' => false,
            'message' => $msg,
            'generation' => $fresh,
        ], $statusCode);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $gen = DB::table('ai_generations')->where('id', $id)->first();
        if (!$gen) {
            return response()->json(['message' => 'السجل غير موجود.'], 404);
        }
        if ($deny = $this->assertBranchAccess($request, (int) $gen->branch_id)) {
            return $deny;
        }
        $gen = $this->hydrateGenerationPayload($gen);

        return response()->json(['generation' => $gen]);
    }

    public function approve(Request $request, int $id): JsonResponse
    {
        $gen = DB::table('ai_generations')->where('id', $id)->first();
        if (!$gen) {
            return response()->json(['message' => 'المسودة غير موجودة.'], 404);
        }
        if ($deny = $this->assertBranchAccess($request, (int) $gen->branch_id)) {
            return $deny;
        }
        if ($gen->status !== 'draft') {
            return response()->json(['message' => 'يمكن اعتماد المسودات المكتملة فقط.'], 422);
        }

        $validated = $request->validate([
            'exam_id' => ['nullable', 'integer', 'exists:exams,id'],
            'lesson_id' => ['nullable', 'integer', 'exists:lessons,id'],
            'save_to_bank' => ['nullable', 'boolean'],
            'title' => ['nullable', 'string', 'max:180'],
            'caption_ar' => ['nullable', 'string', 'max:2000'],
        ]);

        $payload = json_decode((string) $gen->result_payload, true) ?? [];
        $erpUser = $request->attributes->get('erp_user');
        $course = $gen->course_id ? DB::table('courses')->where('id', $gen->course_id)->first() : null;
        $targetLessonId = $validated['lesson_id'] ?? $gen->lesson_id;

        if (!empty($validated['exam_id'])) {
            $exam = DB::table('exams')->where('id', $validated['exam_id'])->first();
            if (!$exam || (int) $exam->branch_id !== (int) $gen->branch_id) {
                return response()->json(['message' => 'الامتحان المختار لا يتبع لنفس الفرع.'], 403);
            }
        }

        $appliedCount = DB::transaction(function () use ($gen, $payload, $erpUser, $course, $validated, $targetLessonId) {
            $count = 0;

            if ($gen->action_type === 'divide_lessons' && $course) {
                $maxOrder = (int) DB::table('lessons')->where('course_id', $course->id)->max('lesson_order');
                foreach (($payload['lessons'] ?? []) as $item) {
                    $maxOrder++;
                    DB::table('lessons')->insert([
                        'course_id' => $course->id,
                        'unit_name' => $item['unit_name'] ?? 'وحدة مقترحة',
                        'title' => $item['title'] ?? 'درس مقترح',
                        'content_summary' => $item['content_summary'] ?? null,
                        'lesson_order' => (int) ($item['lesson_order'] ?? $maxOrder),
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                    $count++;
                }
            } elseif ($gen->action_type === 'lesson_summary' && $course) {
                $summary = trim((string) ($payload['summary'] ?? ''));
                $points = $payload['key_points'] ?? [];
                if (!empty($points) && is_array($points)) {
                    $summary .= "\n• " . implode("\n• ", $points);
                }
                if ($targetLessonId) {
                    DB::table('lessons')->where('id', $targetLessonId)->where('course_id', $course->id)->update([
                        'ai_summary' => trim($summary),
                        'ai_summary_approved' => true,
                        'updated_at' => now(),
                    ]);
                    $preSeedPayload = [
                        'explanation' => trim($summary),
                        'example' => is_array($points) && isset($points[0]) ? (string) $points[0] : '',
                        'key_takeaway' => is_array($points) && isset($points[1]) ? (string) $points[1] : (is_array($points) && isset($points[0]) ? (string) $points[0] : ''),
                    ];
                    DB::table('ai_student_study_caches')->updateOrInsert(
                        [
                            'lesson_id' => $targetLessonId,
                            'action_type' => 'explain_simple',
                            'question_hash' => hash('sha256', "{$targetLessonId}|explain_simple|"),
                        ],
                        [
                            'result_payload' => json_encode($preSeedPayload, JSON_UNESCAPED_UNICODE),
                            'model_name' => $gen->model_name ?? 'teacher-approved',
                            'prompt_tokens' => 0,
                            'output_tokens' => 0,
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]
                    );
                    $count = 1;
                } else {
                    $maxOrder = (int) DB::table('lessons')->where('course_id', $course->id)->max('lesson_order');
                    DB::table('lessons')->insert([
                        'course_id' => $course->id,
                        'unit_name' => 'ملخصات المقرر',
                        'title' => 'ملخص درس مقترح بالذكاء الاصطناعي',
                        'content_summary' => mb_substr($summary, 0, 220),
                        'ai_summary' => trim($summary),
                        'ai_summary_approved' => true,
                        'lesson_order' => $maxOrder + 1,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                    $count = 1;
                }
            } elseif ($gen->action_type === 'flashcards' && $course) {
                foreach (($payload['flashcards'] ?? []) as $card) {
                    if (empty($card['front_text']) || empty($card['back_text'])) {
                        continue;
                    }
                    DB::table('flashcards')->insert([
                        'branch_id' => $gen->branch_id,
                        'course_id' => $course->id,
                        'lesson_id' => $targetLessonId,
                        'ai_generation_id' => $gen->id,
                        'front_text' => $card['front_text'],
                        'back_text' => $card['back_text'],
                        'is_approved' => true,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                    $count++;
                }
            } elseif ($gen->action_type === 'exam_questions' && $course) {
                $examOrder = !empty($validated['exam_id'])
                    ? (int) DB::table('exam_questions')->where('exam_id', $validated['exam_id'])->max('question_order')
                    : 0;
                $saveToBank = empty($validated['exam_id']) || !empty($validated['save_to_bank']);

                foreach (($payload['questions'] ?? []) as $q) {
                    if (empty($q['question_text'])) {
                        continue;
                    }
                    $qType = in_array($q['question_type'] ?? '', ['mcq', 'true_false', 'short_answer', 'essay', 'matching'], true)
                        ? $q['question_type']
                        : 'essay';

                    if (!empty($validated['exam_id'])) {
                        $examOrder++;
                        DB::table('exam_questions')->insert([
                            'exam_id' => $validated['exam_id'],
                            'branch_id' => $gen->branch_id,
                            'question_order' => $examOrder,
                            'question_type' => $qType,
                            'section_title' => 'أسئلة مقترحة بالذكاء الاصطناعي',
                            'question_text' => $q['question_text'],
                            'options' => isset($q['options']) ? json_encode($q['options'], JSON_UNESCAPED_UNICODE) : null,
                            'correct_answer' => $q['correct_answer'] ?? null,
                            'marks' => (float) ($q['marks'] ?? 2),
                            'lines_count' => 3,
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]);
                    }

                    if ($saveToBank) {
                        $bankType = in_array($qType, ['mcq', 'essay', 'true_false'], true) ? $qType : 'essay';
                        DB::table('question_bank')->insert([
                            'branch_id' => $gen->branch_id,
                            'grade_level' => $course->grade_level,
                            'subject_name' => $course->subject_name,
                            'question_text' => $q['question_text'],
                            'options' => isset($q['options']) ? json_encode($q['options'], JSON_UNESCAPED_UNICODE) : null,
                            'question_type' => $bankType,
                            'difficulty' => 'medium',
                            'answer_key' => $q['correct_answer'] ?? null,
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]);
                    }
                    $count++;
                }
            } elseif (in_array($gen->action_type, ['visual_diagram', 'visual_illustration'], true) && $course) {
                $hasFile = !empty($payload['file_path']);
                $kind = ($gen->action_type === 'visual_illustration' && $hasFile)
                    ? 'raster'
                    : 'interactive_json';

                $title = trim((string) ($validated['title'] ?? $payload['title_ar'] ?? $payload['title'] ?? ''));
                if ($title === '') {
                    $title = $gen->action_type === 'visual_diagram' ? 'مخطط تفاعلي ذكي' : 'رسم توضيحي ذكي';
                }
                $captionAr = $validated['caption_ar'] ?? $payload['caption_ar'] ?? $payload['summary_ar'] ?? null;

                $payload['kind'] = $kind;
                $payload['title_ar'] = $title;
                $payload['title'] = $title;

                $existingAsset = DB::table('lesson_visual_assets')
                    ->where('ai_generation_id', $gen->id)
                    ->first();

                if ($existingAsset) {
                    $visualAssetId = $existingAsset->id;
                    $payload['visual_asset_id'] = $visualAssetId;
                    if ($hasFile) {
                        $payload['image_url'] = "/api/v1/courses/{$course->id}/visuals/{$visualAssetId}/image";
                    }
                    DB::table('lesson_visual_assets')->where('id', $visualAssetId)->update([
                        'branch_id' => $gen->branch_id,
                        'course_id' => $course->id,
                        'lesson_id' => $targetLessonId,
                        'kind' => $kind,
                        'title' => mb_substr($title, 0, 180),
                        'caption_ar' => $captionAr,
                        'prompt_en' => $payload['prompt_en'] ?? null,
                        'payload_json' => json_encode($payload, JSON_UNESCAPED_UNICODE),
                        'file_path' => $payload['file_path'] ?? null,
                        'status' => 'approved',
                        'updated_at' => now(),
                    ]);
                } else {
                    $visualAssetId = DB::table('lesson_visual_assets')->insertGetId([
                        'branch_id' => $gen->branch_id,
                        'course_id' => $course->id,
                        'lesson_id' => $targetLessonId,
                        'ai_generation_id' => $gen->id,
                        'kind' => $kind,
                        'title' => mb_substr($title, 0, 180),
                        'caption_ar' => $captionAr,
                        'prompt_en' => $payload['prompt_en'] ?? null,
                        'payload_json' => json_encode($payload, JSON_UNESCAPED_UNICODE),
                        'file_path' => $payload['file_path'] ?? null,
                        'status' => 'approved',
                        'created_by_user_id' => $erpUser['id'] ?? null,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                    $payload['visual_asset_id'] = $visualAssetId;
                    if ($hasFile) {
                        $payload['image_url'] = "/api/v1/courses/{$course->id}/visuals/{$visualAssetId}/image";
                    }
                    DB::table('lesson_visual_assets')->where('id', $visualAssetId)->update([
                        'payload_json' => json_encode($payload, JSON_UNESCAPED_UNICODE),
                        'updated_at' => now(),
                    ]);
                }

                DB::table('ai_generations')->where('id', $gen->id)->update([
                    'result_payload' => json_encode($payload, JSON_UNESCAPED_UNICODE),
                    'updated_at' => now(),
                ]);
                $count = 1;
            }

            DB::table('ai_generations')->where('id', $gen->id)->update([
                'status' => 'approved',
                'approved_by_user_id' => $erpUser['id'],
                'approved_at' => now(),
                'updated_at' => now(),
            ]);

            return $count;
        });

        return response()->json([
            'id' => $gen->id,
            'status' => 'approved',
            'applied_count' => $appliedCount,
            'message' => 'تم اعتماد مخرجات الذكاء الاصطناعي ونشرها بنجاح.',
        ]);
    }

    public function reject(Request $request, int $id): JsonResponse
    {
        $gen = DB::table('ai_generations')->where('id', $id)->first();
        if (!$gen) {
            return response()->json(['message' => 'السجل غير موجود.'], 404);
        }
        if ($deny = $this->assertBranchAccess($request, (int) $gen->branch_id)) {
            return $deny;
        }

        DB::table('ai_generations')->where('id', $id)->update([
            'status' => 'rejected',
            'updated_at' => now(),
        ]);

        return response()->json(['id' => $id, 'status' => 'rejected', 'message' => 'تم رفض المسودة.']);
    }

    private function hydrateGenerationPayload(object $gen, ?object $visualAsset = null): object
    {
        $payload = $gen->result_payload ? json_decode((string) $gen->result_payload, true) : null;
        if (is_array($payload) && in_array($gen->action_type, ['visual_diagram', 'visual_illustration'], true)) {
            $asset = $visualAsset;
            if ($asset === null && !isset($payload['visual_asset_id'])) {
                $asset = DB::table('lesson_visual_assets')
                    ->where('ai_generation_id', $gen->id)
                    ->first();
            }
            if ($asset !== null) {
                $payload['visual_asset_id'] = $payload['visual_asset_id'] ?? $asset->id;
                $payload['kind'] = $payload['kind'] ?? (!empty($asset->file_path) ? 'raster' : 'interactive_json');
                if (!empty($asset->file_path) && empty($payload['image_url'])) {
                    $payload['image_url'] = "/api/v1/courses/{$asset->course_id}/visuals/{$asset->id}/image";
                }
            } elseif (!isset($payload['kind'])) {
                $payload['kind'] = ($gen->action_type === 'visual_illustration' && !empty($payload['file_path']))
                    ? 'raster'
                    : 'interactive_json';
            }
        }
        $gen->result_payload = $payload;
        return $gen;
    }
}
