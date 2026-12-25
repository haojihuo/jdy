<?php

namespace App\Market;

use App\Models\AiTool;
use App\Tools\Runtime\ToolException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 市场来源 AI 小工具运行前查授权（M3 §5.4 ToolRunner 行、契约 15 §6.2 E1）。
 *
 * 调 market：GET {MARKET_URL}/api/v1/internal/market/tool-license?company_id=&tool_id=
 *   头：X-Market-Internal-Token: MARKET_INTERNAL_TOKEN、X-Service-Name: ai-service
 *   回：{code:'OK', data:{tool_id, allowed, state, license_id, product_id}}
 *
 * 可用性取舍（M3 §5.4）：工具运行是客户日常填表的一环，market 短暂不可用不能把所有市场工具都停掉，所以
 *   - 结果缓存 60 秒（一次批量运行几百行只查一次）；
 *   - 另存「最后一次成功结果」24 小时：market 不可用时按它判；
 *   - 超过 24 小时仍拿不到任何结果 → 放行并告警（fail-open），由网关那道闸和事后对账兜底。
 * 只对 source=market 的工具调用；非市场工具不发请求。
 */
final class ToolLicenseGate
{
    public const CACHE_TTL = 60;

    public const LAST_GOOD_TTL = 86400;

    public const READONLY_STATES = ['READONLY', 'TRIAL_FROZEN'];

    public const RENEW_URL = '/app-market/my-apps';

    /**
     * @return array<string, mixed> 放行时的判定结果（同 verdict），给功能检查接着用，免得再问一次
     *
     * @throws ToolException 不允许运行时 403 APP_LICENSE_READONLY / APP_LICENSE_SUSPENDED
     */
    public static function assertCanRun(AiTool $tool, int $companyId): array
    {
        if (! MarketToolMeta::isMarket($tool) || $companyId <= 0) {
            return [];
        }
        $v = self::verdict((int) $tool->id, $companyId);
        if ($v['allowed']) {
            return $v;
        }
        $meta = MarketToolMeta::get($tool);
        $state = $v['state'] !== null ? strtoupper((string) $v['state']) : null;
        $readonly = $state !== null && in_array($state, self::READONLY_STATES, true);
        $data = [
            'tool_id' => (int) $tool->id,
            'product_id' => $v['product_id'] ?? ($meta['product_id'] ?? null),
            'license_id' => $v['license_id'] ?? ($meta['license_id'] ?? null),
            'state' => $state,
            'renew_url' => self::RENEW_URL,
        ];

        throw new ToolException(
            $readonly ? \App\Extensions\Wording::of('这个 AI 小工具的授权处于只读状态，续费后可继续使用') : \App\Extensions\Wording::of('这个 AI 小工具的授权已停用，请续费或联系管理员'),
            $readonly ? 'APP_LICENSE_READONLY' : 'APP_LICENSE_SUSPENDED',
            403,
            false,
            ['data' => $data],
        );
    }

    /**
     * 判定结果。source：live 现查 / cache 60 秒缓存 / last_good 最后成功值 / fail_open 放行。
     * split_rev：功能划分的版本，null = 没有划分；fail_open 和老格式的缓存里没有这个键（= 不知道）。
     *
     * @return array{allowed: bool, state: ?string, license_id: mixed, product_id: mixed, source: string, split_rev?: ?string, split_revs?: list<string>|null}
     */
    public static function verdict(int $toolId, int $companyId): array
    {
        $key = self::cacheKey($companyId, $toolId);
        $cached = Cache::get($key);
        if (is_array($cached) && array_key_exists('allowed', $cached)) {
            return ['source' => 'cache'] + $cached;
        }

        $live = self::fetch($toolId, $companyId);
        if ($live !== null) {
            Cache::put($key, $live, self::CACHE_TTL);
            Cache::put(self::lastGoodKey($companyId, $toolId), ['at' => now()->getTimestamp(), 'verdict' => $live], self::LAST_GOOD_TTL);

            return ['source' => 'live'] + $live;
        }

        $last = Cache::get(self::lastGoodKey($companyId, $toolId));
        if (is_array($last) && is_array($last['verdict'] ?? null) && now()->getTimestamp() - (int) ($last['at'] ?? 0) <= self::LAST_GOOD_TTL) {
            return ['source' => 'last_good'] + $last['verdict'];
        }

        // 超过 24 小时拿不到任何授权结果：放行 + 告警（不缓存，market 一恢复下一次就按真实结果判）
        Log::warning('market.tool_license.fail_open', ['company_id' => $companyId, 'tool_id' => $toolId]);

        return ['allowed' => true, 'state' => null, 'license_id' => null, 'product_id' => null, 'source' => 'fail_open'];
    }

    public static function forget(int $toolId, int $companyId): void
    {
        Cache::forget(self::cacheKey($companyId, $toolId));
    }

    /** @return array{allowed: bool, state: ?string, license_id: mixed, product_id: mixed, split_rev: ?string, split_revs: list<string>|null}|null 拿不到可信结果返回 null */
    private static function fetch(int $toolId, int $companyId): ?array
    {
        try {
            $res = Http::withHeaders([
                'X-Market-Internal-Token' => MarketConfig::outboundToken(),
                'X-Service-Name' => 'ai-service',
                'X-Company-Id' => (string) $companyId,
            ])->acceptJson()->connectTimeout(2)->timeout(3)
                ->get(MarketConfig::marketUrl().'/api/v1/internal/market/tool-license', [
                    'company_id' => $companyId,
                    'tool_id' => $toolId,
                ]);
            $body = $res->json();
            if (! $res->successful() || ! is_array($body) || ($body['code'] ?? null) !== 'OK' || ! is_array($body['data'] ?? null)
                || ! array_key_exists('allowed', $body['data'])) {
                Log::warning('market.tool_license.bad_response', ['company_id' => $companyId, 'tool_id' => $toolId, 'status' => $res->status()]);

                return null;
            }
            $d = $body['data'];

            return [
                'allowed' => $d['allowed'] === true,
                'state' => isset($d['state']) && is_string($d['state']) ? $d['state'] : null,
                'license_id' => $d['license_id'] ?? null,
                'product_id' => $d['product_id'] ?? null,
                ModuleWire::SPLIT_REV => ModuleWire::splitRev($d),
                ModuleWire::SPLIT_REVS => ModuleWire::splitRevs($d),
            ];
        } catch (Throwable $e) {
            Log::warning('market.tool_license.unreachable', ['company_id' => $companyId, 'tool_id' => $toolId, 'error' => \App\Tools\Runtime\ErrorText::log($e)]);

            return null;
        }
    }

    private static function cacheKey(int $companyId, int $toolId): string
    {
        return "market:tool-license:v1:{$companyId}:{$toolId}";
    }

    private static function lastGoodKey(int $companyId, int $toolId): string
    {
        return "market:tool-license:last:v1:{$companyId}:{$toolId}";
    }
}
