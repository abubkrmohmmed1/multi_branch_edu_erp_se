<?php

namespace App\Services\Academics;

use App\Services\AuditLogger;
use App\Services\PermissionCatalog;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class LearningClassroom
{
    public function __construct(private Enrollment $enrollment, private LearningScope $scope, private LearningFiles $files) {}

    private function post(object $pair, int $id): object
    {
        return DB::table('academic_learning_posts')->where([
            'id' => $id, 'section_id' => $pair->section_id, 'grade_subject_id' => $pair->grade_subject_id,
        ])->first() ?? abort(404);
    }

    public function publish(Request $request, object $actor, int $section, int $subject, int $id): void
    {
        $this->enrollment->atomic(function () use ($request, $actor, $section, $subject, $id): void {
            $pair = $this->scope->teacher($actor, $section, $subject);
            $post = $this->post($pair, $id);
            abort_unless($post->state === 'draft', 409, 'المحتوى اتنشر قبل كده.');
            $d = $request->validate(['revision' => 'required|integer|min:0', 'confirm' => 'required|accepted']);
            if ((int) $post->revision !== (int) $d['revision']) {
                $this->revisionError();
            }
            if (trim($post->body) === '' || trim($post->title) === '') {
                throw ValidationException::withMessages(['body' => 'أضف عنوان ومحتوى قبل النشر.']);
            }
            if ($post->kind === 'homework' && (!$post->due_on || $post->due_on < Enrollment::today())) {
                throw ValidationException::withMessages(['due_on' => 'اختار موعد تسليم من اليوم وطالع قبل نشر الواجب.']);
            }
            DB::table('academic_learning_posts')->where('id', $id)->update(['state' => 'published', 'published_at' => now(), 'published_by' => $actor->id,
                'revision' => (int) $post->revision + 1, 'updated_at' => now()]);
            $this->audit($request, $pair, $id, 'published', ['kind' => $post->kind]);
        });
    }

    public function downloadPost(object $actor, int $section, int $subject, int $id): StreamedResponse
    {
        return $this->files->download($this->post($this->scope->teacher($actor, $section, $subject), $id));
    }

    private function submitted(object $post)
    {
        return DB::table('academic_homework_submissions as hw')->join('academic_enrollments as en', 'en.id', '=', 'hw.enrollment_id')
            ->join('academic_placements as p', fn ($j) => $j->on('p.id', '=', 'hw.placement_id')->on('p.enrollment_id', '=', 'en.id'))
            ->join('students as st', 'st.id', '=', 'en.student_id')->where(['hw.post_id' => $post->id, 'p.section_id' => $post->section_id]);
    }

    public function reviewList(object $actor, int $section, int $subject, int $id): array
    {
        $pair = $this->scope->teacher($actor, $section, $subject);
        $post = $this->post($pair, $id);
        abort_unless($post->kind === 'homework' && $post->state === 'published', 404);
        $submissions = $this->submitted($post)->orderBy('st.full_name')->orderBy('hw.id')->simplePaginate(30,
            ['hw.id', 'hw.response', 'hw.file_name', 'hw.file_type', 'hw.file_size', 'hw.submitted_at', 'hw.reviewed_at', 'hw.feedback', 'hw.revision', 'st.full_name', 'st.academic_code']);
        unset($post->file_path);

        return compact('pair', 'post', 'submissions');
    }

    public function downloadSubmission(object $actor, int $section, int $subject, int $id, int $submission): StreamedResponse
    {
        $post = $this->post($this->scope->teacher($actor, $section, $subject), $id);
        abort_unless($post->kind === 'homework' && $post->state === 'published', 404);
        $record = $this->submitted($post)->where('hw.id', $submission)->first(['hw.file_path', 'hw.file_name', 'hw.file_type']) ?? abort(404);

        return $this->files->download($record);
    }

    public function review(Request $request, object $actor, int $section, int $subject, int $id, int $submission): void
    {
        $this->enrollment->atomic(function () use ($request, $actor, $section, $subject, $id, $submission): void {
            $pair = $this->scope->teacher($actor, $section, $subject);
            $post = $this->post($pair, $id);
            abort_unless($post->kind === 'homework' && $post->state === 'published', 404);
            $hw = $this->submitted($post)->where('hw.id', $submission)->first(['hw.revision']) ?? abort(404);
            $data = $request->validate(['feedback' => 'required|string|max:2000', 'revision' => 'required|integer|min:0']);
            if ((int) $hw->revision !== (int) $data['revision']) {
                $this->revisionError();
            }
            DB::table('academic_homework_submissions')->where('id', $submission)->update(['feedback' => $data['feedback'],
                'reviewed_at' => now(), 'reviewed_by' => $actor->id, 'revision' => (int) $hw->revision + 1, 'updated_at' => now()]);
            $this->audit($request, $pair, $id, 'feedback_saved', ['submission_id' => $submission]);
        });
    }

    public function canLog(object $actor): bool
    {
        return in_array($actor->role, ['academic_supervisor', 'super_admin'], true)
            && ($actor->role === 'super_admin' || $actor->branch_id !== null)
            && in_array('courses.manage', PermissionCatalog::permissionsForRole($actor->role), true)
            && (PermissionCatalog::addonFeatures()['courses'] ?? false);
    }

    public function log(Request $request, object $actor): array
    {
        abort_unless($this->canLog($actor), 403);
        $branch = $request->validate(['branch' => 'nullable|integer|min:1'])['branch'] ?? $actor->branch_id;
        abort_unless($actor->branch_id === null || (int) $actor->branch_id === (int) $branch, 404);
        $branches = DB::table('branches')->when($actor->branch_id !== null, fn ($q) => $q->where('id', $actor->branch_id))->orderBy('name')->get(['id','name']);
        abort_unless($branch === null || $branches->contains('id', (int) $branch), 404);
        $posts = DB::table('academic_learning_posts as post')->join('academic_sections as s', 's.id', '=', 'post.section_id')
            ->join('academic_branch_years as y', 'y.id', '=', 's.branch_year_id')->join('academic_years as ay', 'ay.id', '=', 'y.year_id')->join('branches as b', 'b.id', '=', 'y.branch_id')
            ->join('grade_levels as g', 'g.id', '=', 's.grade_id')->join('academic_grade_subjects as gs', fn ($j) => $j->on('gs.id', '=', 'post.grade_subject_id')->on('gs.branch_year_id', '=', 'y.id')->on('gs.grade_id', '=', 'g.id'))
            ->join('academic_subjects as m', 'm.id', '=', 'gs.subject_id')->leftJoin('users as u', 'u.id', '=', 'post.published_by')
            ->where('post.state', 'published')->whereNotNull('post.published_at')->when($branch !== null, fn ($q) => $q->where('b.id', $branch))
            ->orderByDesc('post.published_at')->orderByDesc('post.id')->simplePaginate(30, ['post.id', 'post.kind', 'post.title', 'post.published_at', 'post.due_on',
                'g.name as grade', 's.name as section', 'b.name as branch', 'ay.name as school_year', 'm.name as subject', 'u.name as teacher'])
            ->withQueryString()->through(function (object $post) {
                $post->published_local = CarbonImmutable::parse($post->published_at, 'UTC')->timezone(config('app.school_timezone', 'Africa/Khartoum'))->format('Y-m-d H:i');

                return $post;
            });

        return compact('branches', 'branch', 'posts');
    }

    private function revisionError(): never
    {
        throw ValidationException::withMessages(['revision' => 'البيانات اتحدّثت. افتحها تاني قبل الحفظ.']);
    }

    private function audit(Request $request, object $pair, int $id, string $action, array $data = []): void
    {
        AuditLogger::logAction($request, 'academic_learning_'.$action, 'academic_learning_post', $id,
            $data + ['section_id' => (int) $pair->section_id, 'grade_subject_id' => (int) $pair->grade_subject_id], (int) $pair->branch_id);
    }
}
