<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AureliaLogger
{
    public static function pushNotification(
        string $title,
        string $message,
        string $category = 'promo',
        string $targetType = 'all',
        string $targetValue = '*',
        string $link = '/notifications'
    ): object {
        $id = 'notif-' . Str::random(8);
        $now = now();

        DB::table('notifications')->insert([
            'id' => $id,
            'title' => $title,
            'message' => $message,
            'category' => $category,
            'target_type' => $targetType,
            'target_value' => $targetValue,
            'link' => $link,
            'read_by' => json_encode([]),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return DB::table('notifications')->where('id', $id)->first();
    }

    public static function recordActivity(string $actorName, string $actorRole, string $action): void
    {
        DB::table('activity_logs')->insert([
            'id' => 'act-' . Str::random(8),
            'actor_name' => mb_substr($actorName, 0, 120),
            'actor_role' => mb_substr($actorRole, 0, 30),
            'action' => mb_substr($action, 0, 255),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
