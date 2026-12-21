<?php

namespace App\Services\Academics;

use App\Services\AuditLogger;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

final class LearningDelivery
{
    public function __construct(private LearningScope $scope, private LearningFiles $files, private Enrollment $enrollment) {}

    private function posts(object $placement): Builder
    {
        return DB::table('academic_learning_posts as post')
            ->join('academic_grade_subjects as gs', 'gs.id', '=', 'post.grade_subject_id')->join('academic_subjects as m', 'm.id', '=', 'gs.subject_id')
            ->where(['post.section_id' => $placement->section_id, 'gs.branch_year_id' => $placement->branch_year_id,
                'gs.grade_id' => $placement->grade_id, 'post.state' => 'published'])->whereNotNull('post.published_at')->where('post.published_at', '<=', now());
    }

    private function selected(object $placement, int $id): object
    {
        return $this->posts($placement)->where('post.id', $id)->first(['post.*', 'm.name as subject']) ?? abort(404);
    }

    private function submissions(object $placement, int $post): Builder
    {
        return DB::table('academic_homework_submissions')->where(['post_id' => $post, 'enrollment_id' => $placement->enrollment_id]);
    }

    private function status(object $post, ?object $hw, bool $assigned): ?string
    {
        if ($post->kind !== 'homework') {
            return null;
        }
        return $hw?->reviewed_at !== null ? 'reviewed' : ($hw !== null ? 'submitted' : (!$assigned ? 'reference' : (Enrollment::today() > $post->due_on ? 'late_pending' : 'pending')));
    }

    private function late(string $value, string $due): bool
    {
        return CarbonImmutable::parse($value, 'UTC')->setTimezone(config('app.school_timezone', 'Africa/Khartoum'))->toDateString() > $due;
    }

    private function assigned(object $placement, object $post): bool
    {
        return DB::table('academic_placements')->where('id', $placement->placement_id)->where('starts_on', '<=', $post->due_on)->exists();
    }

    public function index(object $actor, ?int $studentId = null): array
    {
        $student = $this->scope->portalStudent($actor, $studentId);
        $placement = $this->scope->placement($student);
        if (!$placement) {
            return ['student_id' => $student, 'placement' => null, 'posts' => null];
        }
        $joined = DB::table('academic_placements')->where('id', $placement->placement_id)->value('starts_on');
        $posts = $this->posts($placement)->leftJoin('academic_homework_submissions as hw', fn ($j) => $j->on('hw.post_id', '=', 'post.id')->where('hw.enrollment_id', $placement->enrollment_id))
            ->orderByDesc('post.published_at')->orderByDesc('post.id')->simplePaginate(25, ['post.id', 'post.kind', 'post.title', 'post.due_on', 'post.published_at',
                'm.name as subject', 'post.file_name', 'hw.id as submission_id', 'hw.submitted_at', 'hw.reviewed_at']);
        $posts->through(function ($p) use ($joined, $actor) {
            $receipt = $p->submission_id !== null ? $p : null;
            $p->status = $this->status($p, $receipt, $p->due_on !== null && $joined <= $p->due_on);
            $p->submitted_late = $receipt && $p->due_on ? $this->late($p->submitted_at, $p->due_on) : false;
            $p->has_attachment = $actor->role === 'student' && $p->file_name !== null;
            unset($p->submission_id, $p->file_name);
            return $p;
        });

        return ['student_id' => $student, 'placement' => ['grade' => $placement->grade, 'section' => $placement->section], 'posts' => $posts];
    }

    public function detail(object $actor, int $id, ?int $studentId = null): array
    {
        $student = $this->scope->portalStudent($actor, $studentId);
        $placement = $this->scope->placement($student) ?? abort(404);
        $record = $this->selected($placement, $id);
        $hw = $record->kind === 'homework' ? $this->submissions($placement, $id)->first(['id','revision','response','file_name','submitted_at','reviewed_at','feedback']) : null;
        $assignable = $record->kind === 'homework' && $this->assigned($placement, $record);
        $post = ['id' => (int) $record->id, 'subject' => $record->subject, 'title' => $record->title, 'body' => $record->body, 'kind' => $record->kind,
            'due_on' => $record->due_on, 'published_at' => $record->published_at, 'status' => $this->status($record, $hw, $assignable),
            'submitted_late' => $hw !== null && $record->due_on !== null && $this->late($hw->submitted_at, $record->due_on)];
        $submission = null;
        if ($actor->role === 'student') {
            $post['attachment_name'] = $record->file_name;
            $submission = $hw;
        }
        $canSubmit = $actor->role === 'student' && $assignable && $hw?->reviewed_at === null;

        return ['post' => $post, 'submission' => $submission, 'can_submit' => $canSubmit];
    }

    public function download(object $actor, int $id, bool $studentWork = false): StreamedResponse
    {
        $placement = $this->scope->studentOnly($actor);
        $post = $this->selected($placement, $id);
        if (!$studentWork) {
            return $this->files->download($post);
        }
        abort_unless($post->kind === 'homework', 404);

        return $this->files->download($this->submissions($placement, $id)->first(['file_path', 'file_name', 'file_type']) ?? abort(404));
    }

    public function submit(Request $request, object $actor, int $id): array
    {
        $placement = $this->scope->studentOnly($actor);
        $this->assertHomework($this->selected($placement, $id), $placement);
        $d = $request->validate(['revision' => 'required|integer|min:0', 'response' => 'nullable|string|max:4000',
            'remove_file' => 'nullable|boolean', 'file_base64' => 'nullable|string|max:11200000', 'file_name' => 'nullable|string|max:180']);
        $attachment = isset($d['file_base64']) ? $this->files->store($d['file_base64'], $d['file_name'] ?? 'attachment') : [];
        try {
            [$submission, $oldFile, $isNew] = $this->enrollment->atomic(function () use ($request, $actor, $id, $d, $attachment): array {
                $placement = $this->scope->studentOnly($actor);
                $post = $this->selected($placement, $id);
                $this->assertHomework($post, $placement);
                $old = $this->submissions($placement, $id)->first();
                abort_unless($old?->reviewed_at === null, 409, 'المعلم راجع التسليم وما ممكن تغيّره بعد المراجعة.');
                if ((int) ($old?->revision ?? 0) !== (int) $d['revision']) {
                    throw ValidationException::withMessages(['revision' => 'التسليم اتحدّث. افتحه تاني قبل الحفظ.']);
                }
                $response = isset($d['response']) ? trim($d['response']) : null;
                $fields = $attachment ?: (($d['remove_file'] ?? false) ? array_fill_keys(['file_path', 'file_name', 'file_type', 'file_size'], null) : []);
                $finalFile = $fields === [] ? $old?->file_path : $fields['file_path'];
                if (($response === null || $response === '') && $finalFile === null) {
                    throw ValidationException::withMessages(['response' => 'اكتب إجابة أو أرفق ملف قبل التسليم.']);
                }
                $values = $fields + ['response' => $response, 'revision' => (int) $d['revision'] + 1, 'placement_id' => $placement->placement_id,
                    'submitted_at' => now(), 'updated_at' => now()];
                if ($old) {
                    DB::table('academic_homework_submissions')->where('id', $old->id)->update($values);
                    $submission = (int) $old->id;
                } else {
                    $submission = DB::table('academic_homework_submissions')->insertGetId($values + ['post_id' => $id,
                        'enrollment_id' => $placement->enrollment_id, 'created_at' => now()]);
                }
                AuditLogger::logAction($request, 'academic_homework_submitted', 'academic_homework_submission', $submission,
                    ['post_id' => $id], (int) $placement->branch_id);
                return [$submission, $fields === [] ? null : $old?->file_path, $old === null];
            });
        } catch (Throwable $error) {
            if (isset($attachment['file_path'])) {
                Storage::disk('local')->delete($attachment['file_path']);
            }
            throw $error;
        }
        if ($oldFile !== null) {
            Storage::disk('local')->delete($oldFile);
        }
        return ['id' => $submission, 'new' => $isNew];
    }

    private function assertHomework(object $post, object $placement): void
    {
        abort_unless($post->kind === 'homework' && $post->due_on !== null && $this->assigned($placement, $post), 404);
    }
}
