<?php

namespace App\Http\Controllers\Academics;

use App\Http\Controllers\Controller;
use App\Services\Academics\TeacherTools;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

final class TeacherToolsController extends Controller
{
    private function actor(Request $request): object
    {
        return $request->routeIs('api.teacher.tools.*')
            ? ($request->attributes->get('authenticated_user_record') ?? abort(401))
            : (DB::table('users')->find($request->session()->get('admin_user_id')) ?? abort(401));
    }

    public function index(Request $request, int $section, int $subject, string $kind, TeacherTools $tools): Response
    {
        if ($request->routeIs('admin.teacher.tools.*') && ! $request->session()->has('admin_user_id')) {
            return redirect('/admin/login');
        }
        $data = $tools->list($this->actor($request), $section, $subject, $kind);

        return ($request->routeIs('api.teacher.tools.*') ? response()->json($data) : response()->view('admin.teacher-tool', $data))
            ->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request, int $section, int $subject, string $kind, TeacherTools $tools): Response
    {
        $id = $tools->create($request, $this->actor($request), $section, $subject, $kind);
        if ($request->routeIs('api.teacher.tools.*')) {
            return response()->json(['id' => $id], 201)->header('Cache-Control', 'private, no-store');
        }
        if ($kind === 'exams') {
            return redirect()->route('admin.teacher.tools.exam', compact('section', 'subject') + ['exam' => $id]);
        }

        return redirect()->route('admin.teacher.tools.index', compact('section', 'subject', 'kind'))->with('teacher_notice', 'تم الحفظ.');
    }

    public function exam(Request $request, int $section, int $subject, int $exam, TeacherTools $tools): Response
    {
        if ($request->routeIs('admin.teacher.tools.*') && ! $request->session()->has('admin_user_id')) {
            return redirect('/admin/login');
        }
        $data = $tools->exam($this->actor($request), $section, $subject, $exam);

        return ($request->routeIs('api.teacher.tools.*') ? response()->json($data) : response()->view('admin.teacher-exam-draft', $data))
            ->header('Cache-Control', 'private, no-store');
    }

    public function addQuestion(Request $request, int $section, int $subject, int $exam, TeacherTools $tools): Response
    {
        $id = $tools->addExamQuestion($request, $this->actor($request), $section, $subject, $exam);
        if ($request->routeIs('api.teacher.tools.*')) {
            return response()->json(['id' => $id], 201)->header('Cache-Control', 'private, no-store');
        }

        return redirect()->route('admin.teacher.tools.exam', compact('section', 'subject', 'exam'))->with('teacher_notice', 'تم حفظ السؤال.');
    }
}
