<?php

namespace App\Insight\Access;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * 提问者对表单的数据范围。
 *
 * 复刻网关 FormsEngineController::resolvePublishAccessHeaders：问 company-service 的
 * publish/effective-access，拿到 data_scope / created_by_user_ids / can_read 等。
 * 问数走的不是网关表单接口，所以这一步要自己做，否则就是越权读全量。
 *
 * 失败策略是「宁可少看」：接口 403 / 404 → 无权；网络错误 / 5xx → 当作无权并记日志，
 * 绝不在拿不到权限时放行全量。结果按 company/user/system/column 缓存 60 秒。
 */
class ScopeResolver
{
    private const TIMEOUT = 15;

    private const TTL_SECONDS = 60;

    /** @var array<string, FormAccess> 同一请求内的内存缓存，一个问题常会查同一张表好几次 */
    private array $memo = [];

    public function resolve(int $companyId, int $userId, int $systemAppId, int $columnId): FormAccess
    {
        if ($companyId <= 0 || $userId <= 0 || $systemAppId <= 0 || $columnId <= 0) {
            return FormAccess::denied();
        }

        $key = "ai-insight:scope:{$companyId}:{$userId}:{$systemAppId}:{$columnId}";

        if (isset($this->memo[$key])) {
            return $this->memo[$key];
        }

        $cached = Cache::get($key);
        if (is_array($cached)) {
            return $this->memo[$key] = $this->fromArray($cached);
        }

        $access = $this->fetch($companyId, $userId, $systemAppId, $columnId);

        // 只缓存明确的结论；网络抖动导致的 denied 不缓存，下次再试
        if ($access !== null) {
            Cache::put($key, $this->toArray($access), self::TTL_SECONDS);

            return $this->memo[$key] = $access;
        }

        return FormAccess::denied();
    }

    public function forget(int $companyId, int $userId, int $systemAppId, int $columnId): void
    {
        $key = "ai-insight:scope:{$companyId}:{$userId}:{$systemAppId}:{$columnId}";
        unset($this->memo[$key]);
        Cache::forget($key);
    }

    /** 拿到明确结论返回 FormAccess；拿不到（网络 / 5xx）返回 null */
    private function fetch(int $companyId, int $userId, int $systemAppId, int $columnId): ?FormAccess
    {
        $url = rtrim((string) config('atomic.company_url'), '/')
            .'/api/v1/system-apps/'.$systemAppId.'/columns/'.$columnId.'/publish/effective-access';

        try {
            $response = Http::timeout(self::TIMEOUT)
                ->acceptJson()
                ->withHeaders([
                    'X-Company-Id' => (string) $companyId,
                    'X-User-Id' => (string) $userId,
                ] + \App\Support\ServiceAuth::token())
                ->get($url);
        } catch (ConnectionException $e) {
            Log::warning('ai-insight: effective-access 不可达', ['column_id' => $columnId, 'error' => $e->getMessage()]);

            return null;
        }

        if (in_array($response->status(), [403, 404], true)) {
            return FormAccess::denied();
        }

        if ($response->failed()) {
            Log::warning('ai-insight: effective-access 失败', ['column_id' => $columnId, 'status' => $response->status()]);

            return null;
        }

        $data = $response->json();
        if (! is_array($data)) {
            return null;
        }

        $createdBy = null;
        if (array_key_exists('created_by_user_ids', $data)) {
            $ids = $data['created_by_user_ids'];
            if ($ids === null) {
                $createdBy = null;
            } elseif (is_array($ids)) {
                $createdBy = array_values(array_unique(array_filter(
                    array_map(static fn ($id): int => (int) $id, $ids),
                    static fn (int $id): bool => $id > 0,
                )));
            } else {
                $createdBy = [];
            }
        }

        return new FormAccess(
            canRead: ! empty($data['can_read']),
            createdByUserIds: $createdBy,
            dataScope: isset($data['data_scope']) && is_string($data['data_scope']) ? $data['data_scope'] : '',
            isSuperAdmin: ! empty($data['is_super_admin']),
            canCreate: ! empty($data['can_create']),
            canMutate: ! empty($data['can_mutate']),
        );
    }

    /** @return array<string, mixed> */
    private function toArray(FormAccess $access): array
    {
        return [
            'can_read' => $access->canRead,
            'created_by_user_ids' => $access->createdByUserIds,
            'data_scope' => $access->dataScope,
            'is_super_admin' => $access->isSuperAdmin,
            'can_create' => $access->canCreate,
            'can_mutate' => $access->canMutate,
        ];
    }

    /** @param  array<string, mixed>  $data */
    private function fromArray(array $data): FormAccess
    {
        return new FormAccess(
            canRead: (bool) ($data['can_read'] ?? false),
            createdByUserIds: is_array($data['created_by_user_ids'] ?? null) ? array_map('intval', $data['created_by_user_ids']) : null,
            dataScope: (string) ($data['data_scope'] ?? ''),
            isSuperAdmin: (bool) ($data['is_super_admin'] ?? false),
            canCreate: (bool) ($data['can_create'] ?? false),
            canMutate: (bool) ($data['can_mutate'] ?? false),
        );
    }
}
