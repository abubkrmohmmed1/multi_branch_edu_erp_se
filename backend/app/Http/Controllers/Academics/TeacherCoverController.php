<?php

namespace App\Http\Controllers\Academics;

use App\Http\Controllers\Controller;
use App\Services\Academics\CoverLessons;
use App\Services\Academics\TeacherCover;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

final class TeacherCoverController extends Controller
{
    public function __construct(private TeacherCover $cover, private CoverLessons $lessons) {}

    private function api(Request $request): bool
    {
        return $request->routeIs('api.teacher.cover.*', 'api.academic-cover.*');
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

    public function index(Request $request): Response
    {
        if ($this->publicWeb($request)) {
            return redirect('/admin/login');
        }
        return $this->present($request, 'admin.teacher-cover', $this->cover->home($request, $this->actor($request)));
    }

    public function admin(Request $request): Response
    {
        if ($this->publicWeb($request)) {
            return redirect('/admin/login');
        }
        return $this->present($request, 'admin.academic-cover', $this->cover->admin($request, $this->actor($request)));
    }

    public function options(Request $request, int $slot, string $date): Response
    {
        if ($this->publicWeb($request)) {
            return redirect('/admin/login');
        }
        return $this->present($request, 'admin.cover-request-create', $this->cover->options($request, $this->actor($request), $slot, $date));
    }

    public function create(Request $request): Response
    {
        $id = $this->cover->create($request, $this->actor($request));
        if ($this->api($request)) {
            return response()->json(['id' => $id], 201)->header('Cache-Control', 'private, no-store');
        }
        return redirect()->route('admin.teacher.cover.detail', ['id' => $id])->with('teacher_notice', 'الطلب اترسل لزميلك في التطبيق.');
    }

    public function detail(Request $request, int $id): Response
    {
        if ($this->publicWeb($request)) {
            return redirect('/admin/login');
        }
        return $this->present($request, 'admin.cover-request-detail', $this->cover->detail($this->actor($request), $id, $request->routeIs('api.academic-cover.*', 'admin.academic-cover.*')));
    }

    public function decide(Request $request, int $id, string $action): Response
    {
        $admin = $request->routeIs('api.academic-cover.*', 'admin.academic-cover.*');
        $state = $this->cover->decide($request, $this->actor($request), $id, $action, $admin);
        if ($this->api($request)) {
            return response()->json(['state' => $state])->header('Cache-Control', 'private, no-store');
        }
        return redirect()->route($admin ? 'admin.academic-cover.detail' : 'admin.teacher.cover.detail', ['id' => $id])->with('teacher_notice', TeacherCover::STATES[$state]);
    }

    public function lesson(Request $request, int $slot, string $date): Response
    {
        if ($this->publicWeb($request)) {
            return redirect('/admin/login');
        }
        return $this->present($request, 'admin.cover-lesson', $this->lessons->sheet($this->actor($request), $slot, $date));
    }

    public function record(Request $request, int $slot, string $date): Response
    {
        $this->lessons->record($request, $this->actor($request), $slot, $date);
        if ($this->api($request)) {
            return response()->json(['message' => 'تم حفظ درس الحصة.'])->header('Cache-Control', 'private, no-store');
        }
        return redirect()->route('admin.teacher.cover.lesson', compact('slot', 'date'))->with('teacher_notice', 'تم حفظ درس الحصة.');
    }
}
