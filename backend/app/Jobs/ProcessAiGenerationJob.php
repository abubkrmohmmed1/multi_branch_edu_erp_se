<?php

namespace App\Jobs;

use App\Services\Ai\GeminiProxyService;
use App\Services\Ai\PdfSliceService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class ProcessAiGenerationJob implements ShouldQueue
{
    use Queueable;

    /**
     * EDoS protection: never retry failed external LLM calls automatically.
     */
    public int $tries = 1;
    public int $maxExceptions = 1;
    public int $timeout = 80;

    public function __construct(
        public readonly int $generationId,
        public readonly string $sourceText,
        public readonly int $reservedTokensEstimate,
        public readonly int $questionCount = 5
    ) {
    }

    public function handle(GeminiProxyService $gemini, PdfSliceService $pdfSlicer): void
    {
        $gen = DB::table('ai_generations')->where('id', $this->generationId)->first();
        if (!$gen || in_array($gen->status, ['approved', 'rejected', 'draft'], true)) {
            return;
        }

        DB::table('ai_generations')->where('id', $gen->id)->update([
            'status' => 'processing',
            'updated_at' => now(),
        ]);

        $course = $gen->course_id ? DB::table('courses')->where('id', $gen->course_id)->first() : null;
        $lesson = $gen->lesson_id ? DB::table('lessons')->where('id', $gen->lesson_id)->first() : null;
        $pdfBase64 = null;

        if (!empty($gen->material_id)) {
            $mat = DB::table('course_materials')->where('id', $gen->material_id)->first();
            if ($mat && Storage::disk('local')->exists($mat->file_path)) {
                $rawPdf = (string) Storage::disk('local')->get($mat->file_path);
                $pdfBase64 = $pdfSlicer->sliceBytesToBase64(
                    $rawPdf,
                    $gen->page_from !== null ? (int) $gen->page_from : null,
                    $gen->page_to !== null ? (int) $gen->page_to : null
                );
            }
        }

        $usageMonth = $gen->created_at
            ? \Carbon\Carbon::parse($gen->created_at)->format('Y-m')
            : now()->format('Y-m');

        try {
            $subjectName = $course?->subject_name ?? 'مادة دراسية';
            $gradeLevel = $course?->grade_level ?? 'عام';
            $lessonTitle = $lesson?->title ?? ($course?->title ?? 'الدرس');

            $visualFilePath = null;

            if ($gen->action_type === 'visual_illustration') {
                $vis = $gemini->generateVisualIllustration(
                    subjectName: $subjectName,
                    gradeLevel: $gradeLevel,
                    lessonTitle: $lessonTitle,
                    sourceText: $this->sourceText,
                    pdfBase64: $pdfBase64
                );

                if (!empty($vis['image_bytes']) && $gen->course_id) {
                    $ext = match ($vis['mime']) {
                        'image/jpeg' => 'jpg',
                        'image/webp' => 'webp',
                        default => 'png',
                    };
                    $visualFilePath = "lesson_visuals/{$gen->course_id}/gen_{$gen->id}.{$ext}";
                    Storage::disk('local')->put($visualFilePath, $vis['image_bytes']);
                }

                $effectiveKind = ($visualFilePath !== null && ($vis['kind'] ?? '') === 'raster')
                    ? 'raster'
                    : 'interactive_json';

                $result = [
                    'payload' => [
                        'kind' => $effectiveKind,
                        'title' => $vis['title'],
                        'title_ar' => $vis['title_ar'],
                        'caption_ar' => $vis['caption_ar'],
                        'summary_ar' => $vis['summary_ar'],
                        'prompt_en' => $vis['prompt_en'],
                        'hotspots' => $vis['hotspots'],
                        'scene_type' => $vis['scene_type'],
                        'nodes' => $vis['nodes'],
                        'edges' => $vis['edges'],
                        'fallback_mode' => $vis['fallback_mode'],
                        'file_path' => $visualFilePath,
                        'mime' => $vis['mime'],
                    ],
                    'model' => $vis['model'],
                    'prompt_tokens' => $vis['prompt_tokens'],
                    'output_tokens' => $vis['output_tokens'],
                ];
            } else {
                $result = $gemini->generateStructured(
                    actionType: $gen->action_type,
                    subjectName: $subjectName,
                    gradeLevel: $gradeLevel,
                    sourceText: $this->sourceText,
                    questionCount: $this->questionCount,
                    pdfBase64: $pdfBase64
                );
            }

            $actualTokens = (int) $result['prompt_tokens'] + (int) $result['output_tokens'];
            $tokenDelta = $actualTokens - $this->reservedTokensEstimate;

            DB::transaction(function () use ($gen, $result, $usageMonth, $tokenDelta, $visualFilePath, $lessonTitle) {
                $payload = is_array($result['payload'] ?? null) ? $result['payload'] : [];

                if (in_array($gen->action_type, ['visual_diagram', 'visual_illustration'], true) && $gen->course_id) {
                    $isIllustration = $gen->action_type === 'visual_illustration';
                    $assetKind = ($isIllustration && $visualFilePath !== null) ? 'raster' : 'interactive_json';
                    $payload['kind'] = $assetKind;

                    $visualAssetId = DB::table('lesson_visual_assets')->insertGetId([
                        'branch_id' => $gen->branch_id,
                        'course_id' => $gen->course_id,
                        'lesson_id' => $gen->lesson_id,
                        'ai_generation_id' => $gen->id,
                        'kind' => $assetKind,
                        'title' => mb_substr((string) ($payload['title_ar'] ?? $payload['title'] ?? $lessonTitle), 0, 180),
                        'caption_ar' => $payload['caption_ar'] ?? $payload['summary_ar'] ?? null,
                        'prompt_en' => $payload['prompt_en'] ?? null,
                        'payload_json' => json_encode($payload, JSON_UNESCAPED_UNICODE),
                        'file_path' => $visualFilePath,
                        'status' => 'draft',
                        'created_by_user_id' => $gen->created_by_user_id,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);

                    $payload['visual_asset_id'] = $visualAssetId;
                    if ($visualFilePath !== null) {
                        $payload['image_url'] = "/api/v1/courses/{$gen->course_id}/visuals/{$visualAssetId}/image";
                    }

                    DB::table('lesson_visual_assets')->where('id', $visualAssetId)->update([
                        'payload_json' => json_encode($payload, JSON_UNESCAPED_UNICODE),
                        'updated_at' => now(),
                    ]);
                }

                DB::table('ai_generations')->where('id', $gen->id)->update([
                    'status' => 'draft',
                    'result_payload' => json_encode($payload, JSON_UNESCAPED_UNICODE),
                    'prompt_tokens' => $result['prompt_tokens'],
                    'output_tokens' => $result['output_tokens'],
                    'model_name' => $result['model'],
                    'error_message' => null,
                    'updated_at' => now(),
                ]);

                $usage = DB::table('ai_monthly_usages')
                    ->where('usage_month', $usageMonth)
                    ->where('pool', 'staff')
                    ->lockForUpdate()
                    ->first();

                if ($usage) {
                    $updatedTokens = max(0, (int) $usage->tokens_used + $tokenDelta);
                    DB::table('ai_monthly_usages')->where('id', $usage->id)->update([
                        'tokens_used' => $updatedTokens,
                        'updated_at' => now(),
                    ]);
                }
            });
        } catch (\Throwable $e) {
            // Refund reserved budget on failure so failed calls do not exhaust quota unfairly.
            DB::transaction(function () use ($gen, $e, $usageMonth) {
                DB::table('ai_generations')->where('id', $gen->id)->update([
                    'status' => 'failed',
                    'error_message' => mb_substr($e->getMessage(), 0, 240),
                    'updated_at' => now(),
                ]);

                $usage = DB::table('ai_monthly_usages')
                    ->where('usage_month', $usageMonth)
                    ->where('pool', 'staff')
                    ->lockForUpdate()
                    ->first();

                if ($usage) {
                    $updates = [
                        'requests_used' => max(0, (int) $usage->requests_used - 1),
                        'tokens_used' => max(0, (int) $usage->tokens_used - $this->reservedTokensEstimate),
                        'updated_at' => now(),
                    ];
                    if (in_array($gen->action_type, ['visual_diagram', 'visual_illustration'], true) && isset($usage->visuals_used)) {
                        $updates['visuals_used'] = max(0, (int) $usage->visuals_used - 1);
                    }
                    DB::table('ai_monthly_usages')->where('id', $usage->id)->update($updates);
                }
            });
        }
    }
}
