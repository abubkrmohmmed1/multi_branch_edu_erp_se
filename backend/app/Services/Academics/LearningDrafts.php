<?php

namespace App\Services\Academics;

use App\Services\AuditLogger;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Throwable;

/** Draft authoring is independent of the choice of who may publish. */
final class LearningDrafts
{
    public function __construct(private Enrollment $enrollment, private LearningScope $scope, private LearningFiles $files) {}

    private function posts(object $pair): Builder
    {
        return DB::table('academic_learning_posts')->where(['section_id' => $pair->section_id, 'grade_subject_id' => $pair->grade_subject_id]);
    }

    public function index(object $actor, int $section, int $subject): array
    {
        $pair = $this->scope->teacher($actor, $section, $subject);
        $posts = $this->posts($pair)->orderByDesc('id')->simplePaginate(20, ['id', 'kind', 'title', 'due_on', 'state', 'published_at']);
        $sources = DB::table('academic_teacher_items as item')->leftJoin('academic_learning_posts as post', 'post.source_item_id', '=', 'item.id')
            ->where(['item.section_id' => $section, 'item.grade_subject_id' => $subject, 'item.kind' => 'homework'])->whereNull('post.id')
            ->orderByDesc('item.id')->limit(40)->get(['item.id', 'item.title', 'item.scheduled_on']);
        $today = Enrollment::today();

        return compact('pair', 'posts', 'sources', 'today');
    }

    public function show(object $actor, int $section, int $subject, int $id): array
    {
        $pair = $this->scope->teacher($actor, $section, $subject);
        $post = $this->posts($pair)->where('id', $id)->first() ?? abort(404);
        unset($post->file_path);

        return compact('pair', 'post');
    }

    public function create(Request $request, object $actor, int $section, int $subject): int
    {
        $this->scope->teacher($actor, $section, $subject);
        $data = $this->validate($request, true);
        $attachment = $this->prepareAttachment($data);
        try {
            return $this->enrollment->atomic(function () use ($request, $actor, $section, $subject, $data, $attachment): int {
                $pair = $this->scope->teacher($actor, $section, $subject);
                $source = null;
                if (isset($data['source_item_id'])) {
                    $source = DB::table('academic_teacher_items')->where(['id' => $data['source_item_id'], 'section_id' => $section, 'grade_subject_id' => $subject, 'kind' => 'homework'])->first() ?? abort(404);
                    if ($data['kind'] !== 'homework' || $this->posts($pair)->where('source_item_id', $source->id)->exists()) {
                        throw ValidationException::withMessages(['source_item_id' => 'اختار مسودة واجب ما اتضافت قبل كده.']);
                    }
                }
                $id = DB::table('academic_learning_posts')->insertGetId([
                    'section_id' => $section, 'grade_subject_id' => $subject, 'kind' => $data['kind'], 'source_item_id' => $source?->id,
                    'title' => $data['title'] ?? $source?->title, 'body' => $data['body'] ?? $source?->body ?? '',
                    'due_on' => $data['kind'] === 'homework' ? ($data['due_on'] ?? $source?->scheduled_on) : null,
                    'created_by' => $actor->id, 'created_at' => now(), 'updated_at' => now(),
                ] + $attachment);
                $this->audit($request, $pair, $id, 'created');

                return $id;
            });
        } catch (Throwable $error) {
            $this->deleteFile($attachment['file_path'] ?? null);
            throw $error;
        }
    }

    public function save(Request $request, object $actor, int $section, int $subject, int $id): void
    {
        $this->show($actor, $section, $subject, $id);
        $data = $this->validate($request, false);
        $remove = $request->boolean('remove_file');
        $attachment = $this->prepareAttachment($data);
        try {
            $previousFile = $this->enrollment->atomic(function () use ($request, $actor, $section, $subject, $id, $data, $attachment, $remove): ?string {
                $pair = $this->scope->teacher($actor, $section, $subject);
                $old = $this->posts($pair)->where('id', $id)->first() ?? abort(404);
                abort_unless($old->state === 'draft', 409, 'المحتوى القابل للتعديل لازم يكون مسودة.');
                if ((int) $old->revision !== (int) $data['revision']) {
                    throw ValidationException::withMessages(['revision' => 'المسودة اتحدّثت. افتحها تاني قبل الحفظ.']);
                }
                $values = $attachment ?: ($remove ? array_fill_keys(['file_path', 'file_name', 'file_type', 'file_size'], null) : []);
                DB::table('academic_learning_posts')->where('id', $id)->update([
                    'title' => $data['title'], 'body' => $data['body'], 'due_on' => $old->kind === 'homework' ? ($data['due_on'] ?? null) : null,
                    'revision' => (int) $old->revision + 1, 'updated_at' => now(),
                ] + $values);
                $this->audit($request, $pair, $id, 'saved');

                return $values === [] ? null : $old->file_path;
            });
        } catch (Throwable $error) {
            $this->deleteFile($attachment['file_path'] ?? null);
            throw $error;
        }
        $this->deleteFile($previousFile);
    }

    private function validate(Request $request, bool $new): array
    {
        return $request->validate([
            'title' => $new ? 'required_without:source_item_id|nullable|string|max:160' : 'required|string|max:160',
            'body' => $new ? 'required_without:source_item_id|nullable|string|max:8000' : 'required|string|max:8000',
            'due_on' => 'nullable|date_format:Y-m-d', 'file_base64' => 'nullable|string|max:11200000', 'file_name' => 'nullable|string|max:180',
        ] + ($new ? ['kind' => 'required|in:lesson,homework', 'source_item_id' => 'nullable|integer|min:1'] : ['revision' => 'required|integer|min:0', 'remove_file' => 'nullable|boolean']));
    }

    private function prepareAttachment(array $data): array
    {
        return isset($data['file_base64']) ? $this->files->store($data['file_base64'], $data['file_name'] ?? 'attachment') : [];
    }

    private function deleteFile(?string $path): void
    {
        if ($path !== null) {
            Storage::disk('local')->delete($path);
        }
    }

    private function audit(Request $request, object $pair, int $id, string $action): void
    {
        AuditLogger::logAction($request, 'academic_learning_draft_'.$action, 'academic_learning_post', $id,
            ['section_id' => (int) $pair->section_id, 'grade_subject_id' => (int) $pair->grade_subject_id], (int) $pair->branch_id);
    }
}
