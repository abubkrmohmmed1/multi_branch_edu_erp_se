<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use RuntimeException;

class SudaneseVisualPackService
{
    public function listPacks(): array
    {
        $packs = [];
        $defaultPath = database_path('data/sudanese_curriculum_packs.json');
        if (is_file($defaultPath)) {
            $decoded = json_decode((string) file_get_contents($defaultPath), true);
            if (is_array($decoded)) {
                $packs = array_merge($packs, $decoded);
            }
        }

        $customDir = storage_path('app/sudanese_visual_packs');
        if (is_dir($customDir)) {
            foreach (glob($customDir . '/*.json') ?: [] as $file) {
                $decoded = json_decode((string) file_get_contents($file), true);
                if (is_array($decoded)) {
                    if (isset($decoded['key'])) {
                        $packs[] = $decoded;
                    } else {
                        $packs = array_merge($packs, $decoded);
                    }
                }
            }
        }

        return $packs;
    }

    public function importPackToCourse(int $courseId, string $packKey, ?int $actorUserId = null): array
    {
        $course = DB::table('courses')->where('id', $courseId)->first();
        if (!$course) {
            throw new RuntimeException('المقرر غير موجود.');
        }

        $pack = collect($this->listPacks())->firstWhere('key', $packKey);
        if (!$pack) {
            throw new RuntimeException("الحزمة غير موجودة: {$packKey}");
        }

        return $this->importPackArrayToCourse($course, $pack, $actorUserId);
    }

    public function importFromFileToCourse(int $courseId, string $filePath, ?int $actorUserId = null): array
    {
        $course = DB::table('courses')->where('id', $courseId)->first();
        if (!$course) {
            throw new RuntimeException('المقرر غير موجود.');
        }
        if (!is_file($filePath)) {
            throw new RuntimeException("الملف غير موجود: {$filePath}");
        }
        $decoded = json_decode((string) file_get_contents($filePath), true);
        if (!is_array($decoded)) {
            throw new RuntimeException('تنسيق ملف JSON غير صالح.');
        }

        $pack = isset($decoded['visuals']) ? $decoded : ['visuals' => $decoded];
        return $this->importPackArrayToCourse($course, $pack, $actorUserId);
    }

    private function importPackArrayToCourse(object $course, array $pack, ?int $actorUserId): array
    {
        $imported = 0;
        $now = now();

        DB::transaction(function () use ($course, $pack, $actorUserId, $now, &$imported) {
            foreach ((array) ($pack['visuals'] ?? []) as $item) {
                $lessonId = null;
                $lessonTitle = trim((string) ($item['lesson_title'] ?? ''));
                if ($lessonTitle !== '') {
                    $lesson = DB::table('lessons')
                        ->where('course_id', $course->id)
                        ->where('title', $lessonTitle)
                        ->first();
                    if (!$lesson) {
                        $lessonId = DB::table('lessons')->insertGetId([
                            'course_id' => $course->id,
                            'unit_name' => 'حزمة المنهج السوداني',
                            'title' => $lessonTitle,
                            'content_summary' => (string) ($item['caption_ar'] ?? ''),
                            'lesson_order' => (int) DB::table('lessons')->where('course_id', $course->id)->count() + 1,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ]);
                    } else {
                        $lessonId = (int) $lesson->id;
                    }
                }

                $title = trim((string) ($item['title'] ?? 'مخطط تعليمي'));
                $exists = DB::table('lesson_visual_assets')
                    ->where('course_id', $course->id)
                    ->where('title', $title)
                    ->exists();
                if ($exists) {
                    continue;
                }

                DB::table('lesson_visual_assets')->insert([
                    'branch_id' => $course->branch_id,
                    'course_id' => $course->id,
                    'lesson_id' => $lessonId,
                    'kind' => (string) ($item['kind'] ?? 'diagram'),
                    'title' => $title,
                    'caption_ar' => (string) ($item['caption_ar'] ?? ''),
                    'prompt_en' => $item['prompt_en'] ?? null,
                    'payload_json' => isset($item['payload']) ? json_encode($item['payload'], JSON_UNESCAPED_UNICODE) : null,
                    'file_path' => $item['file_path'] ?? null,
                    'status' => 'approved',
                    'created_by_user_id' => $actorUserId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $imported++;
            }
        });

        return [
            'imported' => $imported,
            'course_id' => (int) $course->id,
        ];
    }
}
