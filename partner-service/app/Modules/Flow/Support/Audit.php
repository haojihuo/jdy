<?php

namespace App\Modules\Flow\Support;

use Illuminate\Support\Facades\DB;

/** 平台配置操作审计（P2 §4.10：定义的增改发布写前后值、操作人、IP） */
final class Audit
{
    public static function log(?int $actorId, string $action, string $targetType, ?string $targetId, mixed $before, mixed $after, ?string $ip = null): void
    {
        DB::table('pf_audit_logs')->insert([
            'actor_id' => $actorId,
            'action' => $action,
            'target_type' => $targetType,
            'target_id' => $targetId,
            'before' => J::enc($before),
            'after' => J::enc($after),
            'ip' => $ip,
            'created_at' => now(),
        ]);
    }
}
