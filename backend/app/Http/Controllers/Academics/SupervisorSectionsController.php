<?php

namespace App\Http\Controllers\Academics;

use App\Http\Controllers\Controller;
use App\Services\Academics\SupervisorScope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

final class SupervisorSectionsController extends Controller
{
    public function __construct(private SupervisorScope $scope) {}

    private function api(Request $request): bool
    {
        return $request->routeIs('api.supervisor-sections.*');
    }

    private function actor(Request $request): object
    {
        return ($this->api($request) ? $request->attributes->get('authenticated_user_record')
            : DB::table('users')->find($request->session()->get('admin_user_id'))) ?? abort(401);
    }

    public function index(Request $request): Response
    {
        if (! $this->api($request) && ! $request->session()->has('admin_user_id')) {
            return redirect('/admin/login');
        }
        $data = $this->scope->index($request, $this->actor($request));

        return ($this->api($request) ? response()->json($data) : response()->view('admin.supervisor-sections', $data))->header('Cache-Control', 'private, no-store');
    }

    public function assign(Request $request, int $section): Response
    {
        return $this->done($request, $this->scope->assign($request, $this->actor($request), $section), 'اتحدد المشرف للفصل.');
    }

    public function remove(Request $request, int $section, int $user): Response
    {
        return $this->done($request, $this->scope->remove($request, $this->actor($request), $section, $user), 'اتشال المشرف من الفصل.');
    }

    public function toggle(Request $request): Response
    {
        return $this->done($request, $this->scope->toggle($request, $this->actor($request)), $request->boolean('enabled') ? 'اتفعّلت حدود المشرفين على النتائج.' : 'اترجعت صلاحيات النتائج السابقة.');
    }

    private function done(Request $request, array $scope, string $message): Response
    {
        return $this->api($request)
            ? response()->json($scope + ['message' => $message])->header('Cache-Control', 'private, no-store')
            : redirect()->route('admin.supervisor-sections.index', $scope)->with('teacher_notice', $message);
    }
}
