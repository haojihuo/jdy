<?php

namespace Tests\Feature;

use Tests\TestCase;

/** FD8 修复：E06 P1-2 平台企业详情「单次导出最多行数」按版本查表 */
class Fd8BillingFixesTest extends TestCase
{
    public function test_company_detail_export_cap_follows_edition(): void
    {
        $limit = fn () => $this->getJson('/api/v1/billing/admin/companies/5', $this->admin())->assertOk()->json('data.meters.form_export_max_rows.limit');
        $this->assertSame(1000, $limit(), '免费版 = 1,000');
        // 试用专业版期间 = 10,000（E06 测试员看到的 10,000 应是这一段）
        $this->postJson('/api/v1/billing/trial', ['edition' => 'PRO'], $this->gw(5))->assertOk();
        $this->assertSame(10000, $limit());
        // 平台指派回免费版 → 立即回到 1,000
        $this->postJson('/api/v1/billing/admin/companies/5/subscription', ['edition_code' => 'FREE', 'remark' => '还原'], $this->admin())->assertOk();
        $this->assertSame(1000, $limit());
        $this->getJson('/api/v1/internal/billing/entitlements/5', $this->internal(5))->assertJsonPath('data.meters.form_export_max_rows.limit', 1000);
    }
}
