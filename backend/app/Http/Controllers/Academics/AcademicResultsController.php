<?php

namespace App\Http\Controllers\Academics;

use App\Http\Controllers\Controller;
use App\Services\Academics\AcademicResults;
use App\Services\Academics\ExamRounds;
use App\Services\Academics\PublishedResults;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

final class AcademicResultsController extends Controller
{
    public function __construct(private AcademicResults $results) {}

    private function api(Request $request): bool
    {
        return $request->routeIs('api.teacher.results.*', 'api.academic-results.*');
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

    public function teacherIndex(Request $request, int $section, int $subject): Response
    {
        if (!$this->api($request) && !$request->session()->has('admin_user_id')) {
            return redirect('/admin/login');
        }

        return $this->present($request, 'admin.teacher-results', $this->results->teacherIndex($this->actor($request), $section, $subject));
    }

    public function teacherSheet(Request $request, int $section, int $subject, int $assessment): Response
    {
        if (!$this->api($request) && !$request->session()->has('admin_user_id')) {
            return redirect('/admin/login');
        }

        return $this->present($request, 'admin.result-sheet', $this->results->teacherSheet($this->actor($request), $section, $subject, $assessment) + ['teacher' => true]);
    }

    public function create(Request $request, int $section, int $subject): Response
    {
        $assessment = $this->results->create($request, $this->actor($request), $section, $subject);
        if ($this->api($request)) {
            return response()->json(['id' => $assessment], 201)->header('Cache-Control', 'private, no-store');
        }

        return redirect()->route('admin.teacher.results.sheet', compact('section', 'subject', 'assessment'))->with('teacher_notice', 'كشف الدرجات جاهز للرصد.');
    }

    public function save(Request $request, int $section, int $subject, int $assessment): Response
    {
        if (!$this->api($request)) {
            $rows = $request->validate(['rows' => 'array|max:300', 'rows.*.score' => 'nullable|string|max:20', 'rows.*.action' => 'nullable|string|max:12'])['rows'] ?? [];
            $marks = [];
            foreach ($rows as $student => $row) {
                $status = ($row['action'] ?? null) ?: (isset($row['score']) ? 'scored' : null);
                if ($status !== null) {
                    $marks[] = ['student_id' => $student, 'status' => $status, 'score' => $status === 'scored' ? ($row['score'] ?? null) : null];
                }
            }
            if ($marks === []) {
                return back()->with('teacher_notice', 'ما في تعديل للحفظ.');
            }
            $request->merge(['marks' => $marks]);
        }
        $revision = $this->results->save($request, $this->actor($request), $section, $subject, $assessment);
        if ($this->api($request)) {
            return response()->json(['revision' => $revision])->header('Cache-Control', 'private, no-store');
        }

        return redirect()->route('admin.teacher.results.sheet', compact('section', 'subject', 'assessment'))->with('teacher_notice', 'الدرجات اتحفظت كمسودة.');
    }
    public function submit(Request $request, int $section, int $subject, int $assessment): Response
    {
        $this->results->submit($request, $this->actor($request), $section, $subject, $assessment);
        if ($this->api($request)) {
            return response()->json(['state' => 'submitted'])->header('Cache-Control', 'private, no-store');
        }

        return redirect()->route('admin.teacher.results.sheet', compact('section', 'subject', 'assessment'))->with('teacher_notice', 'الكشف اترسل للمراجعة.');
    }

    public function staffIndex(Request $request, ExamRounds $rounds): Response
    {
        if (!$this->api($request) && !$request->session()->has('admin_user_id')) {
            return redirect('/admin/login');
        }

        return $this->present($request, 'admin.exam-rounds', $rounds->index($request, $this->actor($request)));
    }

    public function report(Request $request, int $round, int $section, ExamRounds $rounds, PublishedResults $published): Response
    {
        if (!$this->api($request) && !$request->session()->has('admin_user_id')) {
            return redirect('/admin/login');
        }

        return $this->present($request, 'admin.exam-round-report', $rounds->report($this->actor($request), $round, $section, $published));
    }

    public function students(Request $request, int $round, int $section, ExamRounds $rounds): Response
    {
        if (!$this->api($request) && !$request->session()->has('admin_user_id')) {
            return redirect('/admin/login');
        }

        return $this->present($request, 'admin.exam-round-students', $rounds->students($this->actor($request), $round, $section));
    }

    public function staffSheet(Request $request, int $section, int $subject, int $assessment): Response
    {
        if (!$this->api($request) && !$request->session()->has('admin_user_id')) {
            return redirect('/admin/login');
        }

        return $this->present($request, 'admin.result-sheet', $this->results->staffSheet($this->actor($request), $section, $subject, $assessment) + ['teacher' => false]);
    }

    public function review(Request $request, int $section, int $subject, int $assessment, string $decision): Response
    {
        $state = $this->results->review($request, $this->actor($request), $section, $subject, $assessment, $decision);
        if ($this->api($request)) {
            return response()->json(['state' => $state])->header('Cache-Control', 'private, no-store');
        }

        return redirect()->route('admin.academic-results.sheet', compact('section', 'subject', 'assessment'))
            ->with('teacher_notice', $state === 'approved' ? 'الكشف اتعمد. ما اتنشر للطلاب أو أولياء الأمور.' : 'الكشف رجع للمعلم للتصحيح.');
    }

    public function createRound(Request $request, ExamRounds $rounds): Response
    {
        $scope = $rounds->create($request, $this->actor($request));

        return $this->roundResponse($request, $scope, 'دورة الامتحانات اتجهزت.', 201);
    }

    public function updatePlan(Request $request, int $round, ExamRounds $rounds): Response
    {
        return $this->roundResponse($request, $rounds->updatePlan($request, $this->actor($request), $round), 'خطة الدورة اتحفظت.');
    }

    public function publishRound(Request $request, int $round, ExamRounds $rounds): Response
    {
        return $this->roundResponse($request, $rounds->publish($request, $this->actor($request), $round), 'نتائج الدورة كاملة اتنشرت. ما اتبعت أي إشعارات.');
    }

    private function roundResponse(Request $request, array $scope, string $message, int $status = 200): Response
    {
        if ($this->api($request)) {
            return response()->json($scope + ['message' => $message], $status)->header('Cache-Control', 'private, no-store');
        }

        return redirect()->route('admin.academic-results.index', $scope)->with('teacher_notice', $message);
    }

}
