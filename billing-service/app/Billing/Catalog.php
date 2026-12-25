<?php

namespace App\Billing;

use App\Billing\Support\BillingException;
use Illuminate\Support\Facades\DB;

/**
 * 目录读取：计量项、版本、版本配额、价格、资源包。一次请求里缓存在对象上（单例，按请求生命周期）。
 * 平台在后台改了目录以后调 flush()。
 */
class Catalog
{
    /** @var array<string, object>|null */
    private ?array $meters = null;

    /** @var array<string, object>|null */
    private ?array $editions = null;

    /** @var array<string, array<string, int>> */
    private array $quotas = [];

    public function flush(): void
    {
        $this->meters = null;
        $this->editions = null;
        $this->quotas = [];
    }

    /** @return array<string, object> key => 行（含 FEATURE） */
    public function meters(): array
    {
        if ($this->meters === null) {
            $this->meters = [];
            foreach (DB::table('meters')->orderBy('sort')->orderBy('id')->get() as $row) {
                $this->meters[$row->key] = $row;
            }
        }

        return $this->meters;
    }

    public function meter(string $key): ?object
    {
        return $this->meters()[$key] ?? null;
    }

    public function meterOrFail(string $key): object
    {
        $m = $this->meter($key);
        if ($m === null) {
            throw BillingException::invalid('UNKNOWN_METER', '没有这个计量项：'.$key, ['meter' => $key]);
        }

        return $m;
    }

    /** @return array<string, object> */
    public function editions(): array
    {
        if ($this->editions === null) {
            $this->editions = [];
            foreach (DB::table('editions')->orderBy('sort')->orderBy('id')->get() as $row) {
                $this->editions[$row->code] = $row;
            }
        }

        return $this->editions;
    }

    public function edition(string $code): ?object
    {
        return $this->editions()[$code] ?? null;
    }

    public function editionOrFail(string $code): object
    {
        $e = $this->edition($code);
        if ($e === null) {
            throw BillingException::invalid('UNKNOWN_EDITION', '没有这个版本：'.$code, ['edition' => $code]);
        }

        return $e;
    }

    /**
     * 某版本某模板号的全部配额：meter_key => limit（-1 不限）。
     * 模板号对不上（理论上不会）时退回该版本最高的模板号，再没有就是空数组（全部按 0 处理，只会更严）。
     *
     * @return array<string, int>
     */
    public function quotas(string $editionCode, int $version): array
    {
        $k = $editionCode.'#'.$version;
        if (! isset($this->quotas[$k])) {
            $rows = DB::table('edition_quotas')->where('edition_code', $editionCode)->where('version', $version)->pluck('limit_value', 'meter_key')->all();
            if ($rows === []) {
                $max = (int) DB::table('edition_quotas')->where('edition_code', $editionCode)->max('version');
                if ($max > 0) {
                    $rows = DB::table('edition_quotas')->where('edition_code', $editionCode)->where('version', $max)->pluck('limit_value', 'meter_key')->all();
                }
            }
            $this->quotas[$k] = array_map('intval', $rows);
        }

        return $this->quotas[$k];
    }

    /** 版本当前模板的配额 */
    public function currentQuotas(string $editionCode): array
    {
        $e = $this->edition($editionCode);

        return $e === null ? [] : $this->quotas($editionCode, (int) $e->version);
    }

    public function sku(string $code): ?object
    {
        return DB::table('skus')->where('code', $code)->first();
    }

    public function skuFor(string $editionCode, string $cycle): ?object
    {
        return DB::table('skus')->where('edition_code', $editionCode)->where('cycle', $cycle)->where('status', 1)->first();
    }

    public function pack(string $code): ?object
    {
        return DB::table('packs')->where('code', $code)->first();
    }

    /**
     * 能满足「need」的最低一档对外售卖版本（额度不足时提示升级到哪一档）。
     */
    public function upgradeTarget(string $meterKey, int $need, int $currentRank): ?string
    {
        $meter = $this->meter($meterKey);
        foreach ($this->editions() as $e) {
            if (! $e->sellable || (int) $e->status !== 1 || (int) $e->rank <= $currentRank) {
                continue;
            }
            $limit = $this->currentQuotas($e->code)[$meterKey] ?? 0;
            if ($limit === -1) {
                return $e->code;
            }
            if ($meter !== null && $meter->reverse) {
                if ($need >= $limit) {
                    return $e->code;
                }
            } elseif ($meter !== null && $meter->type === 'FEATURE') {
                if ($limit >= 1) {
                    return $e->code;
                }
            } elseif ($limit >= $need) {
                return $e->code;
            }
        }

        return null;
    }

    /**
     * 这些量全都放得下的最低一档对外售卖版本（应用商店自检：差好几项时，只提某一项够用的档会让人白升一次）。
     *
     * @param  array<string, int>  $needs  计量项 / 功能键 => 总量；目录里没有的、没开拦截的不参与比较
     */
    public function fittingEdition(array $needs, int $currentRank): ?object
    {
        foreach ($this->editions() as $e) {
            if (! $e->sellable || (int) $e->status !== 1 || (int) $e->rank <= $currentRank) {
                continue;
            }
            $quotas = $this->currentQuotas($e->code);
            foreach ($needs as $key => $need) {
                $m = $this->meter((string) $key);
                $limit = $quotas[$key] ?? 0;
                if ($m === null || ! $m->enforce || $limit === -1) {
                    continue;
                }
                if ($m->reverse ? $need < $limit : $limit < $need) {
                    continue 2;
                }
            }

            return $e;
        }

        return null;
    }
}
