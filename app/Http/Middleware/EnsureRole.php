<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureRole
{
    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        $user = $request->user();

        if (!$user) {
            return response()->json(['message' => 'يرجى تسجيل الدخول للمتابعة.'], 401);
        }

        if (!$user->active) {
            return response()->json(['message' => 'الحساب غير نشط أو تم إيقافه من قبل الإدارة.'], 403);
        }

        if (!in_array($user->role, $roles, true)) {
            return response()->json(['message' => 'ليس لديك الصلاحية الكافية لتنفيذ هذا الإجراء.'], 403);
        }

        return $next($request);
    }
}
