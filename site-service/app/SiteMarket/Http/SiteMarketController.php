<?php

namespace App\SiteMarket\Http;

use App\Site\Support\SiteActor;
use App\Site\Support\SiteAudit;
use App\Site\Support\SiteException;
use App\SiteMarket\Catalog\ItemCatalog;
use App\SiteMarket\Catalog\Ownership;
use App\SiteMarket\Guard\UsageCheck;
use App\SiteMarket\Market\ItemKey;
use App\SiteMarket\Market\LicenseBook;
use App\SiteMarket\Support\SiteCore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Q5 企业端「主题与区块市场」接口（网关 /api/v1/website/market/* → site-service，S1 WebsiteBridge 原样转发）。
 * 企业号只取网关给的 X-Company-Id（site.gateway 放进 attributes），不收任何请求体里的企业 / 授权字段。
 */
class SiteMarketController
{
    public function __construct(
        private ItemCatalog $catalog,
        private LicenseBook $licenses,
        private Ownership $ownership,
        private UsageCheck $usage,
        private SiteCore $core,
    ) {}

    /** GET catalog?kind=theme|section&q=&price=free|paid|owned&owner=official|partner&industry=&category= */
    public function catalog(Request $request): JsonResponse
    {
        $cid = $this->companyId($request);
        $f = [
            'kind' => $request->query('kind') === 'section' ? 'section' : 'theme',
            'q' => mb_substr(trim((string) $request->query('q', '')), 0, 40),
            'price' => in_array($request->query('price'), ['free', 'paid', 'owned'], true) ? (string) $request->query('price') : '',
            'owner' => in_array($request->query('owner'), ['official', 'partner'], true) ? (string) $request->query('owner') : '',
            'industry' => mb_substr((string) $request->query('industry', ''), 0, 40),
            'category' => mb_substr((string) $request->query('category', ''), 0, 40),
        ];
        $site = $this->core->siteOf($cid);
        $theme = null;
        $used = [];
        if ($site !== null) {
            $cfg = $this->core->draftConfig($site);
            $theme = is_string($cfg['theme'] ?? null) ? $cfg['theme'] : null;
            $used = SiteCore::usedSectionTypes($cfg);
        }
        $res = $this->catalog->browse($cid, $f, $theme, $used);

        return self::ok($res + [
            'site' => $site !== null ? ['id' => (int) $site->id, 'theme' => $theme] : null,
            'partner_items_enabled' => (bool) config('site_market.enabled', true),
        ]);
    }

    /** GET mine：已领取 / 购买的（含过期的） */
    public function mine(Request $request): JsonResponse
    {
        return self::ok(['items' => $this->catalog->mine($this->companyId($request))]);
    }

    /** POST refresh：立即向市场重新拉一次授权（买完回来点「刷新」） */
    public function refresh(Request $request): JsonResponse
    {
        $cid = $this->companyId($request);
        $this->licenses->forget($cid);
        $this->licenses->all($cid, true);

        return self::ok(['items' => $this->catalog->mine($cid)]);
    }

    /** GET status：当前草稿里用到的主题 / 区块的授权问题（编辑器标「授权已过期」、市场页顶部提示） */
    public function status(Request $request): JsonResponse
    {
        $cid = $this->companyId($request);
        $site = $this->core->siteOf($cid);
        if ($site === null) {
            return self::ok(['site' => null, 'problems' => [], 'blocking' => false]);
        }
        $problems = $this->usage->problems($cid, $this->core->draftConfig($site));

        return self::ok(['site' => ['id' => (int) $site->id], 'problems' => $problems, 'blocking' => $problems !== []]);
    }

    /** GET editor-sections：放进编辑器「添加区块」列表的服务商 / 收费区块（S3 的添加区块对话框合并这份；带授权状态） */
    public function editorSections(Request $request): JsonResponse
    {
        $cid = $this->companyId($request);
        $out = [];
        $defs = $this->ownership->sections();
        foreach (DB::table('site_market_items')->where('company_id', $cid)->where('kind', 'section')->where('in_editor', true)->orderBy('id')->get() as $row) {
            $key = (string) $row->item_key;
            $c = $this->licenses->check($cid, 'section', $key);
            $d = $defs[$key] ?? null;
            $out[] = [
                'type' => $key,
                'title' => (string) ($d['title'] ?? ($row->title ?: $key)),
                'description' => (string) ($d['description'] ?? ''),
                'owner' => (string) $row->owner,
                'available' => $d !== null,
                'license' => ['need' => $c['need'], 'state' => $c['state'], 'expires_at' => $c['expires_at']],
                'usable' => $c['ok'] && $d !== null,
                'message' => $c['ok'] ? ($d === null ? '素材还没同步到渲染器，暂时不能添加' : '') : UsageCheck::stateText($c['state']),
            ];
        }

        return self::ok(['items' => $out]);
    }

    /**
     * POST try-on {kind, key, page?}：「试穿」——拿当前草稿 + 候选主题 / 区块拼一份临时配置返回，前端交给企业端
     * POST /website/preview {page, config} 出预览（不落库、不要求授权：先看再买）。
     */
    public function tryOn(Request $request): JsonResponse
    {
        [$kind, $key] = $this->item($request);
        $site = $this->core->siteOf($this->companyId($request));
        if ($site === null) {
            throw SiteException::notFound('还没有开通官网，开通后才能在自己的站点上试穿');
        }
        $meta = $this->ownership->meta($kind, $key);
        if (! $meta['known'] || $meta['status'] !== 'listed') {
            throw new SiteException(409, 'SITE_MARKET_NOT_PREVIEWABLE', '这个素材还没同步到渲染器，暂时只能看截图');
        }
        if (! (bool) config('site_market.enabled', true) && $meta['owner'] !== 'platform') {
            throw SiteException::forbidden('SITE_MARKET_DISABLED', '主题与区块市场暂未开放服务商素材');
        }
        $cfg = $this->core->draftConfig($site);
        $page = $this->pageKey($cfg, (string) $request->input('page', 'home'));
        if ($kind === 'theme') {
            $cfg = array_merge($cfg, $this->themePatch($cfg, $key));
        } else {
            $def = $this->ownership->sections()[$key];
            $variant = (string) $request->input('variant', '');
            $variants = array_map('strval', (array) ($def['variants'] ?? []));
            if (! in_array($variant, $variants, true)) {
                $variant = $variants[0] ?? '';
            }
            $props = is_array($def['fixture'] ?? null) ? $def['fixture'] : [];
            unset($props['items']);
            $instance = ['id' => 'mk-tryon', 'type' => $key, 'variant' => $variant, 'visible' => true, 'props' => $props];
            $cfg['pages'] = $this->insertSection((array) ($cfg['pages'] ?? []), $page, $instance);
        }

        return self::ok(['page' => $page, 'config' => $cfg, 'anchor' => $kind === 'section' ? 'sec-mk-tryon' : null]);
    }

    /**
     * POST apply {kind, key, revision?}（另过 site.feature）：
     *   主题 → 校验授权 → 调 S1 换主题（S1 没有可调方法时回 client_patch，前端用 PATCH /website/site/settings 落库）；
     *   区块 → 校验授权 → 放进编辑器「添加区块」列表。
     */
    public function apply(Request $request): JsonResponse
    {
        [$kind, $key] = $this->item($request);
        $cid = $this->companyId($request);
        $actor = SiteActor::fromRequest($request);
        $meta = $this->ownership->meta($kind, $key);
        if (! $meta['known'] || $meta['status'] !== 'listed') {
            throw new SiteException(409, 'SITE_MARKET_NOT_INSTALLABLE', '这个素材还没同步到渲染器或已下架，暂时不能应用');
        }
        if (! (bool) config('site_market.enabled', true) && $meta['owner'] !== 'platform') {
            throw SiteException::forbidden('SITE_MARKET_DISABLED', '主题与区块市场暂未开放服务商素材');
        }
        $c = $this->licenses->check($cid, $kind, $key, true);
        if (! $c['ok']) {
            throw new SiteException(403, 'SITE_MARKET_LICENSE_REQUIRED', ($kind === 'theme' ? '这个主题' : '这个区块').UsageCheck::stateText($c['state']).'，请先在应用市场购买或领取', [
                'product_code' => $c['product_code'], 'state' => $c['state'],
            ]);
        }

        $site = $this->core->siteOf($cid);
        $result = ['kind' => $kind, 'key' => $key, 'applied' => false, 'client_patch' => null, 'revision' => null];
        if ($kind === 'theme') {
            if ($site === null) {
                throw SiteException::notFound('还没有开通官网，开通时可以直接选这个主题');
            }
            $rev = $request->filled('revision') ? (int) $request->input('revision') : null;
            $patch = $this->themePatch($this->core->draftConfig($site), $key);
            $out = $this->core->applySettings($site, $patch, $actor, $rev);
            if ($out === null) {
                $result['client_patch'] = ['theme' => $key];
            } else {
                $result['applied'] = true;
                $result['revision'] = isset($out['revision']) ? (int) $out['revision'] : null;
            }
        }
        $this->upsert($cid, $kind, $key, $meta['owner'], $actor, $kind === 'section');
        if ($kind === 'section') {
            $result['applied'] = true;
        }
        SiteAudit::record($actor, 'market.apply', $site, ['kind' => $kind, 'key' => $key, 'owner' => $meta['owner'], 'license_id' => $c['license_id']]);

        return self::ok($result);
    }

    /** DELETE editor-sections/{key}：从「添加区块」列表移除（已放进页面的区块不动） */
    public function removeEditorSection(Request $request, string $key): JsonResponse
    {
        if (! ItemKey::valid('section', $key)) {
            throw new SiteException(422, 'SITE_INVALID', '区块类型不对');
        }
        $cid = $this->companyId($request);
        DB::table('site_market_items')->where('company_id', $cid)->where('kind', 'section')->where('item_key', $key)
            ->update(['in_editor' => false, 'updated_at' => now()]);
        SiteAudit::record(SiteActor::fromRequest($request), 'market.editor_remove', $this->core->siteOf($cid), ['kind' => 'section', 'key' => $key]);

        return self::ok(['key' => $key, 'in_editor' => false]);
    }

    // ------------------------------------------------------------------------------------------------

    /** 换主题的设置补丁：theme；字体不在新主题可选范围里时 brand 去掉 font（校验器会拒），用新主题默认 */
    private function themePatch(array $cfg, string $key): array
    {
        $patch = ['theme' => $key];
        $brand = is_array($cfg['brand'] ?? null) ? $cfg['brand'] : null;
        $font = $brand['font'] ?? null;
        $enum = (array) ($this->ownership->themes()[$key]['customizable']['font']['enum'] ?? []);
        if ($brand !== null && is_string($font) && $enum !== [] && ! in_array($font, $enum, true)) {
            unset($brand['font']);
            $patch['brand'] = $brand;
        }

        return $patch;
    }

    private function companyId(Request $request): int
    {
        $cid = (int) $request->attributes->get('company_id', 0);
        if ($cid <= 0) {
            throw new SiteException(401, 'MISSING_AUTH_CONTEXT', '缺少企业和用户信息');
        }

        return $cid;
    }

    /** @return array{0: string, 1: string} */
    private function item(Request $request): array
    {
        $kind = (string) $request->input('kind', '');
        $key = (string) $request->input('key', '');
        if (! in_array($kind, ItemKey::KINDS, true) || ! ItemKey::valid($kind, $key)) {
            throw SiteException::invalid([['path' => 'key', 'code' => 'invalid', 'message' => '主题 / 区块标识不对']]);
        }

        return [$kind, $key];
    }

    private function pageKey(array $cfg, string $want): string
    {
        $keys = [];
        foreach ((array) ($cfg['pages'] ?? []) as $k => $p) {
            $keys[] = is_array($p) && isset($p['key']) ? (string) $p['key'] : (string) $k;
        }

        return in_array($want, $keys, true) ? $want : ($keys[0] ?? 'home');
    }

    /** 试穿区块放在该页第一个区块之后（一般是横幅下面） */
    private function insertSection(array $pages, string $pageKey, array $instance): array
    {
        $assoc = ! array_is_list($pages);
        foreach ($pages as $k => $p) {
            $key = is_array($p) && isset($p['key']) ? (string) $p['key'] : (string) $k;
            if ($key !== $pageKey || ! is_array($p)) {
                continue;
            }
            $secs = array_values(array_filter((array) ($p['sections'] ?? []), static fn ($s) => ! (is_array($s) && ($s['id'] ?? null) === 'mk-tryon')));
            array_splice($secs, min(1, count($secs)), 0, [$instance]);
            $p['sections'] = array_slice($secs, 0, (int) config('site.max_sections_per_page', 40));
            $pages[$k] = $p;
        }

        return $assoc ? $pages : array_values($pages);
    }

    private function upsert(int $cid, string $kind, string $key, string $owner, SiteActor $actor, bool $inEditor): void
    {
        $now = now();
        $q = DB::table('site_market_items')->where('company_id', $cid)->where('kind', $kind)->where('item_key', $key);
        $vals = ['applied_at' => $now, 'applied_by' => $actor->userId ?: null, 'updated_at' => $now] + ($inEditor ? ['in_editor' => true] : []);
        if ($q->exists()) {
            $q->update($vals);
        } else {
            DB::table('site_market_items')->insert($vals + [
                'company_id' => $cid, 'kind' => $kind, 'item_key' => $key, 'owner' => $owner === 'unknown' ? 'platform' : $owner,
                'title' => '', 'version' => '', 'license_state' => 'NONE', 'in_editor' => $inEditor, 'created_at' => $now,
            ]);
        }
    }

    private static function ok(mixed $data): JsonResponse
    {
        return response()->json(['code' => 'OK', 'message' => 'ok', 'data' => $data], 200, [], JSON_UNESCAPED_UNICODE);
    }
}
