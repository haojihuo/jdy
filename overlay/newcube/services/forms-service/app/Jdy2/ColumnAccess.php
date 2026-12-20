<?php

namespace App\Jdy2;

use Illuminate\Support\Facades\Http;

/**
 * jdy2 overlay（S05）：某个人对某个栏目的数据权限，向 company-service 问。
 * 和网关算 X-Form-* 权限头用的是同一个 effective-access 接口，口径一致。每个请求内缓存。
 *
 * 用在「一张表单里引用另一张表单」的地方：网关给的权限头只对应正在操作的这张表单，
 * 被引用的那张（选择数据、关联前置）要另外问，否则就成了查别人看不到的数据的旁路。
 */
final class ColumnAccess
{
    /** @var array<string, array{can_read: bool, created_by: ?list<int>}> */
    private array $cache = [];

    /**
     * @return array{can_read: bool, created_by: ?list<int>} created_by = null 表示不限创建人
     *
     * @throws \RuntimeException 权限服务问不到
     */
    public function of(int $companyId, int $userId, int $systemId, int $columnId): array
    {
        $key = $companyId.':'.$userId.':'.$systemId.':'.$columnId;
        if (isset($this->cache[$key])) {
            return $this->cache[$key];
        }
        $none = ['can_read' => false, 'created_by' => []];
        if ($companyId <= 0 || $userId <= 0 || $systemId <= 0 || $columnId <= 0) {
            return $none;
        }
        $base = rtrim((string) config('services.company.url', ''), '/');
        if ($base === '') {
            throw new \RuntimeException('column access: company url empty');
        }
        $r = Http::timeout(10)->acceptJson()->withHeaders([
            'X-Company-Id' => (string) $companyId,
            'X-User-Id' => (string) $userId,
        ])->get($base.'/api/v1/system-apps/'.$systemId.'/columns/'.$columnId.'/publish/effective-access');
        if ($r->status() === 403 || $r->status() === 404) {
            return $this->cache[$key] = $none;
        }
        $data = $r->json();
        if (! $r->successful() || ! is_array($data)) {
            throw new \RuntimeException('column access: upstream status '.$r->status());
        }
        if (empty($data['can_read'])) {
            return $this->cache[$key] = $none;
        }
        $ids = $data['created_by_user_ids'] ?? null;

        return $this->cache[$key] = [
            'can_read' => true,
            'created_by' => is_array($ids)
                ? array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $i): bool => $i > 0)))
                : null,
        ];
    }
}
