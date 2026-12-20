<?php

namespace App\Survey;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 只读地问平台 company-service：这个成员在企业里是什么等级。
 * 与 hardsys / ai-service 同一接口（/api/v1/internal/admin-perm/effective），上游零改动。
 * 出错一律当作 employee：拿不到就按最小权限算。
 */
final class PlatformProbe
{
    public function __construct(private readonly string $companyUrl, private readonly int $ttl) {}

    /** super_admin / admin / employee */
    public function permissionLevel(int $companyId, int $userId): string
    {
        if ($companyId <= 0 || $userId <= 0) {
            return 'employee';
        }
        if ($this->companyUrl === '') {
            return 'employee';
        }

        return Cache::remember("survey:level:{$companyId}:{$userId}", max(1, $this->ttl), function () use ($companyId, $userId): string {
            try {
                // 公共内部口令：company-service 以后会拒绝不带它的直连请求；没配就不带（对方强制开关没开之前不受影响）。
                // 走 config() 读，config:cache 之后仍有效
                $token = (string) config('survey.internal_service_token', '');
                $resp = Http::timeout(5)->acceptJson()->withHeaders([
                    'X-Company-Id' => (string) $companyId,
                    'X-User-Id' => (string) $userId,
                ] + ($token === '' ? [] : ['X-Internal-Service-Token' => $token]))->get($this->companyUrl.'/api/v1/internal/admin-perm/effective', ['user_id' => $userId]);
                $level = $resp->successful() ? ($resp->json('permission_level') ?? '') : '';

                return in_array($level, ['super_admin', 'admin', 'employee'], true) ? $level : 'employee';
            } catch (Throwable $e) {
                Log::warning('survey.platform_probe_failed', ['company_id' => $companyId, 'error' => $e->getMessage()]);

                return 'employee';
            }
        });
    }

    /**
     * R1：能不能用「问卷管理」（组织权限 → 管理员权限配置 → 基础设置 → AI 应用权限 → 问卷管理）。
     * 企业超管天然能；管理员要勾这一项；普通员工不能（填写不受影响）。同一个接口的 perm_keys，问不到按不能。
     */
    public function canManageSurveys(int $companyId, int $userId): bool
    {
        if ($companyId <= 0 || $userId <= 0 || $this->companyUrl === '') {
            return false;
        }

        return Cache::remember("survey:apperm:{$companyId}:{$userId}", max(1, $this->ttl), function () use ($companyId, $userId): string {
            try {
                $token = (string) config('survey.internal_service_token', '');
                $resp = Http::timeout(5)->acceptJson()->withHeaders([
                    'X-Company-Id' => (string) $companyId,
                    'X-User-Id' => (string) $userId,
                ] + ($token === '' ? [] : ['X-Internal-Service-Token' => $token]))->get($this->companyUrl.'/api/v1/internal/admin-perm/effective', ['user_id' => $userId]);
                if (! $resp->successful()) {
                    return 'n';
                }
                $level = $resp->json('permission_level');
                $keys = $resp->json('perm_keys');

                return $level === 'super_admin' || ($level === 'admin' && is_array($keys) && in_array('survey', $keys, true)) ? 'y' : 'n';
            } catch (Throwable $e) {
                Log::warning('survey.platform_probe_failed', ['company_id' => $companyId, 'error' => $e->getMessage()]);

                return 'n';
            }
        }) === 'y';
    }
}
