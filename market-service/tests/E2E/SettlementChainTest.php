<?php

namespace Tests\E2E;

use Tests\E2E\Concerns\ReleaseHelpers;

/**
 * 链路③（ME，伙伴结算与回调）：全部经真实 market / billing / partner / installer / company / forms。
 *   A 单（买家 22）：伙伴商品购买 → 安装 → 交付 → market 推结算明细（line_final，带伙伴企业号）→ billing 落 partner_settlement_items + settlement_partners(企业号 = 301)
 *      → 明细到期（改临时库到期时间）→ billing:settlement 转 DUE → 平台出结算单（PURCHASE_PAYABLE）= 结算项入账 → 伙伴企业 301 在 billing 伙伴端看得到
 *      → 平台先行赔付（双人：900 发起、901 批准，billing 退款带 approver_id 直接 REFUNDED）→ billing 回调 market（MH→MA）→ market 向伙伴追偿（compensation-recover）
 *      → billing 欠款（企业号取自伙伴档案）→ 欠款升级（改临时库模拟期数 / 天数）→ DEPOSIT_DUE → 出反向结算单 → 过宽限期 → OVERDUE
 *      → billing.partner_debt.overdue 投到 partner → 伙伴身份打 ARREARS → 平台确认收款（双人）→ CLEARED → billing.partner_debt.cleared → partner 撤 ARREARS。
 *   B 单（买家 23）：同商品购买 → 安装 → 推明细 → 质量售后 → 伙伴同意 → billing 待审退款 → 平台审批 → 回调 → market 冲回明细（settlement-items/reverse）
 *      → billing 冲回记录（未入单明细作废，冲回基数 = 行结算基数），对账无不平项。
 */
final class SettlementChainTest extends E2ETestCase
{
    use ReleaseHelpers;

    private const PARTNER = 301;

    private const POP = 30107;

    public function test_partner_settlement_refund_reverse_and_debt_events(): void
    {
        [$sid, $cat] = $this->partnerOnboard(self::PARTNER, 'e2e-me-partner');
        [$pid, $sku] = $this->partnerProduct(self::PARTNER, self::POP, $cat, '伙伴结算商品（ME）',
            ['name' => '标准版', 'pricing_mode' => 'ONE_TIME', 'license_type' => 'PERPETUAL', 'list_price_cents' => 50000]);

        // ---------- A 单：购买 → 安装 → 推明细 ----------
        [$mnoA, $bnoA] = $this->buyAndPay(22, [['sku_id' => $sku, 'qty' => 1]]);
        $this->installNew(22, 2207, $pid);
        $item = $this->one('billing', 'SELECT * FROM partner_settlement_items WHERE order_no = ? AND line_no = 1', [$bnoA]);
        $this->assertNotNull($item, '交付后 market 推了结算明细：'.json_encode($this->one('market', 'SELECT status, settle_pushed_at FROM mkt_order_lines WHERE order_no = ?', [$mnoA])));
        $this->assertSame($sid, (int) $item['partner_subject_id']);
        $this->assertSame(50000, (int) $item['basis_cents']);
        $this->assertNotNull($this->val('billing', 'SELECT settle_final_at FROM market_order_lines WHERE order_no = ? AND line_no = 1', [$bnoA]), 'line_final：行已终结');
        $sp = $this->one('billing', 'SELECT partner_company_id FROM settlement_partners WHERE partner_subject_id = ?', [$sid]);
        $this->assertSame(self::PARTNER, (int) ($sp['partner_company_id'] ?? 0), '伙伴结算档案挂上伙伴企业号 301');

        // ---------- 到期 → DUE → 出结算单（入账）----------
        $this->exec('billing', 'UPDATE partner_settlement_items SET settle_due_at = ? WHERE id = ?', [date('Y-m-d H:i:s', time() - 60), $item['id']]);
        $this->artisan('billing', 'billing:settlement');
        $this->assertSame('DUE', $this->val('billing', 'SELECT status FROM partner_settlement_items WHERE id = ?', [$item['id']]));
        $gen = $this->ok($this->billingAdmin('POST', 'settlements/generate', ['partner_subject_id' => $sid, 'force' => true, 'dry_run' => false]), '出结算单');
        $st = $this->one('billing', "SELECT id, status, items_cents, partner_company_id FROM partner_statements WHERE partner_subject_id = ? AND statement_kind = 'PURCHASE_PAYABLE' ORDER BY id DESC LIMIT 1", [$sid]);
        $this->assertNotNull($st, '结算单生成：'.json_encode($gen, JSON_UNESCAPED_UNICODE));
        $this->assertSame((int) $item['amount_cents'], (int) $st['items_cents'], '明细进了结算单');
        $this->assertSame(self::PARTNER, (int) $st['partner_company_id']);
        $this->assertNotSame('DUE', $this->val('billing', 'SELECT status FROM partner_settlement_items WHERE id = ?', [$item['id']]), '明细已入单');
        $mine = $this->billingGw('GET', 'partner/settlement-items', null, self::PARTNER, self::POP);
        $this->assertSame(200, $mine[0], '伙伴企业按企业号看结算明细：'.json_encode($mine[1], JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString($bnoA, json_encode($mine[1]));
        $this->assertSame(403, $this->billingGw('GET', 'partner/settlement-items', null, 23)[0], '非伙伴企业看不到');

        // ---------- 先行赔付（双人）→ 退款带 approver → 回调 → 追偿欠款 ----------
        $c = $this->ok($this->adm('POST', 'compensations', ['order_no' => $mnoA, 'lines' => [['line_no' => 1, 'amount_cents' => 10000]], 'reason' => '端到端：先行赔付'], 900), '发起先行赔付');
        $rid = (int) $c['review_id'];
        $this->assertSame(409, $this->adm('POST', "dual-reviews/{$rid}/approve", [], 900)[0], '发起人不能自己批');
        $this->ok($this->adm('POST', "dual-reviews/{$rid}/approve", [], 901), '第二人批准赔付');
        $this->artisan('market', 'market:outbox');
        $ref = $this->one('billing', "SELECT status, requested_by, reviewed_by, amount_cents FROM market_refunds WHERE order_no = ? ORDER BY id DESC LIMIT 1", [$bnoA]);
        $this->assertSame('REFUNDED', $ref['status'] ?? null, '带 approver_id 的退款直接执行：'.json_encode($ref));
        $this->assertSame(901, (int) $ref['reviewed_by']);
        $this->artisan('billing', 'billing:market-outbox');
        $this->artisan('market', 'market:outbox');
        $this->assertSame('SUCCESS', $this->val('market', "SELECT status FROM mkt_refunds WHERE order_no = ? AND source = 'COMPENSATION' ORDER BY id DESC LIMIT 1", [$mnoA]), 'billing 回调 → market 退款成功');
        $this->assertSame(10000, (int) $this->val('market', 'SELECT refunded_cents FROM mkt_order_lines WHERE order_no = ? AND line_no = 1', [$mnoA]));
        $debt = $this->one('billing', "SELECT * FROM partner_debts WHERE partner_subject_id = ? AND source = 'COMPENSATION' ORDER BY id DESC LIMIT 1", [$sid]);
        $this->assertNotNull($debt, 'market 向伙伴追偿 → billing 欠款');
        $this->assertSame(10000, (int) $debt['amount_cents']);
        $this->assertSame(self::PARTNER, (int) $debt['partner_company_id'], '欠款企业号来自伙伴结算档案');

        // ---------- 欠款升级 → 反向结算单 → 逾期 → partner ARREARS ----------
        $this->exec('billing', "UPDATE partner_debts SET netting_cycles = 9, created_at = ? WHERE id = ?", [date('Y-m-d H:i:s', time() - 90 * 86400), $debt['id']]);
        $this->artisan('billing', 'billing:settlement');
        $this->assertSame('DEPOSIT_DUE', $this->val('billing', 'SELECT stage FROM partner_debts WHERE id = ?', [$debt['id']]));
        $rcv = $this->ok($this->billingAdmin('POST', 'settlements/debts/'.$debt['id'].'/receivable'), '出反向结算单');
        $this->assertSame('RECEIVABLE_ISSUED', $this->val('billing', 'SELECT stage FROM partner_debts WHERE id = ?', [$debt['id']]), json_encode($rcv, JSON_UNESCAPED_UNICODE));
        $this->exec('billing', 'UPDATE partner_debts SET due_at = ? WHERE id = ?', [date('Y-m-d H:i:s', time() - 60), $debt['id']]);
        $this->artisan('billing', 'billing:settlement');
        $this->artisan('billing', 'billing:market-outbox');
        $this->assertSame('OVERDUE', $this->val('billing', 'SELECT stage FROM partner_debts WHERE id = ?', [$debt['id']]));
        $this->assertTrue($this->arrears($sid), 'billing.partner_debt.overdue → partner 给伙伴身份打 ARREARS');

        $stId = (int) $this->val('billing', 'SELECT receivable_statement_id FROM partner_debts WHERE id = ?', [$debt['id']]);
        $op = $this->ok($this->billingAdmin('POST', 'settlements/'.$stId.'/receivable-received', ['amount_cents' => 10000, 'bank_serial_no' => 'E2E-BANK-1'], 900), '登记收到伙伴付款');
        $this->assertSame(409, $this->billingAdmin('POST', 'settlements/ops/'.$op['op_no'].'/approve', ['note' => 'e2e'], 900)[0], '发起人不能自己批');
        $this->ok($this->billingAdmin('POST', 'settlements/ops/'.$op['op_no'].'/approve', ['note' => 'e2e'], 901), '第二人批准收款');
        $this->artisan('billing', 'billing:market-outbox');
        $this->assertSame('CLEARED', $this->val('billing', 'SELECT stage FROM partner_debts WHERE id = ?', [$debt['id']]));
        $this->assertFalse($this->arrears($sid), 'billing.partner_debt.cleared → partner 问过应收汇总后撤 ARREARS');

        // ---------- B 单：质量售后 → 伙伴同意 → 平台审批 → 回调 → 冲回明细 ----------
        [$mnoB, $bnoB] = $this->buyAndPay(23, [['sku_id' => $sku, 'qty' => 1]]);
        $this->installNew(23, 2307, $pid);
        $itemB = $this->one('billing', 'SELECT id, basis_cents FROM partner_settlement_items WHERE order_no = ? AND line_no = 1', [$bnoB]);
        $this->assertNotNull($itemB, 'B 单推了明细');
        $as = $this->ok($this->mkt('POST', 'after-sales', ['order_no' => $mnoB, 'kind' => 'QUALITY', 'line_nos' => [1], 'reason' => '端到端：功能不符'], 23), '买家提质量售后');
        $this->assertSame('PARTNER_HANDLING', $as['status']);
        $this->ok($this->mkt('POST', 'partner/after-sales/'.$as['id'].'/agree', ['note' => '同意'], self::PARTNER, self::POP), '伙伴同意退款');
        $this->artisan('market', 'market:outbox');
        $rb = $this->one('billing', 'SELECT refund_no, status FROM market_refunds WHERE order_no = ? ORDER BY id DESC LIMIT 1', [$bnoB]);
        $this->assertSame('PENDING', $rb['status'] ?? null, '没带审批人的退款在 billing 待审');
        $this->ok($this->billingAdmin('POST', 'market-refunds/'.$rb['refund_no'].'/approve', ['note' => 'e2e'], 900), '平台审批退款');
        $this->artisan('billing', 'billing:market-outbox');
        $this->artisan('market', 'market:outbox');
        $this->assertSame('DONE', $this->val('market', 'SELECT status FROM mka_after_sales WHERE id = ?', [$as['id']]), '回调后售后单完成');
        $rv = $this->one('billing', 'SELECT * FROM settlement_reversals WHERE order_no = ? ORDER BY id DESC LIMIT 1', [$bnoB]);
        $this->assertNotNull($rv, '退款成功后 market 冲回了明细');
        // 明细未入单时全额冲回 = 作废明细（billing 把明细基数清零、冲回记录记原基数）
        $this->assertSame(50000, (int) $itemB['basis_cents'], '冲回前明细基数 = 行结算基数');
        $this->assertSame('VOID', $this->val('billing', 'SELECT status FROM partner_settlement_items WHERE id = ?', [$itemB['id']]), '未入单明细全额冲回 → 作废');
        $sumRev = (int) $this->val('billing', 'SELECT COALESCE(SUM(basis_cents), 0) FROM settlement_reversals WHERE order_no = ? AND line_no = 1', [$bnoB]);
        $this->assertSame(50000, $sumRev, '全额退款全额冲回');
        $this->assertSame('VOID', json_decode((string) $rv['detail'], true)[0]['action'] ?? null);
        $recon = $this->billingAdmin('GET', 'settlements/reconcile');
        $this->assertSame(200, $recon[0]);
        $this->assertStringNotContainsString($bnoB, json_encode($recon[1]), '结算对账没有这张单的不平项：'.json_encode($recon[1], JSON_UNESCAPED_UNICODE));
    }

    private function arrears(int $sid): bool
    {
        $rows = $this->db('partner')->query('SELECT hold_flags FROM pt_memberships WHERE subject_id = '.$sid." AND status = 'ACTIVE'")->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertNotEmpty($rows, '伙伴有在册身份');
        foreach ($rows as $f) {
            if (in_array('ARREARS', (array) json_decode((string) $f, true), true)) {
                return true;
            }
        }

        return false;
    }
}
