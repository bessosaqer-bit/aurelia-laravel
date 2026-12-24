<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\AureliaLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class AuthController extends Controller
{
    public static function formatUser(object $user): array
    {
        $rawWishlist = $user->wishlist ?? [];
        $wishlist = is_array($rawWishlist)
            ? array_values($rawWishlist)
            : (json_decode((string) $rawWishlist, true) ?: []);

        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'role' => $user->role,
            'active' => (bool) $user->active,
            'phone' => $user->phone ?? '',
            'city' => $user->city ?? 'خانيونس',
            'address' => $user->address ?? '',
            'skinType' => $user->skin_type ?? 'مختلطة',
            'wishlist' => $wishlist,
            'createdAt' => (string) $user->created_at,
        ];
    }

    private function adminPasscodeValue(): string
    {
        $passcode = trim((string) config('aurelia.admin_passcode', ''));
        return ($passcode !== '' && $passcode !== 'MY_ADMIN_PASSCODE') ? $passcode : '';
    }

    public function setupStatus(): JsonResponse
    {
        $adminClaimed = DB::table('users')->where('role', 'admin')->exists();
        $passcodeConfigured = $this->adminPasscodeValue() !== '';

        return response()->json([
            'adminClaimed' => $adminClaimed,
            'passcodeConfigured' => $passcodeConfigured,
        ]);
    }

    public function register(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'email' => ['required', 'email', 'max:160'],
            'password' => ['required', 'string', 'min:8'],
            'phone' => ['nullable', 'string', 'max:30'],
            'city' => ['nullable', 'string', 'max:80'],
        ]);

        $email = mb_strtolower(trim($validated['email']));
        if (DB::table('users')->where('email', $email)->exists()) {
            return response()->json(['message' => 'هذا البريد الإلكتروني مسجل مسبقاً.'], 409);
        }

        $id = 'usr-' . Str::random(8);
        $now = now();
        $city = trim((string) ($validated['city'] ?? ''));

        DB::table('users')->insert([
            'id' => $id,
            'name' => trim($validated['name']),
            'email' => $email,
            'password' => Hash::make($validated['password']),
            'role' => 'customer',
            'active' => true,
            'phone' => trim((string) ($validated['phone'] ?? '')),
            'city' => $city !== '' ? $city : 'خانيونس',
            'address' => '',
            'skin_type' => 'مختلطة',
            'wishlist' => json_encode([]),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $userModel = User::findOrFail($id);

        AureliaLogger::pushNotification(
            "أهلاً بك في أوريليا، {$userModel->name}",
            'تم إنشاء حسابك الشخصي بنجاح. يمكنك متابعة طلباتك وتخصيص روتين بشرتك من صفحة الحساب.',
            'system',
            'user',
            $userModel->id,
            '/profile'
        );
        AureliaLogger::recordActivity($userModel->name, 'customer', 'إنشاء حساب عميل جديد');

        $token = $userModel->createToken('aurelia-web')->plainTextToken;

        return response()->json([
            'token' => $token,
            'user' => self::formatUser($userModel),
        ], 201);
    }

    public function login(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        $email = mb_strtolower(trim($validated['email']));
        $user = User::where('email', $email)->first();

        if (!$user || !Hash::check($validated['password'], $user->password)) {
            return response()->json(['message' => 'بيانات الدخول غير صحيحة.'], 401);
        }
        if (!$user->active) {
            return response()->json(['message' => 'تم إيقاف هذا الحساب مؤقتاً من قبل الإدارة.'], 403);
        }

        AureliaLogger::recordActivity($user->name, $user->role, 'تسجيل دخول ناجح');

        $token = $user->createToken('aurelia-web')->plainTextToken;

        return response()->json([
            'token' => $token,
            'user' => self::formatUser($user),
        ]);
    }

    public function me(Request $request): JsonResponse
    {
        $user = $request->user();
        $rows = DB::table('notifications')
            ->where(function ($q) use ($user) {
                $q->where('target_type', 'all')
                    ->orWhere(fn ($sub) => $sub->where('target_type', 'role')->where('target_value', $user->role))
                    ->orWhere(fn ($sub) => $sub->where('target_type', 'user')->where('target_value', $user->id));
            })
            ->get(['read_by']);

        $unreadCount = $rows->filter(function ($n) use ($user) {
            $readBy = json_decode($n->read_by ?? '[]', true) ?: [];
            return !in_array($user->id, $readBy, true);
        })->count();

        return response()->json([
            'user' => self::formatUser($user),
            'unreadCount' => $unreadCount,
        ]);
    }

    public function bootstrapAdmin(Request $request): JsonResponse
    {
        if (DB::table('users')->where('role', 'admin')->exists() || $this->adminPasscodeValue() !== '') {
            return response()->json(['message' => 'تم إعداد حساب المدير العام مسبقاً.'], 403);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'email' => ['required', 'email', 'max:160'],
            'password' => ['required', 'string', 'min:8'],
        ]);

        $email = mb_strtolower(trim($validated['email']));
        if (DB::table('users')->where('email', $email)->exists()) {
            return response()->json(['message' => 'هذا البريد الإلكتروني مسجل مسبقاً.'], 409);
        }

        $id = 'usr-' . Str::random(8);
        $now = now();
        DB::table('users')->insert([
            'id' => $id,
            'name' => trim($validated['name']),
            'email' => $email,
            'password' => Hash::make($validated['password']),
            'role' => 'admin',
            'active' => true,
            'phone' => '0594118960',
            'city' => 'خانيونس',
            'address' => 'قطاع غزة · خانيونس، عمارة جاسر مقابل مطعم حسني',
            'skin_type' => 'مختلطة',
            'wishlist' => json_encode([]),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $user = User::findOrFail($id);

        AureliaLogger::pushNotification(
            'تم تفعيل حساب المدير العام',
            'يمكنك الآن إدارة الحسابات وتعيين المدراء وإرسال الإشعارات الجماعية من لوحة الإدارة.',
            'system',
            'user',
            $user->id,
            '/admin'
        );
        AureliaLogger::recordActivity($user->name, 'admin', 'تم تفعيل حساب المدير العام الأولي للنظام');

        $token = $user->createToken('aurelia-admin')->plainTextToken;

        return response()->json([
            'token' => $token,
            'user' => self::formatUser($user),
        ], 201);
    }

    public function adminPasscode(Request $request): JsonResponse
    {
        $expected = $this->adminPasscodeValue();
        if ($expected === '') {
            return response()->json(['message' => 'لم يتم تعيين رمز المدير في إعدادات البيئة.'], 400);
        }

        $candidate = (string) $request->input('passcode', '');
        if ($candidate === '' || !hash_equals($expected, $candidate)) {
            return response()->json(['message' => 'رمز الدخول الإداري غير صحيح.'], 401);
        }

        $admin = User::where('role', 'admin')->where('active', true)->first();
        if (!$admin) {
            $id = 'usr-admin-root';
            DB::table('users')->insert([
                'id' => $id,
                'name' => 'المدير العام — أوريليا',
                'email' => 'admin@aurelia.local',
                'password' => Hash::make(Str::random(24)),
                'role' => 'admin',
                'active' => true,
                'phone' => '0594118960',
                'city' => 'خانيونس',
                'address' => 'قطاع غزة · خانيونس، عمارة جاسر مقابل مطعم حسني',
                'skin_type' => 'عادية',
                'wishlist' => json_encode([]),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $admin = User::findOrFail($id);
        }

        AureliaLogger::recordActivity($admin->name, 'admin', 'تسجيل دخول إداري عبر رمز الحماية');

        $token = $admin->createToken('aurelia-admin')->plainTextToken;

        return response()->json([
            'token' => $token,
            'user' => self::formatUser($admin),
        ]);
    }

    public function updateProfile(Request $request): JsonResponse
    {
        $user = $request->user();
        $validated = $request->validate([
            'name' => ['nullable', 'string', 'min:2', 'max:120'],
            'phone' => ['nullable', 'string', 'max:30'],
            'city' => ['nullable', 'string', 'max:80'],
            'address' => ['nullable', 'string', 'max:255'],
            'skinType' => ['nullable', 'string', 'max:60'],
        ]);

        $user->update([
            'name' => trim((string) ($validated['name'] ?? $user->name)),
            'phone' => trim((string) ($validated['phone'] ?? $user->phone)),
            'city' => trim((string) ($validated['city'] ?? $user->city)),
            'address' => trim((string) ($validated['address'] ?? $user->address)),
            'skin_type' => trim((string) ($validated['skinType'] ?? $user->skin_type)),
        ]);

        AureliaLogger::recordActivity($user->name, $user->role, 'تحديث بيانات الحساب الشخصي');

        return response()->json(['user' => self::formatUser($user->fresh())]);
    }

    public function updatePassword(Request $request): JsonResponse
    {
        $user = $request->user();
        $validated = $request->validate([
            'currentPassword' => ['required', 'string'],
            'newPassword' => ['required', 'string', 'min:8'],
        ]);

        if (!Hash::check($validated['currentPassword'], $user->password)) {
            return response()->json(['message' => 'كلمة المرور الحالية غير صحيحة.'], 400);
        }

        $user->update(['password' => Hash::make($validated['newPassword'])]);

        AureliaLogger::pushNotification(
            'تم تحديث كلمة المرور',
            'تم تغيير كلمة المرور الخاصة بحسابك بنجاح.',
            'system',
            'user',
            $user->id,
            '/profile'
        );

        return response()->json(['message' => 'تم تحديث كلمة المرور بنجاح.']);
    }

    public function toggleWishlist(Request $request): JsonResponse
    {
        $user = $request->user();
        $productId = trim((string) $request->input('productId', ''));
        if ($productId === '' || !DB::table('products')->where('id', $productId)->exists()) {
            return response()->json(['message' => 'المنتج غير موجود.'], 404);
        }

        $rawWishlist = $user->wishlist ?? [];
        $wishlist = is_array($rawWishlist)
            ? array_values($rawWishlist)
            : (json_decode((string) $rawWishlist, true) ?: []);

        if (in_array($productId, $wishlist, true)) {
            $wishlist = array_values(array_filter($wishlist, fn ($id) => $id !== $productId));
            $saved = false;
        } else {
            array_unshift($wishlist, $productId);
            $saved = true;
        }

        $user->update(['wishlist' => $wishlist]);

        return response()->json([
            'saved' => $saved,
            'user' => self::formatUser($user->fresh()),
        ]);
    }
}
