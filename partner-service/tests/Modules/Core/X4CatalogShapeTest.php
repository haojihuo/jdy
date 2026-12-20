<?php

namespace Tests\Modules\Core;

use Illuminate\Support\Facades\DB;

/**
 * X4（R3 P1-2 / P1-3）：平台配置接口的 JSON 字段必须解码后下发。原来 `(array)$row + [解码值]` 左边优先，下发的仍是 JSON 字符串，
 * 角色编辑器对 system_requires 调 .filter 报错、套餐编辑器 ENUM 权益下拉为空。
 */
class X4CatalogShapeTest extends CoreTestCase
{
    public function test_capabilities_requirements_are_lists(): void
    {
        $items = collect($this->getJson('/api/v1/partner/admin/capabilities', $this->admin())->assertOk()->json('data.items'))->keyBy('code');

        $dir = $items['CAP_DIRECTORY'];
        $this->assertIsArray($dir['system_requires']);
        $this->assertSame([], $dir['system_requires']);
        $this->assertSame(['CAP_HOMEPAGE'], $dir['requires_any']);

        $data = $items['CAP_DELEGATE_DATA'];
        $this->assertTrue($data['requires_certified_company']);
        $this->assertNull($data['requires_wallet']); // V2：取消保证金，代管数据不再要求 DEPOSIT 钱包
        $this->assertSame([], $data['requires_any']);

        $console = $items['CAP_CONSOLE'];
        $this->assertSame([], $console['system_requires']);
        $this->assertSame([], $console['requires_any']);
        $this->assertNull($console['system_requires_raw']);
        $this->assertIsArray($console['params_schema']);
        $this->assertTrue($console['natural_person_allowed']);

        // 每一项都不能再是字符串
        foreach ($items as $c) {
            $this->assertIsArray($c['system_requires'], $c['code']);
            $this->assertIsArray($c['requires_any'], $c['code']);
        }
    }

    public function test_legacy_list_shaped_requirements_mean_all_of(): void
    {
        DB::table('pt_capabilities')->where('code', 'CAP_SUB_CHANNEL')->update(['system_requires' => json_encode(['CAP_REFERRAL'])]);
        $c = collect($this->getJson('/api/v1/partner/admin/capabilities', $this->admin())->json('data.items'))->firstWhere('code', 'CAP_SUB_CHANNEL');
        $this->assertSame(['CAP_REFERRAL'], $c['system_requires']);
        $this->assertSame([], $c['requires_any']);
    }

    public function test_entitlement_enum_options_decoded(): void
    {
        $items = collect($this->getJson('/api/v1/partner/admin/entitlement-keys', $this->admin())->assertOk()->json('data.items'))->keyBy('key');
        $this->assertSame(['T1', 'T2', 'T3'], $items['p_commission_tier']['enum_options']);
        $this->assertSame(['MONTHLY', 'BIWEEKLY', 'WEEKLY'], $items['p_settlement_cycle']['enum_options']);
        $this->assertSame(['NORMAL', 'DEDICATED'], $items['p_support_level']['enum_options']);
        $this->assertSame(['CAP_DIRECTORY'], $items['p_directory_listed']['required_caps']);
        $this->assertSame([], $items['p_support_level']['required_caps']);
    }

    public function test_role_type_and_plan_json_fields_decoded(): void
    {
        $rt = (int) DB::table('pt_role_types')->where('code', 'CHANNEL')->value('id');
        $r = $this->getJson("/api/v1/partner/admin/role-types/{$rt}", $this->admin())->assertOk();
        $this->assertSame(['ENTERPRISE', 'INDIVIDUAL_BUSINESS', 'NATURAL_PERSON'], $r->json('data.subject_types_list'));
        $this->assertSame(['REAL_NAME'], $r->json('data.qualifications_map.NATURAL_PERSON'));

        // threshold_by_subject 和原始列同名：必须下发解码后的对象
        $plan = (int) DB::table('pt_plans')->where('code', 'CHANNEL_STD')->value('id');
        $p = $this->getJson("/api/v1/partner/admin/plans/{$plan}", $this->admin())->assertOk();
        $tbs = $p->json('data.threshold_by_subject');
        $this->assertIsArray($tbs);
        $this->assertArrayHasKey('NATURAL_PERSON', $tbs);

        // 企业端角色目录里的套餐也带它（partner-join 据此提示「个人申请不设门槛」）
        $items = collect($this->getJson('/api/v1/partner/role-types', $this->gw(100))->assertOk()->json('data.items'))->keyBy('code');
        $chPlan = collect($items['CHANNEL']['plans'])->firstWhere('code', 'CHANNEL_STD');
        $this->assertArrayHasKey('NATURAL_PERSON', $chPlan['threshold_by_subject']);
    }

    public function test_role_editor_round_trip_keeps_map_shaped_qualifications(): void
    {
        $rt = (int) DB::table('pt_role_types')->where('code', 'SW_SP')->value('id');
        // 前端现在把数组转回 map 再存
        $this->putJson("/api/v1/partner/admin/role-types/{$rt}", ['qualifications' => ['ENTERPRISE' => ['BUSINESS_LICENSE', 'INDUSTRY_CERT']]], $this->admin())->assertOk();
        $r = $this->getJson("/api/v1/partner/admin/role-types/{$rt}", $this->admin())->assertOk();
        $this->assertSame(['BUSINESS_LICENSE', 'INDUSTRY_CERT'], $r->json('data.qualifications_map.ENTERPRISE'));
    }

    public function test_catalog_admin_is_platform_only(): void
    {
        $this->getJson('/api/v1/partner/admin/capabilities', $this->gw(100))->assertStatus(403);
        $this->getJson('/api/v1/partner/admin/entitlement-keys', $this->gw(100))->assertStatus(403);
    }
}
