<?php

namespace App\SitePartnerKit\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 当前企业是不是「正常状态」的服务商：调 partner-service MB 的卖家上下文
 *   GET {PARTNER_URL}/api/v1/internal/partner/market/seller-context?company_id=&user_id=
 *   头 X-Partner-Internal-Token（= PARTNER_INTERNAL_TOKEN）、X-Service-Name: site-service
 * 返回 subject_id 当 partner_id。status_summary 只认 ACTIVE / GRACE。结果缓存 60 秒（不是服务商也缓存，防刷）。
 * 口令没配 / partner 不通 → 当作不是服务商（拒绝，不放行）。
 */
class PartnerDirectory
{
    public const OK_STATUSES = ['ACTIVE', 'GRACE'];

    /** @return array{partner_id: int, name: string, status: string}|null */
    public function resolve(int $companyId, int $userId): ?array
    {
        if ($companyId <= 0) {
            return null;
        }
        $ttl = (int) config('site_kit.partner_cache_seconds', 60);

        $hit = Cache::get('site_kit:partner:'.$companyId);
        if (is_array($hit)) {
            return $hit['partner_id'] > 0 ? $hit : null;
        }
        $res = $this->fetch($companyId, $userId);
        if ($res !== false) {
            Cache::put('site_kit:partner:'.$companyId, $res ?? ['partner_id' => 0], $ttl);
        }

        return $res ?: null;
    }

    /** @return array{partner_id: int, name: string, status: string}|null|false  false = 查询失败（不缓存） */
    protected function fetch(int $companyId, int $userId): array|null|false
    {
        $token = (string) config('site_kit.partner_token', '');
        if ($token === '') {
            Log::warning('site_kit.partner_token_missing');

            return false;
        }
        try {
            $r = Http::timeout((int) config('site_kit.http_timeout', 8))
                ->withHeaders(['X-Partner-Internal-Token' => $token, 'X-Service-Name' => 'site-service', 'X-Company-Id' => (string) $companyId, 'X-User-Id' => (string) $userId, 'Accept' => 'application/json'])
                ->get(config('site_kit.partner_url').'/api/v1/internal/partner/market/seller-context', ['company_id' => $companyId, 'user_id' => $userId]);
            if ($r->status() === 404) {
                return null;
            }
            if (! $r->successful()) {
                Log::warning('site_kit.partner_lookup_failed', ['status' => $r->status()]);

                return false;
            }
            $d = $r->json('data');
            if (! is_array($d) || (int) ($d['subject_id'] ?? 0) <= 0) {
                return null;
            }
            if (! in_array((string) ($d['status_summary'] ?? ''), self::OK_STATUSES, true)) {
                return null;
            }

            return ['partner_id' => (int) $d['subject_id'], 'name' => mb_substr((string) ($d['name'] ?? ''), 0, 64), 'status' => (string) $d['status_summary']];
        } catch (Throwable $e) {
            Log::warning('site_kit.partner_lookup_error', ['error' => class_basename($e)]);

            return false;
        }
    }
}
