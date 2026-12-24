<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\AureliaLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class NotificationAdminController extends Controller
{
    public function myNotifications(Request $request): JsonResponse
    {
        $user = $request->user();
        $rows = DB::table('notifications')
            ->where(function ($q) use ($user) {
                $q->where('target_type', 'all')
                    ->orWhere(fn ($sub) => $sub->where('target_type', 'role')->where('target_value', $user->role))
                    ->orWhere(fn ($sub) => $sub->where('target_type', 'user')->where('target_value', $user->id));
            })
            ->orderByDesc('created_at')
            ->get();

        $notifications = $rows->map(function ($n) use ($user) {
            $readBy = json_decode($n->read_by ?? '[]', true) ?: [];
            return [
                'id' => $n->id,
                'title' => $n->title,
                'message' => $n->message,
                'category' => $n->category,
                'link' => $n->link,
                'read' => in_array($user->id, $readBy, true),
                'createdAt' => (string) $n->created_at,
            ];
        })->values();

        return response()->json([
            'notifications' => $notifications,
            'unreadCount' => $notifications->where('read', false)->count(),
        ]);
    }

    public function markRead(Request $request, string $id): JsonResponse
    {
        $user = $request->user();
        $row = DB::table('notifications')
            ->where('id', $id)
            ->where(function ($q) use ($user) {
                $q->where('target_type', 'all')
                    ->orWhere(fn ($sub) => $sub->where('target_type', 'role')->where('target_value', $user->role))
                    ->orWhere(fn ($sub) => $sub->where('target_type', 'user')->where('target_value', $user->id));
            })
            ->first();

        if (!$row) {
            return response()->json(['message' => 'الإشعار غير موجود.'], 404);
        }

        $readBy = json_decode($row->read_by ?? '[]', true) ?: [];
        if (!in_array($user->id, $readBy, true)) {
            $readBy[] = $user->id;
            DB::table('notifications')->where('id', $id)->update(['read_by' => json_encode($readBy)]);
        }

        return response()->json(['message' => 'تم التحديث.']);
    }

    public function markAllRead(Request $request): JsonResponse
    {
        $user = $request->user();
        $rows = DB::table('notifications')
            ->where(function ($q) use ($user) {
                $q->where('target_type', 'all')
                    ->orWhere(fn ($sub) => $sub->where('target_type', 'role')->where('target_value', $user->role))
                    ->orWhere(fn ($sub) => $sub->where('target_type', 'user')->where('target_value', $user->id));
            })
            ->get();

        foreach ($rows as $row) {
            $readBy = json_decode($row->read_by ?? '[]', true) ?: [];
            if (!in_array($user->id, $readBy, true)) {
                $readBy[] = $user->id;
                DB::table('notifications')->where('id', $row->id)->update(['read_by' => json_encode($readBy)]);
            }
        }

        return response()->json(['message' => 'تم تحديد جميع الإشعارات كمقروءة.']);
    }

    public function broadcast(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'title' => ['required', 'string', 'min:3', 'max:180'],
            'message' => ['required', 'string', 'min:5'],
            'category' => ['nullable', 'in:promo,system,order,stock'],
            'targetType' => ['nullable', 'in:all,role'],
            'targetValue' => ['nullable', 'in:customer,manager,admin'],
        ]);

        $targetType = ($validated['targetType'] ?? 'all') === 'role' ? 'role' : 'all';
        $targetValue = $targetType === 'role'
            ? (string) ($validated['targetValue'] ?? 'customer')
            : '*';
        $category = $validated['category'] ?? 'promo';
        $link = $category === 'promo' ? '/shop' : '/notifications';

        $created = AureliaLogger::pushNotification(
            trim($validated['title']),
            trim($validated['message']),
            $category,
            $targetType,
            $targetValue,
            $link
        );
        AureliaLogger::recordActivity($request->user()->name, 'admin', 'إرسال إشعار جماعي: ' . trim($validated['title']));

        return response()->json([
            'notification' => [
                'id' => $created->id,
                'title' => $created->title,
                'message' => $created->message,
                'category' => $created->category,
                'targetType' => $created->target_type,
                'targetValue' => $created->target_value,
                'link' => $created->link,
                'readBy' => json_decode($created->read_by ?? '[]', true) ?: [],
                'createdAt' => (string) $created->created_at,
            ],
        ], 201);
    }

    public function users(): JsonResponse
    {
        $users = DB::table('users')
            ->orderByDesc('created_at')
            ->get()
            ->map(fn ($u) => AuthController::formatUser($u));

        return response()->json(['users' => $users]);
    }

    public function createUser(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'email' => ['required', 'email', 'max:160'],
            'password' => ['required', 'string', 'min:8'],
            'role' => ['required', 'in:customer,manager,admin'],
        ]);

        $email = mb_strtolower(trim($validated['email']));
        if (DB::table('users')->where('email', $email)->exists()) {
            return response()->json(['message' => 'البريد الإلكتروني مسجل مسبقاً.'], 409);
        }

        $id = 'usr-' . Str::random(8);
        $name = trim($validated['name']);
        $role = $validated['role'];

        DB::table('users')->insert([
            'id' => $id,
            'name' => $name,
            'email' => $email,
            'password' => Hash::make($validated['password']),
            'role' => $role,
            'active' => true,
            'phone' => '',
            'city' => 'خانيونس',
            'address' => '',
            'skin_type' => 'مختلطة',
            'wishlist' => json_encode([]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $roleLabel = match ($role) {
            'admin' => 'مدير عام',
            'manager' => 'مدير متجر',
            default => 'عميل',
        };
        AureliaLogger::pushNotification(
            'تم تفعيل صلاحياتك في أوريليا',
            "تم إنشاء حسابك بصلاحية ({$roleLabel}).",
            'system',
            'user',
            $id,
            $role === 'customer' ? '/profile' : "/{$role}"
        );
        AureliaLogger::recordActivity($request->user()->name, 'admin', "إنشاء حساب ({$name}) بصلاحية {$role}");

        return response()->json(['user' => AuthController::formatUser(DB::table('users')->where('id', $id)->first())], 201);
    }

    public function updateUser(Request $request, string $id): JsonResponse
    {
        if ($id === $request->user()->id) {
            return response()->json(['message' => 'لا يمكنك تعديل صلاحية أو حالة حسابك الحالي.'], 400);
        }

        $target = DB::table('users')->where('id', $id)->first();
        if (!$target) {
            return response()->json(['message' => 'المستخدم غير موجود.'], 404);
        }

        $validated = $request->validate([
            'role' => ['nullable', 'in:customer,manager,admin'],
            'active' => ['nullable', 'boolean'],
        ]);

        $nextRole = $validated['role'] ?? $target->role;
        $nextActive = array_key_exists('active', $validated) ? (bool) $validated['active'] : (bool) $target->active;

        DB::table('users')->where('id', $id)->update([
            'role' => $nextRole,
            'active' => $nextActive,
            'updated_at' => now(),
        ]);

        $roleLabel = match ($nextRole) {
            'admin' => 'مدير عام',
            'manager' => 'مدير متجر',
            default => 'عميل',
        };
        AureliaLogger::pushNotification(
            'تحديث صلاحيات الحساب',
            "تم تحديث دورك الوظيفي في متجر أوريليا إلى: {$roleLabel}.",
            'system',
            'user',
            $id,
            '/profile'
        );
        AureliaLogger::recordActivity($request->user()->name, 'admin', "تحديث صلاحيات المستخدم {$target->name}");

        return response()->json(['user' => AuthController::formatUser(DB::table('users')->where('id', $id)->first())]);
    }

    public function activity(): JsonResponse
    {
        $activity = DB::table('activity_logs')->orderByDesc('created_at')->limit(60)->get()->map(fn ($a) => [
            'id' => $a->id,
            'actorName' => $a->actor_name,
            'actorRole' => $a->actor_role,
            'action' => $a->action,
            'createdAt' => (string) $a->created_at,
        ]);

        return response()->json(['activity' => $activity]);
    }
}
