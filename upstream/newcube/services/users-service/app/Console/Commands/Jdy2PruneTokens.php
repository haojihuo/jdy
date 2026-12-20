<?php

namespace App\Console\Commands;

use App\Models\PersonalAccessToken;
use Illuminate\Console\Command;

/**
 * jdy2 overlay 新增文件（审计修复 Z-191 / Z-077）：清理已经失效的登录 token。
 *
 * 上游只在某个用户「再次登录」时顺手清他自己的过期 token，不再登录的人的 token 永远留在表里
 *（审计时 94 枚里 82 枚已过期）。这个命令按和 TokenPolicy 相同的口径删：
 * 过了有效期的、空闲超时的、建企前会话超过自己那段有效期的。
 * 由 cron 每天跑一次（cron 由运维脚本安装）；手工执行：php artisan jdy2:prune-tokens [--dry-run]
 */
class Jdy2PruneTokens extends Command
{
    protected $signature = 'jdy2:prune-tokens {--dry-run : 只统计不删除}';

    protected $description = '删除已过期 / 空闲超时的登录 token（jdy2 overlay）';

    public function handle(): int
    {
        $now = now();
        $ttl = (int) config('sanctum.expiration', 0);
        $idle = (int) config('jdy2.token_idle_minutes', 0);
        $grace = (int) config('jdy2.token_touch_seconds', 300);
        $prelogin = (int) config('jdy2.prelogin_token_ttl_minutes', 30);

        $query = PersonalAccessToken::query()->where(function ($q) use ($now, $ttl, $idle, $grace, $prelogin): void {
            $q->where(function ($expired) use ($now): void {
                $expired->whereNotNull('expires_at')->where('expires_at', '<=', $now);
            });
            if ($ttl > 0) {
                $q->orWhere('created_at', '<=', $now->copy()->subMinutes($ttl));
            }
            if ($prelogin > 0) {
                $q->orWhere(function ($pre) use ($now, $prelogin): void {
                    $pre->whereNull('company_id')->where('created_at', '<=', $now->copy()->subMinutes($prelogin));
                });
            }
            if ($idle > 0) {
                $deadline = $now->copy()->subMinutes($idle)->subSeconds($grace);
                $q->orWhere(function ($stale) use ($deadline): void {
                    $stale->where(function ($used) use ($deadline): void {
                        $used->whereNotNull('last_used_at')->where('last_used_at', '<=', $deadline);
                    })->orWhere(function ($never) use ($deadline): void {
                        $never->whereNull('last_used_at')->where('created_at', '<=', $deadline);
                    });
                });
            }
        });

        $count = (clone $query)->count();
        if ($this->option('dry-run')) {
            $this->info("可清理的 token：{$count} 枚（dry-run，未删除）");

            return self::SUCCESS;
        }

        $deleted = $query->delete();
        $this->info("已清理 token：{$deleted} 枚");

        return self::SUCCESS;
    }
}
