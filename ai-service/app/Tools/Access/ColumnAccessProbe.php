<?php

namespace App\Tools\Access;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 运行工具前确认「这个人在这个栏目能写」——复用 company-service 发布生效权限接口：
 *   GET /api/v1/system-apps/{sys}/columns/{col}/publish/effective-access
 *   → { data_scope, can_create, can_read, can_mutate, is_super_admin }
 *
 * 查不到一律当作不可写（fail closed）；可用 tools.check_column_access 关掉。
 */
final class ColumnAccessProbe
{
    private const TTL = 30;

    /** @return array{can_write: bool, reason: string} */
    public function canWrite(int $companyId, int $userId, string $systemKey, string $columnKey): array
    {
        if (! (bool) config('tools.check_column_access', true)) {
            return ['can_write' => true, 'reason' => 'check_disabled'];
        }
        if ($companyId <= 0 || $userId <= 0 || $systemKey === '' || $columnKey === '') {
            return ['can_write' => false, 'reason' => 'missing_context'];
        }

        return Cache::remember("ai_tool:colacc:{$companyId}:{$userId}:{$systemKey}:{$columnKey}", self::TTL, function () use ($companyId, $userId, $systemKey, $columnKey): array {
            $base = rtrim((string) config('atomic.company_url'), '/');
            if ($base === '') {
                return ['can_write' => false, 'reason' => 'company_url_missing'];
            }
            try {
                $resp = Http::timeout(8)->acceptJson()
                    ->withHeaders(['X-Company-Id' => (string) $companyId, 'X-User-Id' => (string) $userId] + \App\Support\ServiceAuth::token())
                    ->get($base.'/api/v1/system-apps/'.rawurlencode($systemKey).'/columns/'.rawurlencode($columnKey).'/publish/effective-access');
            } catch (Throwable $e) {
                Log::warning('ai_tool.column_access_failed', ['error' => \App\Tools\Runtime\ErrorText::log($e)]);

                return ['can_write' => false, 'reason' => 'company_unreachable'];
            }
            if (! $resp->successful()) {
                return ['can_write' => false, 'reason' => 'http_'.$resp->status()];
            }
            $body = $resp->json();
            $data = is_array($body['data'] ?? null) ? $body['data'] : (is_array($body) ? $body : []);
            $ok = ! empty($data['is_super_admin']) || ! empty($data['can_create']) || ! empty($data['can_mutate']);

            return ['can_write' => $ok, 'reason' => $ok ? 'ok' : 'no_write_scope'];
        });
    }
}
