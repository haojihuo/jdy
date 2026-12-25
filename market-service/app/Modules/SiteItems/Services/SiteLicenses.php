<?php

namespace App\Modules\SiteItems\Services;

use App\Modules\License\Services\Licenses;
use App\Modules\SiteItems\Support\SiteTypes;
use App\Support\Clock;
use Illuminate\Support\Facades\DB;

/**
 * 给 site-service 的授权查询（契约 29 J4：GET /internal/market/site-licenses?company_id=）。
 * 每个官网素材商品给该企业「最有利」的一条授权（能用的优先，其次最新），带上：
 *   valid（ACTIVE / GRACE = 能用于发布）、state、expires_at、site_key（site-service 里的主题键 / 区块类型键）、最新过审版本（客户可选择是否升级，不强制覆盖）。
 * 平台官方免费主题对有 f_website 的企业免费（J4）：不在这里发授权，official[] 里列出来，site-service 按 f_website 放行。
 */
final class SiteLicenses
{
    public function forCompany(int $companyId, ?string $productCode = null): array
    {
        $q = DB::table('lic_licenses as l')->join('mkt_products as p', 'p.id', '=', 'l.product_id')
            ->where('l.company_id', $companyId)->where('p.product_type', 'TEMPLATE')->whereIn('p.template_subtype', SiteTypes::SUBTYPES)
            ->orderByDesc('l.id')->limit(500);
        if ($productCode !== null) {
            $q->where('p.code', $productCode);
        }
        $rows = $q->get(['l.id', 'l.license_no', 'l.product_id', 'l.type', 'l.state', 'l.expires_at', 'l.grace_ends_at', 'l.update_until', 'l.created_at',
            'p.code', 'p.title', 'p.template_subtype', 'p.owner_partner_id', 'p.status as product_status', 'p.current_version_id']);
        $best = [];
        foreach ($rows as $r) {
            $valid = in_array($r->state, Licenses::RUNNABLE, true);
            $cur = $best[$r->product_id] ?? null;
            if ($cur === null || ($valid && ! $cur['valid'])) {
                $best[$r->product_id] = ['row' => $r, 'valid' => $valid];
            }
        }
        $items = [];
        foreach ($best as $pid => $b) {
            $r = $b['row'];
            $pkg = $this->latestPackage((int) $pid, $r->current_version_id ? (int) $r->current_version_id : null);
            $base = ['license_id' => (int) $r->id, 'license_no' => $r->license_no, 'product_id' => (int) $pid, 'product_code' => $r->code, 'title' => $r->title,
                'subtype' => $r->template_subtype, 'kind' => SiteTypes::kindOf((string) $r->template_subtype), 'owner' => SiteTypes::owner((int) $r->owner_partner_id),
                'site_key' => $pkg['site_key'] ?? null, 'section_type' => $pkg['section_type'] ?? null, 'builtin' => (bool) ($pkg['builtin'] ?? false),
                // Q5（site-service SiteMarket\Market\MarketClient）读 item_key / version / state∈ACTIVE|EXPIRED|REVOKED|SUSPENDED：能用（ACTIVE / GRACE）统一报 ACTIVE，原状态见 license_state
                'item_key' => $pkg['site_key'] ?? null, 'version' => $pkg['version']['version'] ?? null, 'license_state' => $r->state,
                'type' => $r->type, 'state' => $b['valid'] ? 'ACTIVE' : $r->state, 'valid' => $b['valid'], 'expires_at' => $r->expires_at, 'grace_ends_at' => $r->grace_ends_at,
                'update_until' => $r->update_until, 'product_status' => $r->product_status, 'latest_version' => $pkg['version'] ?? null, 'latest' => true];
            $items[] = $base;
            // Q2 每个版本一个键（pk<pid>_<key>_<n>，互不覆盖）：站点里可能还用着旧版本的键，同一授权对该商品所有过审版本的键都有效，每个键一行（Q5 按键匹配）
            foreach ($this->releasedKeys((int) $pid, (string) $r->created_at) as $k => $ver) {
                if ($k !== $base['item_key']) {
                    $items[] = ['item_key' => $k, 'version' => $ver, 'latest' => false] + $base;
                }
            }
        }

        return ['company_id' => $companyId, 'items' => array_values($items), 'official' => $this->official(), 'checked_at' => Clock::ts()];
    }

    /** 平台官方（publisher = 平台）且免费的主题 / 区块：有 f_website 即可用，不需要授权 */
    public function official(): array
    {
        $out = [];
        $rows = DB::table('mkt_products as p')->join('mks_site_packages as s', 's.version_id', '=', 'p.current_version_id')
            ->where('p.owner_partner_id', 0)->where('p.product_type', 'TEMPLATE')->whereIn('p.template_subtype', SiteTypes::SUBTYPES)->whereIn('p.status', ['ON_SALE', 'PAUSED'])
            ->whereNotExists(fn ($q) => $q->from('mkt_skus as k')->whereColumn('k.product_id', 'p.id')->where('k.status', 'ACTIVE')->where('k.list_price_cents', '>', 0)->whereNull('k.private_company_id'))
            ->get(['p.id', 'p.code', 'p.title', 'p.template_subtype', 's.site_key', 's.section_type', 's.builtin']);
        foreach ($rows as $r) {
            $out[] = ['product_id' => (int) $r->id, 'product_code' => $r->code, 'title' => $r->title, 'subtype' => $r->template_subtype, 'kind' => SiteTypes::kindOf((string) $r->template_subtype),
                'site_key' => $r->site_key, 'item_key' => $r->site_key, 'owner' => 'platform', 'section_type' => $r->section_type, 'builtin' => $r->builtin === '1', 'free_with_feature' => 'f_website'];
        }

        return $out;
    }

    /**
     * 召回的版本：授权早于召回的继续有效（站点可能已经在用，要能照常发布、取包），召回之后才拿到授权的没有。
     *
     * @return array<string, string> 站点键 → 版本号
     */
    private function releasedKeys(int $productId, string $licensedAt): array
    {
        return DB::table('mks_site_packages as s')->join('mkt_product_versions as v', 'v.id', '=', 's.version_id')->where('s.product_id', $productId)
            ->where(fn ($q) => $q->whereIn('v.review_status', ['RELEASED', 'SUPERSEDED'])
                ->orWhere(fn ($w) => $w->where('v.review_status', 'YANKED')->where('v.yanked_at', '>=', $licensedAt)))
            ->orderByDesc('v.version_no')->pluck('v.version', 's.site_key')->all();
    }

    private function latestPackage(int $productId, ?int $currentVersionId): array
    {
        $q = DB::table('mks_site_packages as s')->join('mkt_product_versions as v', 'v.id', '=', 's.version_id')->where('s.product_id', $productId)
            ->whereIn('v.review_status', ['RELEASED', 'SUPERSEDED']);
        $row = $currentVersionId ? (clone $q)->where('s.version_id', $currentVersionId)->first(['s.*', 'v.version as v_version', 'v.id as v_id'])
            : null;
        $row ??= $q->orderByDesc('v.version_no')->first(['s.*', 'v.version as v_version', 'v.id as v_id']);
        if ($row === null) {
            return [];
        }

        return ['site_key' => $row->site_key, 'section_type' => $row->section_type, 'builtin' => $row->builtin === '1',
            'version' => ['version_id' => (int) $row->v_id, 'version' => $row->v_version, 'sha256' => $row->sha256, 'bytes' => (int) $row->bytes]];
    }
}
