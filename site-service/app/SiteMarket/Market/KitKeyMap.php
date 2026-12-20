<?php

namespace App\SiteMarket\Market;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Q2 已安装键 → 市场商品（同进程读 Q2 的 site_kit_versions，等价于 GET /api/v1/internal/site/kit/installed?keys=）。
 * 用途：Q1 授权里没有这个键（例如新版本刚装进渲染器、Q1 还没刷新）时，按商品兜底匹配本企业授权。
 * Q2 的表不存在（没部署 / 测试库）时一律返回 null，不影响原有按键匹配。
 */
class KitKeyMap
{
    private const KEY_RE = '/^pk\d{1,10}[_-][a-z][a-z0-9_-]{1,19}[_-]\d{1,6}$/';

    /** @var array<string, int|null> */
    private array $memo = [];

    public function marketProductId(string $installedKey): ?int
    {
        if (preg_match(self::KEY_RE, $installedKey) !== 1) {
            return null;
        }
        if (array_key_exists($installedKey, $this->memo)) {
            return $this->memo[$installedKey];
        }
        $id = null;
        try {
            if (Schema::hasTable('site_kit_versions')) {
                $v = DB::table('site_kit_versions')->where('installed_key', $installedKey)->value('market_product_id');
                $id = $v !== null && (int) $v > 0 ? (int) $v : null;
            }
        } catch (Throwable) {
            $id = null;
        }

        return $this->memo[$installedKey] = $id;
    }
}
