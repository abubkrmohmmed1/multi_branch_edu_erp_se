<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Restricts SaaS add-on provisioning strictly to the Developer / Service Provider.
 */
class ProviderAuthMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        $expected = (string) config('services.provider.master_key');
        $provided = (string) $request->header('X-Provider-Key', '');

        if ($expected === '' || $provided === '' || !hash_equals($expected, $provided)) {
            return response()->json([
                'message' => 'غير مصرح: إدارة وتفعيل الميزات الإضافية متاح لمقدم الخدمة (المطور) فقط.',
            ], 403);
        }

        return $next($request);
    }
}
