<?php

namespace App\Http\Middleware;

use App\Services\PermissionCatalog;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Blocks access to optional add-on modules disabled in institution_settings.
 */
class FeatureEnabledMiddleware
{
    public function handle(Request $request, Closure $next, string $featureKey): Response
    {
        $addons = PermissionCatalog::addonFeatures();
        if (($addons[$featureKey] ?? true) !== true) {
            return response()->json([
                'message' => "هذه الميزة الإضافية ({$featureKey}) غير مفعلة في إعدادات المؤسسة الحالية.",
            ], 403);
        }

        return $next($request);
    }
}
