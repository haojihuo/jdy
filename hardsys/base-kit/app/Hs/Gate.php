<?php

namespace App\Hs;

use Illuminate\Contracts\Cache\Repository as Cache;
use Throwable;

/**
 * 权限点 + 数据范围（ai-locked）。
 *  - 权限点由 hardsys.json 声明，谁有什么由控制面「角色映射」决定，本地只缓存解析结果。
 *  - 企业超管（签名头 level=super_admin）天然全权限 / all，不用问平台。
 *  - 平台不可达时拒绝（fail-closed），不会退化成放行。
 */
final class Gate
{
    public const SCOPE_SELF = 'self';

    public const SCOPE_DEPT = 'dept';

    public const SCOPE_ALL = 'all';

    private const RANK = [self::SCOPE_SELF => 1, self::SCOPE_DEPT => 2, self::SCOPE_ALL => 3];

    /** @var array<int, array<string, string>> 本请求内缓存 */
    private array $memo = [];

    public function __construct(
        private readonly PlatformClient $platform,
        private readonly Cache $cache,
        private readonly Manifest $manifest,
        private readonly int $cacheTtl,
    ) {}

    /** 该成员在本系统的 permission => data_scope @return array<string, string> */
    public function permissionsOf(Identity $id): array
    {
        if (isset($this->memo[$id->userId])) {
            return $this->memo[$id->userId];
        }
        if ($id->isSuperAdmin()) {
            return $this->memo[$id->userId] = array_fill_keys($this->manifest->permissionKeys(), self::SCOPE_ALL);
        }
        $key = 'hs:perms:'.$id->userId;
        $cached = $this->cache->get($key);
        if (is_array($cached)) {
            return $this->memo[$id->userId] = $cached;
        }
        try {
            $r = $this->platform->resolvePermissions($id->userId);
        } catch (HsException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw HsException::unavailable('权限服务暂不可用：'.$e->getMessage());
        }
        $perms = [];
        foreach ((array) $r['permissions'] as $p => $scope) {
            if (isset(self::RANK[$scope])) {
                $perms[(string) $p] = (string) $scope;
            }
        }
        $ttl = max(5, min($this->cacheTtl, (int) ($r['ttl'] ?? $this->cacheTtl)));
        $this->cache->put($key, $perms, $ttl);

        return $this->memo[$id->userId] = $perms;
    }

    public function allows(Identity $id, string $permission): bool
    {
        return isset($this->permissionsOf($id)[$permission]);
    }

    /** 没权限就抛 403 */
    public function authorize(Identity $id, string $permission): void
    {
        if (! $this->allows($id, $permission)) {
            $label = $this->manifest->permissionLabel($permission) ?? $permission;
            throw HsException::forbidden("没有「{$label}」权限", 'HS_PERMISSION_DENIED');
        }
    }

    /** 该权限点下的数据范围（没权限返回 null） */
    public function scope(Identity $id, string $permission): ?string
    {
        return $this->permissionsOf($id)[$permission] ?? null;
    }

    public static function rank(string $scope): int
    {
        return self::RANK[$scope] ?? 0;
    }

    public function forget(Identity $id): void
    {
        unset($this->memo[$id->userId]);
        $this->cache->forget('hs:perms:'.$id->userId);
    }
}
