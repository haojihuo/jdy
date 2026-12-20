<?php

namespace App\Modules\SiteItems\Services;

use App\Modules\Catalog\Services\ProductEditor;
use App\Modules\Catalog\Services\ProductStateMachine;
use App\Modules\SiteItems\Support\SiteTypes;
use App\Support\Clock;
use Illuminate\Support\Facades\DB;

/**
 * 平台官方主题 / 区块上架为 publisher = 平台的商品（契约 29 §1 Q1；数据 Data/official.json）。
 * 平台内置（S2 Blade）没有素材包：版本 package_kind = site_builtin、mks_site_packages.builtin = 1，状态经状态机走到 RELEASED / ON_SALE（自营内置，不过人审）。
 * 幂等：按商品编码；已存在的只补缺（版本 / 包行 / 规格），不改价格、不改状态（平台可能手动下架过）。
 */
final class OfficialSeed
{
    public function __construct(private readonly ProductEditor $editor, private readonly ProductStateMachine $sm) {}

    /** @return list<array{code: string, result: string}> */
    public function run(bool $dryRun = false, int $operatorId = 0): array
    {
        $data = json_decode((string) file_get_contents(__DIR__.'/../Data/official.json'), true);
        $platformCompany = (int) (((array) config('market.platform_company_ids', [1]))[0] ?? 1);
        $back = DB::table('mkt_categories')->where('code', SiteTypes::CAT_BACK_ITEM)->value('id');
        $out = [];
        foreach ((array) ($data['items'] ?? []) as $it) {
            $code = (string) $it['code'];
            $kind = $it['kind'] === 'section' ? 'section' : 'theme';
            $subtype = $kind === 'theme' ? SiteTypes::THEME : SiteTypes::SECTION;
            $exists = DB::table('mkt_products')->where('code', $code)->first();
            if ($dryRun) {
                $out[] = ['code' => $code, 'result' => $exists ? 'keep' : 'create'];

                continue;
            }
            $pid = $exists ? (int) $exists->id : $this->editor->createProduct([
                'code' => $code, 'product_type' => 'TEMPLATE', 'template_subtype' => $subtype, 'title' => (string) $it['title'], 'subtitle' => $it['subtitle'] ?? null,
                'description' => $it['description'] ?? null, 'back_category_id' => $back ?: null, 'source_type' => 'platform', 'media' => [],
                'category_ids' => array_values(array_filter([DB::table('mkt_categories')->where('code', $kind === 'theme' ? SiteTypes::CAT_FRONT_THEME : SiteTypes::CAT_FRONT_SECTION)->value('id')])),
                'meta' => ['site' => ['builtin_key' => (string) $it['key'], 'official' => true]],
            ], 0, $platformCompany, $operatorId);
            if (! DB::table('mkt_skus')->where('product_id', $pid)->exists()) {
                $paid = (int) ($it['price_cents'] ?? 0) > 0;
                $this->editor->saveSku($pid, ['name' => $paid ? '买断' : '免费', 'pricing_mode' => $paid ? 'ONE_TIME' : 'FREE', 'install_mode' => 'COPY',
                    'list_price_cents' => (int) ($it['price_cents'] ?? 0)]);
            }
            $vid = (int) DB::table('mkt_product_versions')->where('product_id', $pid)->where('package_kind', SiteTypes::PKG_BUILTIN)->orderByDesc('id')->value('id');
            if ($vid === 0) {
                $vid = $this->editor->createVersion($pid, ['version' => (string) ($it['version'] ?? '1.0.0'), 'package_kind' => SiteTypes::PKG_BUILTIN,
                    'manifest' => ['site' => ['kind' => $kind, 'key' => $it['key'], 'site_key' => $it['key'], 'builtin' => true]], 'changelog' => '平台内置']);
            }
            if (! DB::table('mks_site_packages')->where('version_id', $vid)->exists()) {
                DB::table('mks_site_packages')->insert(['product_id' => $pid, 'version_id' => $vid, 'owner_partner_id' => 0, 'kind' => $kind, 'item_key' => (string) $it['key'],
                    'site_key' => (string) $it['key'], 'section_type' => $kind === 'section' ? (string) $it['key'] : null, 'variants' => Clock::json($it['variants'] ?? []),
                    'themes' => Clock::json(['*']), 'screenshots' => Clock::json([]), 'builtin' => '1', 'check_status' => 'PASSED', 'checked_at' => now(),
                    'created_by' => $operatorId, 'created_at' => now(), 'updated_at' => now()]);
            }
            $v = DB::table('mkt_product_versions')->where('id', $vid)->value('review_status');
            if ($v !== 'RELEASED' && $v !== 'SUPERSEDED') {
                foreach (['MACHINE_REVIEW', 'SMOKE_INSTALL', 'MANUAL_REVIEW', 'APPROVED', 'RELEASED'] as $to) {
                    $this->sm->versionTransition($vid, $to, '平台内置官网素材', $operatorId ?: null);
                }
            }
            $status = DB::table('mkt_products')->where('id', $pid)->value('status');
            if ($status === 'DRAFT') {
                foreach (['IN_REVIEW', 'APPROVED', 'ON_SALE'] as $to) {
                    $this->sm->transition($pid, $to, '平台内置官网素材上架', $operatorId ?: null);
                }
            }
            $out[] = ['code' => $code, 'result' => $exists ? 'kept' : 'created'];
        }

        return $out;
    }
}
