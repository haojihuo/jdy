<?php

namespace App\SiteDelegate\Services;

use App\Site\Support\SiteException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 服务商身份核验：partner-service GET /api/v1/internal/partner/entitlements/{company_id}
 * （头 X-Partner-Internal-Token、X-Service-Name: site-service；回 {data: {subject, memberships[]}}）。
 *
 * 正常服务商 = 有伙伴主体、主体 status = NORMAL（没被拉黑 / 停用）、至少一个 live 身份。结果缓存 partner_cache_seconds（默认 60 秒）。
 * 没配口令 / 连不上 / 回包不认识 → 503 SITE_DELEGATE_PARTNER_UNAVAILABLE（fail-closed：宁可暂时进不了，也不在不知道身份时放行）。
 * require_partner_check=false（只在开发环境）→ 不问，按「正常」处理，subject_id 用调用方给的值。
 */
class PartnerCheck
{
    /** @return array{ok: bool, subject_id: int, name: string, reason: ?string} */
    public function forCompany(int $partnerCompanyId): array
    {
        if ($partnerCompanyId <= 0) {
            return ['ok' => false, 'subject_id' => 0, 'name' => '', 'reason' => 'no_company'];
        }
        if (! (bool) config('site_delegate.require_partner_check', true)) {
            return ['ok' => true, 'subject_id' => 0, 'name' => '', 'reason' => 'check_off'];
        }
        $ttl = (int) config('site_delegate.partner_cache_seconds', 60);
        $key = 'site_delegate:partner:'.$partnerCompanyId;
        if ($ttl > 0) {
            try {
                $hit = Cache::get($key);
                if (is_array($hit)) {
                    return $hit;
                }
            } catch (Throwable) {
            }
        }
        $out = $this->fetch($partnerCompanyId);
        if ($ttl > 0) {
            try {
                Cache::put($key, $out, $ttl);
            } catch (Throwable) {
            }
        }

        return $out;
    }

    public function forget(int $partnerCompanyId): void
    {
        try {
            Cache::forget('site_delegate:partner:'.$partnerCompanyId);
        } catch (Throwable) {
        }
    }

    /** @return array{ok: bool, subject_id: int, name: string, reason: ?string} */
    private function fetch(int $partnerCompanyId): array
    {
        $url = (string) config('site_delegate.partner_url', '');
        $token = (string) config('site_delegate.partner_internal_token', '');
        if ($url === '' || $token === '') {
            throw new SiteException(503, 'SITE_DELEGATE_PARTNER_UNAVAILABLE', '服务商身份核验未配置，暂时不能使用代建授权');
        }
        try {
            $res = Http::timeout((int) config('site_delegate.http_timeout', 4))->connectTimeout(1)->acceptJson()
                ->withHeaders(['X-Partner-Internal-Token' => $token, 'X-Service-Name' => 'site-service'])
                ->get($url.'/api/v1/internal/partner/entitlements/'.$partnerCompanyId);
        } catch (Throwable $e) {
            Log::warning('site_delegate.partner_unavailable', ['error' => class_basename($e)]);
            throw new SiteException(503, 'SITE_DELEGATE_PARTNER_UNAVAILABLE', '服务商身份核验暂时不可用，请稍后再试');
        }
        $data = $res->json('data');
        if (! $res->successful() || ! is_array($data) || ! array_key_exists('subject', $data)) {
            Log::warning('site_delegate.partner_bad_response', ['status' => $res->status()]);
            throw new SiteException(503, 'SITE_DELEGATE_PARTNER_UNAVAILABLE', '服务商身份核验暂时不可用，请稍后再试');
        }
        $s = $data['subject'];
        if (! is_array($s) || (int) ($s['id'] ?? 0) <= 0) {
            return ['ok' => false, 'subject_id' => 0, 'name' => '', 'reason' => 'not_partner'];
        }
        $subjectId = (int) $s['id'];
        $name = mb_substr((string) ($s['name'] ?? ''), 0, 100);
        if ((int) ($s['company_id'] ?? 0) !== $partnerCompanyId) {
            return ['ok' => false, 'subject_id' => $subjectId, 'name' => $name, 'reason' => 'company_mismatch'];
        }
        if ((string) ($s['status'] ?? '') !== 'NORMAL') {
            return ['ok' => false, 'subject_id' => $subjectId, 'name' => $name, 'reason' => 'subject_'.strtolower((string) ($s['status'] ?? 'unknown'))];
        }
        $live = false;
        foreach ((array) ($data['memberships'] ?? []) as $m) {
            if (is_array($m) && ! empty($m['live'])) {
                $live = true;
                break;
            }
        }

        return ['ok' => $live, 'subject_id' => $subjectId, 'name' => $name, 'reason' => $live ? null : 'no_live_membership'];
    }
}
