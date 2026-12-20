<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * D 包种子：名录 / 合作用的字典与默认敏感词（P3 §1.3、§2、§3.2、§3.4、§5）。幂等：按 (kind, code) 只补缺，不覆盖平台改过的名称。
 * 业务规则默认值在 App\Modules\Coop\Support\Cfg::DEFAULTS，不写库（平台第一次保存时才落 pd_config）。
 */
class CoopSeeder extends Seeder
{
    public function run(): void
    {
        $dicts = [
            'capability_tag' => ['form_build' => '表单搭建', 'workflow' => '审批流', 'dashboard' => '数据看板', 'iot' => '物联网接入', 'data_migration' => '数据迁移',
                'onsite' => '驻场服务', 'ai_tools' => 'AI 小工具', 'print_template' => '打印模板', 'training' => '培训', 'integration' => '系统集成', 'hardware_install' => '硬件安装'],
            'industry' => ['manufacturing' => '制造业', 'construction' => '建筑工程', 'safety' => '安全生产', 'logistics' => '物流仓储', 'retail' => '零售批发', 'education' => '教育培训',
                'healthcare' => '医疗健康', 'government' => '政府与公共事业', 'energy' => '能源化工', 'property' => '物业地产', 'agriculture' => '农业', 'finance' => '金融', 'it' => '信息技术', 'other' => '其他'],
            'qualification_type' => ['business_license' => '营业执照', 'iso9001' => 'ISO 9001', 'iso27001' => 'ISO 27001', 'iso20000' => 'ISO 20000', 'software_copyright' => '软件著作权',
                'high_tech' => '高新技术企业', 'cmmi' => 'CMMI', 'mlps' => '等保测评资质', 'industry_cert' => '行业资质', 'oem_authorization' => '原厂授权书'],
            'demand_type' => ['system_build' => '系统搭建', 'deployment' => '实施部署', 'customization' => '二次开发', 'training' => '培训', 'data_migration' => '数据迁移',
                'hardware' => '硬件采购与安装', 'operation' => '运维', 'other' => '其他'],
            'reject_reason' => ['busy' => '档期已满', 'out_of_scope' => '不在服务范围', 'budget_mismatch' => '预算不匹配', 'unclear' => '需求不清', 'other' => '其他'],
            'end_reason' => ['completed' => '项目完成', 'demand_cancelled' => '企业需求取消', 'unsatisfied' => '服务不满意', 'price_failed' => '价格未谈拢', 'unreachable' => '联系不上对方',
                'partner_terminated' => '伙伴主动终止', 'partner_exited' => '伙伴退出/降级（系统）', 'partner_expelled' => '伙伴被清退（系统）', 'company_cancelled' => '企业注销（系统）',
                'dispute_ruling' => '争议裁决', 'frozen_timeout' => '冻结超期（系统）', 'other' => '其他'],
            'report_category' => ['harassment' => '骚扰', 'fake_qualification' => '虚假资质', 'offline_fraud' => '诱导线下交易 / 诈骗', 'abuse' => '辱骂', 'leak' => '泄露信息', 'other' => '其他'],
            'price_band' => ['lt5k' => '5 千以下', '5k_20k' => '5 千–2 万', '20k_100k' => '2–10 万', 'gt100k' => '10 万以上', 'negotiable' => '面议', 'tbd' => '待评估'],
            'size_band' => ['1_10' => '1–10 人', '11_50' => '11–50 人', '51_200' => '51–200 人', '201_1000' => '201–1000 人', 'gt1000' => '1000 人以上'],
            // 地区：省级行政区划码（市级可由平台在后台补充，parent_code 指向省）
            'region' => ['000000' => '全国', '110000' => '北京', '120000' => '天津', '130000' => '河北', '140000' => '山西', '150000' => '内蒙古', '210000' => '辽宁', '220000' => '吉林',
                '230000' => '黑龙江', '310000' => '上海', '320000' => '江苏', '330000' => '浙江', '340000' => '安徽', '350000' => '福建', '360000' => '江西', '370000' => '山东',
                '410000' => '河南', '420000' => '湖北', '430000' => '湖南', '440000' => '广东', '450000' => '广西', '460000' => '海南', '500000' => '重庆', '510000' => '四川',
                '520000' => '贵州', '530000' => '云南', '540000' => '西藏', '610000' => '陕西', '620000' => '甘肃', '630000' => '青海', '640000' => '宁夏', '650000' => '新疆',
                '710000' => '台湾', '810000' => '香港', '820000' => '澳门'],
        ];
        $now = now();
        foreach ($dicts as $kind => $items) {
            $sort = 0;
            foreach ($items as $code => $name) {
                DB::table('pd_dicts')->insertOrIgnore(['kind' => $kind, 'code' => (string) $code, 'name' => $name, 'sort' => $sort += 10, 'enabled' => true,
                    'created_at' => $now, 'updated_at' => $now]);
            }
        }
        // 联系方式内置在代码规则里；这里只放常见导流说法（主页拦截、会话打码）
        foreach ([['私下交易', 'word', 'all', 'block'], ['线下转账', 'word', 'all', 'mask'], ['加我好友', 'word', 'all', 'mask'], ['扫码加', 'word', 'all', 'mask']] as [$p, $k, $s, $a]) {
            if (! DB::table('pd_sensitive_words')->where('pattern', $p)->exists()) {
                DB::table('pd_sensitive_words')->insert(['pattern' => $p, 'kind' => $k, 'scope' => $s, 'action' => $a, 'enabled' => true, 'created_at' => $now, 'updated_at' => $now]);
            }
        }
    }
}
