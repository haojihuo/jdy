<?php

namespace Tests\E2E\Concerns;

/**
 * ME 补的端到端用例共用的准备步骤（与 SelfOperatedChainTest / PartnerListingChainTest 同一写法，抽出来给新用例用）：
 *   selfProduct()     平台自营商品：建商品 + SKU → 打包 → 提审 → 机审 + 试装 → 双人人审 → 签名 → 上架
 *   partnerOnboard()  伙伴 301 入驻（已有在册身份就复用）+ 白名单 + 类目
 *   partnerProduct()  伙伴建商品 + SKU → 打包 → 提审 → 人审 → 伙伴上架
 *   buyAndPay() / installNew()  买家下单付款 / 新建系统安装
 * 都经真实 market / installer / company / forms / workflow / print / partner。
 */
trait ReleaseHelpers
{
    /** 平台自营商品（APP_SYSTEM，源 = 平台企业 1 的「安全管理」系统）。返回 [商品 id, SKU id] */
    protected function selfProduct(string $code, string $title, array $sku, string $installMode = 'COPY'): array
    {
        $cat = $this->category('e2e-me-self', '自营（ME）');
        $p = $this->ok($this->adm('POST', 'products', ['product_type' => 'APP_SYSTEM', 'code' => $code, 'title' => $title, 'subtitle' => '端到端',
            'description' => '<p>ME 端到端</p>', 'media' => ['a.png', 'b.png', 'c.png'], 'back_category_id' => $cat, 'install_mode' => $installMode]), '建自营商品 '.$code);
        $pid = (int) $p['id'];
        $this->ok($this->adm('POST', "products/{$pid}/skus", $sku + ['install_mode' => $installMode]), '建 SKU '.$code);
        $this->releaseSelf($pid, (int) $this->seedInfo()['systems']['1']['app'], '1.0.0');

        return [$pid, (int) $this->val('market', 'SELECT id FROM mkt_skus WHERE product_id = ? ORDER BY id DESC LIMIT 1', [$pid])];
    }

    protected function category(string $code, string $name): int
    {
        $id = $this->val('market', "SELECT id FROM mkt_categories WHERE code = ?", [$code]);
        if ($id !== false && $id !== null) {
            return (int) $id;
        }

        return (int) $this->ok($this->adm('POST', 'categories', ['kind' => 'BACK', 'code' => $code, 'name' => $name]), '建类目 '.$code)['id'];
    }

    protected function releaseSelf(int $pid, int $sys, string $version): int
    {
        $b = $this->ok($this->adm('POST', "listing/products/{$pid}/build", ['version' => $version, 'system_id' => $sys,
            'roles' => [['key' => 'role:director', 'name' => '安全总监', 'members' => [2]], ['key' => 'role:safety', 'name' => '安全员', 'members' => [3]]]]), '打包 '.$version);
        $this->pump();
        $vid = (int) $this->val('market', 'SELECT id FROM mkt_product_versions WHERE product_id = ? AND version = ?', [$pid, $version]);
        $build = $this->one('market', 'SELECT status, error FROM mkl_builds WHERE version_id = ?', [$vid]);
        $this->assertSame('DONE', $build['status'] ?? null, '打包 '.$version.'：'.json_encode([$build, $b], JSON_UNESCAPED_UNICODE));
        $this->ok($this->adm('POST', "listing/products/{$pid}/submit", ['version_id' => $vid]), '提审 '.$version);
        $this->pump();
        $rv = $this->one('market', 'SELECT id, status, reason FROM mkl_reviews WHERE version_id = ? ORDER BY id DESC LIMIT 1', [$vid]);
        $this->assertSame('MANUAL', $rv['status'] ?? null, '机审 + 试装后等人审：'.json_encode($rv, JSON_UNESCAPED_UNICODE));
        $this->adm('POST', 'reviews/'.$rv['id'].'/approve', ['note' => 'e2e'], 900);
        $this->ok($this->adm('POST', 'reviews/'.$rv['id'].'/approve', ['note' => 'e2e'], 901), '第二人审核通过');
        $this->pump();
        $this->assertSame('RELEASED', $this->val('market', 'SELECT review_status FROM mkt_product_versions WHERE id = ?', [$vid]));
        if ($this->val('market', 'SELECT status FROM mkt_products WHERE id = ?', [$pid]) !== 'ON_SALE') {
            $this->ok($this->adm('POST', "products/{$pid}/status", ['to' => 'ON_SALE', 'reason' => 'e2e 上架']), '上架');
        }

        return $vid;
    }

    /** 伙伴 301 入驻（认证档，可提审），白名单 + 类目。返回 [主体 id, 类目 id] */
    protected function partnerOnboard(int $company, string $catCode): array
    {
        $sid = (int) $this->tinker('partner', '$l = app(App\Modules\Core\Services\PartnerLifecycle::class);
            Illuminate\Support\Facades\DB::table("pt_plans")->where("code", "SW_CERT")->update(["threshold_by_subject" => json_encode(["ENTERPRISE" => null])]);
            $sid = $l->ensureSubject('.$company.', null, "ENTERPRISE", "伙伴企业（E2E）");
            $live = Illuminate\Support\Facades\DB::table("pt_memberships")->where("subject_id", $sid)->where("status", "ACTIVE")->exists();
            if (! $live) { $mid = $l->createApplication($sid, "SW_SP", "SW_CERT", ["operator_id" => 10, "invited" => true]); $l->activate($mid, ["payment_waived" => true, "operator_id" => 900]); }
            echo $sid;');
        $this->assertGreaterThan(0, $sid);
        $this->adm('POST', 'listing/whitelist', ['subject_id' => $sid, 'note' => 'e2e']);
        $cat = $this->category($catCode, '伙伴类目（ME）');
        $have = array_map('intval', (array) ($this->ok($this->adm('GET', 'listing/categories/'.$sid), '伙伴已开类目')['category_ids'] ?? []));
        $this->ok($this->http('PUT', self::env('E2E_MARKET_URL').'/api/v1/market/admin/listing/categories/'.$sid, ['category_ids' => array_values(array_unique([...$have, $cat]))],
            $this->gwHeaders(1, 900, 'super_admin', true)), '给伙伴开类目');
        $this->tinker('market', 'Illuminate\Support\Facades\Cache::flush();'); // market 缓存伙伴上下文 60 秒：前一个用例刚用过这个伙伴时，新开的类目看不到

        return [$sid, $cat];
    }

    /** 伙伴商品（APP_SYSTEM，源 = 伙伴企业的「安全管理」系统）打包 → 提审 → 人审 → 上架。返回 [商品 id, SKU id] */
    protected function partnerProduct(int $company, int $op, int $cat, string $title, array $sku): array
    {
        $p = $this->ok($this->mkt('POST', 'partner/products', ['product_type' => 'APP_SYSTEM', 'title' => $title, 'subtitle' => '伙伴作品', 'description' => '<p>ME 端到端</p>',
            'back_category_id' => $cat, 'media' => ['a.png', 'b.png', 'c.png']], $company, $op), '伙伴建商品');
        $pid = (int) $p['id'];
        $this->ok($this->mkt('POST', "partner/products/{$pid}/skus", $sku, $company, $op), '伙伴建 SKU'); // 返回的是商品详情，SKU id 从库里取
        $sys = (int) $this->seedInfo()['systems'][(string) $company]['app'];
        $b = $this->mkt('POST', "partner/products/{$pid}/build", ['version' => '1.0.0', 'system_ids' => [$sys],
            'roles' => [['key' => 'role:director', 'name' => '安全总监', 'members' => [2]], ['key' => 'role:safety', 'name' => '安全员', 'members' => [3]]]], $company, $op);
        $this->assertSame(200, $b[0], '伙伴打包：'.json_encode($b[1], JSON_UNESCAPED_UNICODE));
        $this->pump();
        $vid = (int) $this->val('market', 'SELECT id FROM mkt_product_versions WHERE product_id = ? AND version = ?', [$pid, '1.0.0']);
        $this->assertSame('DONE', $this->val('market', 'SELECT status FROM mkl_builds WHERE version_id = ?', [$vid]), '伙伴打包完成');
        $this->ok($this->mkt('POST', "partner/products/{$pid}/submit", ['version_id' => $vid], $company, $op), '伙伴提审');
        $this->pump();
        $rv = $this->one('market', 'SELECT id, status, reason FROM mkl_reviews WHERE version_id = ? ORDER BY id DESC LIMIT 1', [$vid]);
        $this->assertSame('MANUAL', $rv['status'] ?? null, '伙伴作品等人审：'.json_encode($rv, JSON_UNESCAPED_UNICODE));
        $ap = $this->adm('POST', 'reviews/'.$rv['id'].'/approve', ['note' => 'e2e'], 900);
        if ($ap[0] === 409) {
            $ap = $this->adm('POST', 'reviews/'.$rv['id'].'/approve', ['note' => 'e2e'], 901);
        }
        $this->assertSame(200, $ap[0], json_encode($ap[1], JSON_UNESCAPED_UNICODE));
        $this->pump();
        $this->ok($this->mkt('POST', "partner/products/{$pid}/publish", [], $company, $op), '伙伴上架');

        return [$pid, (int) $this->val('market', 'SELECT id FROM mkt_skus WHERE product_id = ? ORDER BY id DESC LIMIT 1', [$pid])];
    }

    /** 买家下单 + 余额付款 + billing 回调 → 授权。返回 [market 单号, billing 单号] */
    protected function buyAndPay(int $company, array $items, int $user = 10): array
    {
        $this->fund($company, 1000000);
        $o = $this->order($company, $items);
        $mno = (string) $o['order_no'];
        $bno = (string) $this->val('market', 'SELECT billing_order_no FROM mkt_orders WHERE order_no = ?', [$mno]);
        $this->assertNotSame('', $bno);
        $this->payInBilling($company, $bno);
        $this->artisan('billing', 'billing:market-outbox');

        return [$mno, $bno];
    }

    /** 新建系统方式安装最新授权（角色绑定照自营链），等安装成功 */
    protected function installNew(int $company, int $op, int $pid): void
    {
        $lid = (int) $this->val('market', 'SELECT id FROM lic_licenses WHERE company_id = ? AND product_id = ? ORDER BY id DESC LIMIT 1', [$company, $pid]);
        $this->assertGreaterThan(0, $lid, '付款后有授权');
        $inst = $this->ok($this->mkt('POST', "licenses/{$lid}/install", ['target' => ['kind' => 'new_system'],
            'bindings' => ['role:director' => [['id' => 7, 'name' => '王五']], 'role:safety' => [['id' => 8, 'name' => '赵六']]]], $company, $op), '发起安装');
        $this->pump();
        $t = $this->ok($this->mkt('GET', 'tasks/'.$inst['task_id'], null, $company), '安装进度');
        $this->assertSame('SUCCEEDED', strtoupper((string) $t['status']), json_encode($t, JSON_UNESCAPED_UNICODE));
        $this->artisan('market', 'market:outbox');
    }
}
