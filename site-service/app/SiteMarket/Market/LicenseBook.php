<?php

namespace App\SiteMarket\Market;

use App\SiteMarket\Catalog\Ownership;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * 企业的主题 / 区块授权（J4）。来源 = market License（MarketClient::siteLicenses），镜像进 site_market_items：
 *   - market 回来了：以它为准（没出现在回包里的旧授权 → NONE，即撤销立即生效）；
 *   - market 问不到：用库里上次的快照（到期时间照样算）；快照也没有 → 无授权（fail-closed）。
 * 平台官方免费主题 / 区块不需要授权（有 f_website 即可，闸门在 S1 的 site.feature）。
 */
class LicenseBook
{
    /** @var array<int, array<string, array<string, mixed>>> 本请求内的结果 */
    private array $memo = [];

    private int $memoRequest = 0;

    public function __construct(private MarketClient $client, private Ownership $ownership) {}

    /**
     * 某企业的全部授权：kind:key → 快照行。
     *
     * @return array<string, array<string, mixed>>
     */
    public function all(int $companyId, bool $fresh = false): array
    {
        if ($companyId <= 0) {
            return [];
        }
        // 控制器实例会被路由缓存复用（常驻进程 / 测试里多次请求）：换了请求就清掉本请求内的结果
        $rid = spl_object_id(request());
        if ($rid !== $this->memoRequest) {
            $this->memo = [];
            $this->memoRequest = $rid;
        }
        if (! $fresh && isset($this->memo[$companyId])) {
            return $this->memo[$companyId];
        }
        $ttl = (int) config('site_market.license_cache_seconds', 60);
        $cacheKey = "site_market:lic:{$companyId}";
        $live = (! $fresh && $ttl > 0) ? Cache::get($cacheKey) : null;
        if (! is_array($live)) {
            $live = $this->client->siteLicenses($companyId);
            if ($live !== null) {
                $this->mirror($companyId, $live);
                if ($ttl > 0) {
                    Cache::put($cacheKey, $live, $ttl);
                }
            }
        }

        $out = [];
        foreach (DB::table('site_market_items')->where('company_id', $companyId)->orderBy('id')->get() as $row) {
            $out[$row->kind.':'.$row->item_key] = (array) $row;
        }

        return $this->memo[$companyId] = $out;
    }

    public function forget(int $companyId): void
    {
        unset($this->memo[$companyId]);
        Cache::forget("site_market:lic:{$companyId}");
    }

    /**
     * 能不能用（应用 / 发布）。
     *
     * @return array{ok: bool, need: bool, state: string, expires_at: ?string, product_code: ?string, license_id: ?int}
     */
    public function check(int $companyId, string $kind, string $key, bool $fresh = false): array
    {
        $need = $this->ownership->requiresLicense($kind, $key);
        $all = $this->all($companyId, $fresh);
        $row = $all[$kind.':'.$key] ?? null;
        if ($row === null && $need) {
            // Q2 兜底：键没在授权里 → 查这个已安装键属于哪个市场商品，用本企业该商品的授权（取最有利的一条）
            $pid = app(KitKeyMap::class)->marketProductId($key);
            if ($pid !== null) {
                foreach ($all as $r) {
                    if ((string) $r['kind'] === $kind && (int) ($r['product_id'] ?? 0) === $pid
                        && ($row === null || self::effectiveState($r) === 'ACTIVE')) {
                        $row = $r;
                    }
                }
            }
        }
        $state = self::effectiveState($row);
        $code = $row['product_code'] ?? null;

        return [
            'ok' => ! $need || $state === 'ACTIVE',
            'need' => $need,
            'state' => $need ? $state : 'FREE',
            'expires_at' => isset($row['license_expires_at']) ? (string) $row['license_expires_at'] : null,
            'product_code' => is_string($code) ? $code : $this->ownership->productCode($kind, $key),
            'license_id' => isset($row['license_id']) ? (int) $row['license_id'] : null,
        ];
    }

    /** 快照行 → ACTIVE / EXPIRED / REVOKED / SUSPENDED / NONE（ACTIVE 但过了到期时间 + 宽限 → EXPIRED） */
    public static function effectiveState(?array $row): string
    {
        if ($row === null) {
            return 'NONE';
        }
        $state = strtoupper((string) ($row['license_state'] ?? 'NONE'));
        if ($state !== 'ACTIVE') {
            return in_array($state, ['EXPIRED', 'REVOKED', 'SUSPENDED'], true) ? $state : 'NONE';
        }
        $exp = $row['license_expires_at'] ?? null;
        if ($exp !== null && $exp !== '') {
            $until = Carbon::parse((string) $exp)->addHours((int) config('site_market.grace_hours', 0));
            if ($until->isPast()) {
                return 'EXPIRED';
            }
        }

        return 'ACTIVE';
    }

    /** @param  list<array<string, mixed>>  $licenses */
    private function mirror(int $companyId, array $licenses): void
    {
        $now = now();
        $seen = [];
        // 同一个键有多条授权（续费 / 升级）：ACTIVE 优先，其次到期晚的
        $best = [];
        foreach ($licenses as $l) {
            $k = $l['kind'].':'.$l['key'];
            $cur = $best[$k] ?? null;
            if ($cur === null || self::better($l, $cur)) {
                $best[$k] = $l;
            }
        }
        DB::transaction(function () use ($companyId, $best, $now, &$seen): void {
            foreach ($best as $k => $l) {
                $seen[] = $k;
                $vals = [
                    'product_code' => $l['product_code'],
                    'product_id' => $l['product_id'],
                    'license_id' => $l['license_id'],
                    'owner' => $l['owner'],
                    'title' => $l['title'],
                    'version' => $l['version'],
                    'license_state' => $l['state'],
                    'license_expires_at' => $l['expires_at'] !== null ? Carbon::parse($l['expires_at']) : null,
                    'checked_at' => $now,
                    'updated_at' => $now,
                ];
                $q = DB::table('site_market_items')->where('company_id', $companyId)->where('kind', $l['kind'])->where('item_key', $l['key']);
                if ($q->exists()) {
                    $q->update($vals);
                } else {
                    DB::table('site_market_items')->insert($vals + [
                        'company_id' => $companyId, 'kind' => $l['kind'], 'item_key' => $l['key'], 'created_at' => $now,
                    ]);
                }
            }
            // 回包里没有了 → 撤销（只动曾经有授权的行；纯「放进编辑器」的免费行不受影响）
            DB::table('site_market_items')->where('company_id', $companyId)->where('license_state', '!=', 'NONE')->get(['id', 'kind', 'item_key'])
                ->each(function ($row) use ($seen, $now): void {
                    if (! in_array($row->kind.':'.$row->item_key, $seen, true)) {
                        DB::table('site_market_items')->where('id', $row->id)->update(['license_state' => 'NONE', 'checked_at' => $now, 'updated_at' => $now]);
                    }
                });
        });
    }

    private static function better(array $a, array $b): bool
    {
        if (($a['state'] === 'ACTIVE') !== ($b['state'] === 'ACTIVE')) {
            return $a['state'] === 'ACTIVE';
        }
        if ($a['expires_at'] === null) {
            return $b['expires_at'] !== null;
        }

        return $b['expires_at'] !== null && strcmp((string) $a['expires_at'], (string) $b['expires_at']) > 0;
    }
}
