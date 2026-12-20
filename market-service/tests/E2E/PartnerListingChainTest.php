<?php

namespace Tests\E2E;

use Symfony\Component\Process\Process;

/**
 * 链路②（伙伴）：入驻（partner 真服务）→ 白名单 / 类目 → 伙伴建商品、打包（installer 真读伙伴企业 301 的租户库）→ 提审 → 机审
 *   → 试装失败（**故障注入**：试装前停掉 workflow-service，审批流写不进沙箱 → 安装失败 → 打回 QUALITY）→ 恢复 workflow → 伙伴重提 → 试装通过 → 人审 → 签名 → 伙伴上架
 *   → 买家 23 购买 → billing 账单行 owner_type=PARTNER、owner_partner_id=伙伴主体 id（新库第一个主体 id = 1：验「主体 1 ≠ 自营」）。
 * 故障注入是唯一非真实的一步：真实环境里试装失败的常见原因就是上游写失败，这里用停服务制造同一类失败，原因写在任务日志里。
 */
final class PartnerListingChainTest extends E2ETestCase
{
    private const PARTNER = 301;

    private const OP = 30107; // 301 的超管（seed_tenants：iam 7 = 平台用户 30107）

    public function test_partner_chain(): void
    {
        // ---------- 入驻（partner 真服务的生命周期，与 partner 测试 activeMembership 同一写法；认证档 SW_CERT 才能提审，K13）----------
        $sid = (int) $this->tinker('partner', '$l = app(App\Modules\Core\Services\PartnerLifecycle::class);
            // 数据准备（不在被测链路内）：认证档的入驻门槛要「认证考试通过」等事实，临时库里没有 → 把 SW_CERT 对企业主体的门槛设为跳过（与平台邀请入驻同效）
            Illuminate\Support\Facades\DB::table("pt_plans")->where("code", "SW_CERT")->update(["threshold_by_subject" => json_encode(["ENTERPRISE" => null])]);
            $sid = $l->ensureSubject('.self::PARTNER.', null, "ENTERPRISE", "伙伴企业（E2E）");
            $mid = $l->createApplication($sid, "SW_SP", "SW_CERT", ["operator_id" => 10, "invited" => true]);
            $l->activate($mid, ["payment_waived" => true, "operator_id" => 900]); echo $sid;');
        $this->assertGreaterThan(0, $sid);
        $this->ok($this->adm('POST', 'listing/whitelist', ['subject_id' => $sid, 'note' => 'e2e']), '加白名单');
        $cat = $this->ok($this->adm('POST', 'categories', ['kind' => 'BACK', 'code' => 'e2e-partner', 'name' => '伙伴类目']), '建类目');
        $this->ok($this->http('PUT', self::env('E2E_MARKET_URL').'/api/v1/market/admin/listing/categories/'.$sid, ['category_ids' => [(int) $cat['id']]], $this->gwHeaders(1, 900, 'super_admin', true)), '给伙伴开类目');

        // ---------- 伙伴建商品 + 打包 ----------
        $p = $this->ok($this->mkt('POST', 'partner/products', ['product_type' => 'APP_SYSTEM', 'title' => '伙伴隐患系统（E2E）', 'subtitle' => '伙伴作品', 'description' => '<p>伙伴端到端</p>',
            'back_category_id' => (int) $cat['id'], 'media' => ['a.png', 'b.png', 'c.png']], self::PARTNER, self::OP), '伙伴建商品');
        $pid = (int) $p['id'];
        $sku = $this->ok($this->mkt('POST', "partner/products/{$pid}/skus", ['name' => '标准版', 'pricing_mode' => 'ONE_TIME', 'license_type' => 'PERPETUAL', 'list_price_cents' => 50000], self::PARTNER, self::OP), '伙伴建 SKU');
        $sys = (int) $this->seedInfo()['systems'][(string) self::PARTNER]['app'];
        $vid = $this->build($pid, $sys, '1.0.0');

        // ---------- 提审 → 试装失败（故障注入）----------
        $this->stopWorkflow();
        try {
            $this->ok($this->mkt('POST', "partner/products/{$pid}/submit", ['version_id' => $vid], self::PARTNER, self::OP), '伙伴提审');
            $this->pump();
        } finally {
            $this->startWorkflow();
        }
        $rv = $this->one('market', 'SELECT id, status, reason_code, reason, stage FROM mkl_reviews WHERE product_id = ? ORDER BY id DESC LIMIT 1', [$pid]);
        $this->assertSame('REJECTED', $rv['status'], '试装失败 → 打回：'.json_encode($rv, JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('试装', (string) $rv['reason']);
        $why = (string) $this->val('installer', "SELECT GROUP_CONCAT(msg SEPARATOR ' | ') FROM installer_task_logs WHERE msg LIKE '试装出错%'");
        $this->assertNotSame('', $why, '任务日志里写了试装失败原因');
        $reviews = $this->ok($this->mkt('GET', "partner/products/{$pid}/reviews", null, self::PARTNER, self::OP), '伙伴看审核记录');
        $this->assertStringContainsString('REJECTED', json_encode($reviews));

        // ---------- 修复后重提（新版本）----------
        $vid2 = $this->build($pid, $sys, '1.0.1');
        $this->ok($this->mkt('POST', "partner/products/{$pid}/submit", ['version_id' => $vid2], self::PARTNER, self::OP), '伙伴重提');
        $this->pump();
        $rv2 = $this->one('market', 'SELECT id, status, reason_code FROM mkl_reviews WHERE product_id = ? ORDER BY id DESC LIMIT 1', [$pid]);
        $this->assertSame('MANUAL', $rv2['status'], '重提后机审 + 试装通过：'.json_encode($rv2, JSON_UNESCAPED_UNICODE));
        $ap = $this->adm('POST', 'reviews/'.$rv2['id'].'/approve', ['note' => 'e2e'], 900);
        if ($ap[0] === 409) { // 若伙伴作品也要双人审
            $ap = $this->adm('POST', 'reviews/'.$rv2['id'].'/approve', ['note' => 'e2e'], 901);
        }
        $this->assertSame(200, $ap[0], json_encode($ap[1], JSON_UNESCAPED_UNICODE));
        $this->pump();
        $this->assertSame('RELEASED', $this->val('market', 'SELECT review_status FROM mkt_product_versions WHERE id = ?', [$vid2]));
        $this->ok($this->mkt('POST', "partner/products/{$pid}/publish", [], self::PARTNER, self::OP), '伙伴上架');
        $this->assertSame('ON_SALE', $this->val('market', 'SELECT status FROM mkt_products WHERE id = ?', [$pid]));
        $this->artisan('market', 'market:outbox');
        $this->assertSame(0, (int) $this->val('market', "SELECT COUNT(*) FROM mkt_outbox WHERE kind = 'PARTNER_EVENT' AND status <> 'DONE' AND payload LIKE '%market.product.listed%'"), '上架事件已投给 partner');
        $this->assertSame(1, (int) $this->val('market', "SELECT COUNT(*) FROM mkt_outbox WHERE kind = 'PARTNER_EVENT' AND status = 'DONE' AND payload LIKE '%market.review.rejected%'"), '打回事件也投给了 partner');

        // ---------- 买家购买：billing 账单行归属伙伴主体（主体 id 与自营不撞）----------
        $this->fund(23, 100000);
        $o = $this->order(23, [['sku_id' => (int) $sku['id'], 'qty' => 1]]);
        $bno = (string) $this->val('market', 'SELECT billing_order_no FROM mkt_orders WHERE order_no = ?', [(string) $o['order_no']]);
        $this->payInBilling(23, $bno);
        $this->artisan('billing', 'billing:market-outbox');
        $line = $this->one('billing', 'SELECT owner_type, owner_partner_id, partner_company_id FROM market_order_lines WHERE order_no = ?', [$bno]);
        $this->assertSame('PARTNER', $line['owner_type'], json_encode($line));
        $this->assertSame($sid, (int) $line['owner_partner_id']);
        // 下单时 market 不带伙伴企业号（billing 在结算项进账 touchPartner 时才落 settlement_partners）；行上只能是空或 301
        $this->assertContains($line['partner_company_id'] === null ? null : (int) $line['partner_company_id'], [null, self::PARTNER]);
        $self = $this->val('billing', "SELECT COUNT(*) FROM market_order_lines WHERE owner_type = 'PLATFORM' AND owner_partner_id = ?", [$sid]);
        $this->assertSame(0, (int) $self, '自营行不会带伙伴主体号');
        $this->assertNotNull($this->one('market', 'SELECT id FROM lic_licenses WHERE company_id = 23 AND product_id = ?', [$pid]), '付款后发授权');
    }

    private function build(int $pid, int $sys, string $version): int
    {
        $b = $this->mkt('POST', "partner/products/{$pid}/build", ['version' => $version, 'system_ids' => [$sys],
            // 伙伴打包同样要把审批人 / 发布范围里的成员归入角色（G1），与自营 release() 同一映射
            'roles' => [['key' => 'role:director', 'name' => '安全总监', 'members' => [2]], ['key' => 'role:safety', 'name' => '安全员', 'members' => [3]]]], self::PARTNER, self::OP);
        $this->assertSame(200, $b[0], '伙伴打包 '.$version.'：'.json_encode($b[1], JSON_UNESCAPED_UNICODE));
        $this->pump();
        $vid = (int) $this->val('market', 'SELECT id FROM mkt_product_versions WHERE product_id = ? AND version = ?', [$pid, $version]);
        $build = $this->one('market', 'SELECT status, error FROM mkl_builds WHERE version_id = ?', [$vid]);
        $this->assertSame('DONE', $build['status'] ?? null, '伙伴打包 '.$version.'：'.json_encode($build, JSON_UNESCAPED_UNICODE));

        return $vid;
    }

    private function stopWorkflow(): void
    {
        (new Process(['pkill', '-f', 'php -S 127.0.0.1:19403']))->run();
        usleep(500000);
    }

    private function startWorkflow(): void
    {
        $sh = self::env('E2E_WORK').'/run/restart-workflow.sh';
        // 关掉继承来的 fd（phpunit 的输出管道），否则重启的 workflow 一直占着管道，调用方 | tail 等不到 EOF
        $p = Process::fromShellCommandline('for fd in $(ls /proc/$$/fd); do [ "$fd" -gt 2 ] && eval "exec $fd>&-"; done; setsid nohup bash '.escapeshellarg($sh).' </dev/null >/dev/null 2>&1 &');
        $p->run();
        for ($i = 0; $i < 40; $i++) {
            usleep(250000);
            $c = @fsockopen('127.0.0.1', 19403, $e, $s, 0.5);
            if ($c) {
                fclose($c);

                return;
            }
        }
        $this->fail('workflow-service 没拉起来');
    }
}
