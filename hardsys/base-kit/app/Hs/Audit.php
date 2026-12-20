<?php

namespace App\Hs;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 系统内审计（ai-locked）：谁、什么时候、对什么、做了什么。写 hs_audit_logs；写不进去只告警，不影响业务。
 */
final class Audit
{
    /** @param array<string, mixed> $detail */
    public function record(string $action, ?string $resource, array $detail = [], string $result = 'ok'): void
    {
        $id = Hs::userOrNull();
        /** @var Request|null $req */
        $req = app()->bound('request') ? app('request') : null;
        try {
            DB::table('hs_audit_logs')->insert([
                'user_id' => $id?->userId,
                'user_name' => $id?->name,
                'action' => mb_substr($action, 0, 64),
                'resource' => $resource !== null ? mb_substr($resource, 0, 128) : null,
                'result' => mb_substr($result, 0, 16),
                'detail' => $detail === [] ? null : json_encode($detail, JSON_UNESCAPED_UNICODE),
                'ip' => $req?->ip(),
                'created_at' => now(),
            ]);
        } catch (Throwable $e) {
            Log::warning('hs audit write failed', ['action' => $action, 'error' => $e->getMessage()]);
        }
    }
}
