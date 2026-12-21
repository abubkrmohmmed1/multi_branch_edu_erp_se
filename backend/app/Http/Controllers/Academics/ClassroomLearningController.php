<?php

namespace App\Http\Controllers\Academics;

use App\Http\Controllers\Controller;
use App\Services\Academics\LearningClassroom;
use App\Services\Academics\LearningDelivery;
use App\Services\Academics\LearningDrafts;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

final class ClassroomLearningController extends Controller
{
    public function __construct(private LearningDrafts $drafts, private LearningClassroom $classroom, private LearningDelivery $delivery) {}

    private function api(Request $request): bool
    {
        return $request->routeIs('api.teacher.learning.*', 'api.academic-learning.*', 'api.portal.learning.*');
    }

    private function publicWeb(Request $request): bool
    {
        return !$this->api($request) && !$request->session()->has('admin_user_id');
    }

    private function actor(Request $request): object
    {
        return ($this->api($request) ? $request->attributes->get('authenticated_user_record')
            : DB::table('users')->find($request->session()->get('admin_user_id'))) ?? abort(401);
    }

    private function present(Request $request, string $template, array $data): Response
    {
        return ($this->api($request) ? response()->json($data) : response()->view($template, $data))->header('Cache-Control', 'private, no-store');
    }

    private function result(Request $request, string $route, array $args, string $message, int $status = 200): Response
    {
        return $this->api($request)
            ? response()->json(['message' => $message] + $args, $status)->header('Cache-Control', 'private, no-store')
            : redirect()->route($route, $args)->with('teacher_notice', $message);
    }

    private function webFile(Request $request): void
    {
        if (!$this->api($request) && $request->file('attachment') !== null) {
            $file = $request->validate(['attachment' => 'required|file|max:8192'])['attachment'];
            $request->merge(['file_base64' => base64_encode($file->getContent()), 'file_name' => $file->getClientOriginalName()]);
        }
    }

    public function teacherIndex(Request $request, int $section, int $subject): Response
    {
        if ($this->publicWeb($request)) { return redirect('/admin/login'); }
        return $this->present($request, 'admin.classroom-teacher', $this->drafts->index($this->actor($request), $section, $subject));
    }

    public function create(Request $request, int $section, int $subject): Response
    {
        $this->webFile($request);
        $post = $this->drafts->create($request, $this->actor($request), $section, $subject);
        return $this->result($request, 'admin.teacher.learning.detail', compact('section', 'subject', 'post'), 'اتحفظت مسودة. ما ظهرت للطلاب.', 201);
    }

    public function teacherDetail(Request $request, int $section, int $subject, int $post): Response
    {
        if ($this->publicWeb($request)) { return redirect('/admin/login'); }
        return $this->present($request, 'admin.classroom-post', $this->drafts->show($this->actor($request), $section, $subject, $post));
    }

    public function save(Request $request, int $section, int $subject, int $post): Response
    {
        $this->webFile($request);
        $this->drafts->save($request, $this->actor($request), $section, $subject, $post);
        return $this->result($request, 'admin.teacher.learning.detail', compact('section', 'subject', 'post'), 'المسودة اتحفظت.');
    }

    public function publish(Request $request, int $section, int $subject, int $post): Response
    {
        $this->classroom->publish($request, $this->actor($request), $section, $subject, $post);
        return $this->result($request, 'admin.teacher.learning.detail', compact('section', 'subject', 'post'), 'اتنشر للفصل. ما اتبعت أي إشعارات.');
    }

    public function teacherFile(Request $request, int $section, int $subject, int $post): Response
    {
        return $this->classroom->downloadPost($this->actor($request), $section, $subject, $post);
    }

    public function reviewList(Request $request, int $section, int $subject, int $post): Response
    {
        if ($this->publicWeb($request)) { return redirect('/admin/login'); }
        return $this->present($request, 'admin.classroom-submissions', $this->classroom->reviewList($this->actor($request), $section, $subject, $post));
    }

    public function review(Request $request, int $section, int $subject, int $post, int $submission): Response
    {
        $this->classroom->review($request, $this->actor($request), $section, $subject, $post, $submission);
        return $this->result($request, 'admin.teacher.learning.submissions', compact('section', 'subject', 'post'), 'تم حفظ الملاحظة للطالب.');
    }

    public function submissionFile(Request $request, int $section, int $subject, int $post, int $submission): Response
    {
        return $this->classroom->downloadSubmission($this->actor($request), $section, $subject, $post, $submission);
    }

    public function supervisorLog(Request $request): Response
    {
        if ($this->publicWeb($request)) { return redirect('/admin/login'); }
        return $this->present($request, 'admin.classroom-log', $this->classroom->log($request, $this->actor($request)));
    }

    private function child(Request $request): ?int
    {
        $child = $request->validate(['student' => 'nullable|integer|min:1'])['student'] ?? null;
        return $child === null ? null : (int) $child;
    }

    public function portalIndex(Request $request): Response
    {
        return $this->present($request, '', $this->delivery->index($this->actor($request), $this->child($request)));
    }

    public function portalDetail(Request $request, int $post): Response
    {
        return $this->present($request, '', $this->delivery->detail($this->actor($request), $post, $this->child($request)));
    }

    public function submit(Request $request, int $post): Response
    {
        $data = $this->delivery->submit($request, $this->actor($request), $post);
        return response()->json(['id' => $data['id'], 'message' => 'الواجب اتسلّم.'], $data['new'] ? 201 : 200)->header('Cache-Control', 'private, no-store');
    }

    public function portalPostFile(Request $request, int $post): Response
    {
        return $this->delivery->download($this->actor($request), $post);
    }

    public function portalSubmissionFile(Request $request, int $post): Response
    {
        return $this->delivery->download($this->actor($request), $post, true);
    }
}
