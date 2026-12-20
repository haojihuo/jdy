<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/** MA · Catalog 种子：税目、后台 / 前台类目树、常用标签（幂等，按 code / name 覆盖） */
class CatalogSeeder extends Seeder
{
    public function run(): void
    {
        foreach ([
            ['SOFTWARE', '软件产品（信息技术服务-软件）', 600, '3040201'],
            ['IT_SERVICE', '信息技术服务（实施、培训、定制）', 600, '3040203'],
            ['SAAS', '软件即服务（订阅）', 600, '3040205'],
        ] as [$code, $name, $bp, $goods]) {
            DB::table('mkt_tax_codes')->updateOrInsert(['code' => $code], ['name' => $name, 'tax_rate_bp' => $bp, 'goods_code' => $goods, 'updated_at' => now(), 'created_at' => now()]);
        }
        $back = [
            'back.system' => ['业务系统', 'SOFTWARE'], 'back.template' => ['模板', 'SOFTWARE'], 'back.ai_tool' => ['AI 小工具', 'SAAS'],
            'back.bundle' => ['组合', 'SOFTWARE'], 'back.service' => ['服务', 'IT_SERVICE'], 'back.addon' => ['增值', 'SOFTWARE'],
        ];
        $i = 0;
        foreach ($back as $code => [$name, $tax]) {
            DB::table('mkt_categories')->updateOrInsert(['code' => $code], ['kind' => 'BACK', 'parent_id' => null, 'name' => $name, 'tax_code' => $tax, 'sort' => $i++, 'status' => 'ACTIVE', 'updated_at' => now(), 'created_at' => now()]);
        }
        $front = [
            'crm' => ['客户管理', ['crm.lead' => '线索与商机', 'crm.contract' => '合同回款']],
            'hr' => ['人事行政', ['hr.attendance' => '考勤假期', 'hr.recruit' => '招聘', 'hr.asset' => '资产与办公']],
            'finance' => ['财务费控', ['finance.expense' => '报销费控', 'finance.invoice' => '发票与收付']],
            'scm' => ['进销存', ['scm.purchase' => '采购', 'scm.inventory' => '库存仓储', 'scm.sales' => '销售订单']],
            'project' => ['项目管理', ['project.task' => '任务协作', 'project.engineering' => '工程项目']],
            'production' => ['生产制造', ['production.mes' => '生产执行', 'production.quality' => '质量管理', 'production.equipment' => '设备巡检']],
            'service' => ['实施与服务', ['service.implement' => '实施交付', 'service.training' => '培训', 'service.custom' => '定制开发']],
            'ai' => ['AI 助手', ['ai.tools' => 'AI 小工具']],
        ];
        $s = 0;
        foreach ($front as $code => [$name, $children]) {
            DB::table('mkt_categories')->updateOrInsert(['code' => 'front.'.$code], ['kind' => 'FRONT', 'parent_id' => null, 'name' => $name, 'sort' => $s++, 'status' => 'ACTIVE', 'updated_at' => now(), 'created_at' => now()]);
            $pid = (int) DB::table('mkt_categories')->where('code', 'front.'.$code)->value('id');
            $c = 0;
            foreach ($children as $cc => $cn) {
                DB::table('mkt_categories')->updateOrInsert(['code' => 'front.'.$cc], ['kind' => 'FRONT', 'parent_id' => $pid, 'name' => $cn, 'sort' => $c++, 'status' => 'ACTIVE', 'updated_at' => now(), 'created_at' => now()]);
            }
        }
        foreach (['INDUSTRY' => ['制造业', '建筑工程', '零售连锁', '教育培训', '医疗健康', '专业服务'], 'SCENE' => ['审批流程', '数据报表', '移动填报', '对外收集'],
            'PROMISE' => ['7 天无忧退（托管）', '免费试用', '含实施服务']] as $kind => $names) {
            foreach ($names as $k => $n) {
                DB::table('mkt_tags')->updateOrInsert(['kind' => $kind, 'name' => $n], ['sort' => $k, 'updated_at' => now(), 'created_at' => now()]);
            }
        }
    }
}
