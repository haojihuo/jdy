<?php

namespace App\SiteMarket\Catalog;

use App\SiteMarket\Market\LicenseBook;
use Illuminate\Support\Facades\DB;

/**
 * 编辑器「添加区块」目录过滤（J4；打 site.catalog_filters 标签，S1 的 GET /website/catalog/sections 可以这样接：
 *   foreach (app()->tagged('site.catalog_filters') as $f) { $list = $f->filter($companyId, $list); }
 * S1 没接时，S3 的添加区块对话框可改读 GET /website/market/editor-sections 合并）：
 *   - 平台官方免费区块：原样；
 *   - 服务商 / 收费区块：只有本企业「放进编辑器」了的才留下，并带 market_license{state, usable}；授权失效的留着但 usable=false
 *     （已用在页面里的照样能看到，编辑器据此标「授权已过期」）。
 */
class EditorSectionFilter
{
    public function __construct(private Ownership $ownership, private LicenseBook $licenses) {}

    /**
     * @param  list<array<string, mixed>>  $sections  SectionRegistry::catalog() 的条目（含 type）
     * @return list<array<string, mixed>>
     */
    public function filter(int $companyId, array $sections): array
    {
        $enabled = [];
        if ($companyId > 0) {
            foreach (DB::table('site_market_items')->where('company_id', $companyId)->where('kind', 'section')->where('in_editor', true)->pluck('item_key') as $k) {
                $enabled[(string) $k] = true;
            }
        }
        $out = [];
        foreach ($sections as $s) {
            $type = is_array($s) ? (string) ($s['type'] ?? '') : '';
            if ($type === '') {
                continue;
            }
            if (! $this->ownership->requiresLicense('section', $type)) {
                $out[] = $s;

                continue;
            }
            if (! isset($enabled[$type])) {
                continue;
            }
            $c = $this->licenses->check($companyId, 'section', $type);
            $s['market_license'] = ['state' => $c['state'], 'expires_at' => $c['expires_at'], 'usable' => $c['ok']];
            $out[] = $s;
        }

        return $out;
    }
}
