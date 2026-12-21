<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Academics\TeacherWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class TeacherWorkspaceController extends Controller
{
    public function index(Request $request, TeacherWorkspace $workspace): JsonResponse
    {
        return response()->json($workspace->home($request->attributes->get('authenticated_user_record')))
            ->header('Cache-Control', 'private, no-store');
    }

    public function roster(Request $request, int $section, int $subject, TeacherWorkspace $workspace): JsonResponse
    {
        return response()->json($workspace->roster($request->attributes->get('authenticated_user_record'), $section, $subject))
            ->header('Cache-Control', 'private, no-store');
    }
}
