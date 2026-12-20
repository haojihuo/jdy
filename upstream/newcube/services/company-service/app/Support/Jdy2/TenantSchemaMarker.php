<?php

namespace App\Support\Jdy2;

use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * jdy2 overlay 新增文件（审计修复 Z-126）：记住「这个租户库已经迁移到当前版本」。
 *
 * 上游 TenantMysqlMigrationService::ensureSchema 每次都 Artisan::call('migrate')，而组织、菜单、权限、发布
 * 这些接口每个请求都会调它（/auth/me 间接每个请求一次）：每次都要启动迁移器、查 migrations 表、扫 33 个迁移文件。
 * 20-identity.mjs 在 ensureSchema 里加两行：标记还新鲜就直接返回；真跑过一次 migrate 之后打标记。
 *
 * 标记的键里带「迁移文件清单的指纹」（文件名 + 大小 + 修改时间）：上游新增或改了迁移文件，指纹就变，
 * 旧标记自动作废，下一个请求会照常迁移。部署时 apply-overlay.sh 的 optimize:clear 也会清掉全部标记。
 * 命令行（tenant:migrate、开通重试）不看标记，永远真跑。
 */
final class TenantSchemaMarker
{
    private const MIGRATIONS_PATH = 'database/migrations/tenant_mysql';

    /** @var array<int, true> 同一个进程里已经确认过的租户，省掉重复读缓存 */
    private static array $seen = [];

    private static ?string $fingerprint = null;

    public static function isFresh(int $companyId): bool
    {
        if ($companyId <= 0 || self::ttl() <= 0 || app()->runningInConsole()) {
            return false;
        }
        if (isset(self::$seen[$companyId])) {
            return true;
        }

        try {
            if (Cache::get(self::key($companyId)) === true) {
                self::$seen[$companyId] = true;

                return true;
            }
        } catch (Throwable) {
            // 缓存读不了就当没有标记，退回上游行为（真跑一次 migrate）
        }

        return false;
    }

    public static function mark(int $companyId): void
    {
        if ($companyId <= 0 || self::ttl() <= 0) {
            return;
        }
        self::$seen[$companyId] = true;

        try {
            Cache::put(self::key($companyId), true, self::ttl());
        } catch (Throwable) {
            // 标记写不进去只是下次再跑一遍 migrate，不影响正确性
        }
    }

    private static function ttl(): int
    {
        return (int) config('jdy2.tenant_schema_marker_seconds', 3600);
    }

    private static function key(int $companyId): string
    {
        return 'jdy2:tenant-schema:'.self::fingerprint().':'.$companyId;
    }

    private static function fingerprint(): string
    {
        if (self::$fingerprint !== null) {
            return self::$fingerprint;
        }

        $parts = [];
        foreach (glob(base_path(self::MIGRATIONS_PATH).'/*.php') ?: [] as $file) {
            $parts[] = basename($file).':'.@filesize($file).':'.@filemtime($file);
        }
        sort($parts);

        return self::$fingerprint = substr(sha1(implode('|', $parts)), 0, 16);
    }
}
