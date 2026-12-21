<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Services\Admissions\GuardianDirectory;
use App\Services\Portal\PortalActivation;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class PortalActivationController extends Controller
{
    public function show(): Response
    {
        return $this->page();
    }

    public function activate(Request $request, PortalActivation $portal, GuardianDirectory $directory): Response
    {
        $validation = Validator::make($request->only('token', 'password', 'password_confirmation'), [
            'token' => ['required', 'string', 'regex:/\A[A-Za-z0-9]{64}\z/'],
            'password' => ['required', 'string', 'min:8', 'confirmed', fn ($key, $value, $fail) => is_string($value) && strlen($value) > 72 ? $fail('كلمة المرور طويلة جداً.') : null],
        ]);
        if ($validation->errors()->has('token')) {
            return $this->page(error: 'الرابط انتهى أو اتستخدم قبل كده. اطلب رابط جديد من المدرسة.', status: 422);
        }
        $token = $request->input('token');
        if ($validation->fails()) {
            return $this->page(error: 'اختار كلمة مرور من ٨ أحرف على الأقل واكتبها مرتين نفس الشيء.', token: $token, status: 422);
        }
        $username = $portal->redeem($request, $directory, $token, $request->input('password'));

        return $username ? $this->page(username: $username)
            : $this->page(error: 'الرابط انتهى أو اتستخدم قبل كده. اطلب رابط جديد من المدرسة.', status: 422);
    }

    private function page(?string $username = null, ?string $error = null, ?string $token = null, int $status = 200): Response
    {
        $nonce = Str::random(24);

        return response()->view('portal-activate', compact('username', 'error', 'token', 'nonce'), $status, [
            'Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer', 'X-Robots-Tag' => 'noindex, nofollow',
            'Content-Security-Policy' => "default-src 'none'; style-src 'nonce-{$nonce}'; script-src 'nonce-{$nonce}'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'",
        ]);
    }
}
