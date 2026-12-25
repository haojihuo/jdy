<?php

namespace App\Market;

use App\Models\AiTool;
use App\Support\ServiceAuth;
use App\Tools\Runtime\ErrorText;
use App\Tools\Runtime\ToolException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * 应用功能拆开卖：工具所属的功能，这家企业买了没有。
 *
 * 先看 tool-license 回答里有没有功能划分（那一次本来就要问，不多查），再看工具上的标记，归某个功能管的才查锁定清单。
 * 查到的结果 5 秒内直接用；清单一时查不到时，10 分钟内真正查到过的结果照旧算，再久就不跑。
 * 查不到不记下来，也不会让上次的结果多活一会儿。
 */
final class ModuleGate
{
    /** 直接用上次结果的秒数：开通、到期后最多这么久生效 */
    public const FRESH_SECONDS = 5;

    /** 清单查不到时，上次结果还算数的秒数，从真正查到那一刻算起 */
    public const TRUST_SECONDS = 600;

    /**
     * @param  array<string, mixed>  $license  ToolLicenseGate 的判定结果
     *
     * @throws ToolException 403 没开通 / 已到期，503 查不到
     */
    public static function assertOpen(AiTool $tool, int $companyId, array $license): void
    {
        $mark = ModuleWire::mark($tool);
        if (! array_key_exists(ModuleWire::SPLIT_REV, $license)) {
            // market 也问不到（或者是老格式的缓存）：只有明确归某个功能管的才查，其余和以前一样
            if (($mark['key'] ?? null) === null) {
                return;
            }
        } else {
            if ($license[ModuleWire::SPLIT_REV] === null) {
                return; // 没有功能划分，或者开关关着：留着旧标记也不查
            }
            if ($mark === null || ! ModuleWire::revCounts($mark['rev'], $license)) {
                self::todo((int) $tool->id, $mark === null ? 'no_mark' : 'rev_mismatch');

                throw ModuleWire::refuse(null);
            }
            if ($mark['key'] === null) {
                return;
            }
        }
        $state = self::state((int) $tool->id, $companyId);
        if ($state !== ModuleWire::OPEN) {
            throw ModuleWire::refuse($state);
        }
    }

    /** 立刻忘掉这个工具查到过的结果；正在路上的那次查询回来了也不算数 */
    public static function forget(int $toolId, int $companyId): void
    {
        Cache::put(self::eraKey($companyId, $toolId), Str::random(16), 86400);
        Cache::forget(self::stateKey($companyId, $toolId));
    }

    /** OPEN / LOCKED / READONLY；null = 查不到 */
    private static function state(int $toolId, int $companyId): ?string
    {
        $era = (string) Cache::get(self::eraKey($companyId, $toolId), '');
        $kept = Cache::get(self::stateKey($companyId, $toolId));
        if (! is_array($kept) || ($kept['era'] ?? null) !== $era || ! isset($kept['state'], $kept['at'])) {
            $kept = null;
        }
        $now = now()->getTimestamp();
        if ($kept !== null && $now - (int) $kept['at'] < self::FRESH_SECONDS) {
            return $kept['state'];
        }
        $live = self::fetch($toolId, $companyId);
        if ($live !== null) {
            Cache::put(self::stateKey($companyId, $toolId), ['state' => $live, 'at' => $now, 'era' => $era], self::TRUST_SECONDS);

            return $live;
        }

        return $kept !== null && $now - (int) $kept['at'] < self::TRUST_SECONDS ? $kept['state'] : null;
    }

    private static function fetch(int $toolId, int $companyId): ?string
    {
        $base = rtrim((string) config('atomic.company_url'), '/');
        if ($base === '') {
            return null;
        }
        try {
            $res = Http::withHeaders(['X-Company-Id' => (string) $companyId] + ServiceAuth::token())
                ->acceptJson()->connectTimeout(1)->timeout(2)
                ->get($base.ModuleWire::LOCKS_PATH);
            $state = $res->status() === 200 ? ModuleWire::stateOf($res->json(), $toolId) : null;
            if ($state === null) {
                Log::warning('market.module_locks.bad_response', ['tool_id' => $toolId, 'status' => $res->status()]);
            }

            return $state;
        } catch (Throwable $e) {
            Log::warning('market.module_locks.unreachable', ['tool_id' => $toolId, 'error' => ErrorText::log($e)]);

            return null;
        }
    }

    /** 标记没打好：留一条待办给运维，同一企业同一工具 10 分钟一条 */
    private static function todo(int $toolId, string $reason): void
    {
        // 工具编号全平台唯一，已经分得开企业
        if (Cache::add('market:module-todo:v1:'.$toolId, 1, 600)) {
            Log::warning('market.tool_module.todo', ['tool_id' => $toolId, 'reason' => $reason]);
        }
    }

    private static function stateKey(int $companyId, int $toolId): string
    {
        return "market:module-state:v1:{$companyId}:{$toolId}";
    }

    private static function eraKey(int $companyId, int $toolId): string
    {
        return "market:module-era:v1:{$companyId}:{$toolId}";
    }
}
