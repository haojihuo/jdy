<?php

namespace Tests\Fixtures;

use Database\Seeders\FlowSeeder;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * 测试夹具（服务商体系 V2 · N1）：旧体系的门槛组（TH_SW_STD / TH_SW_CERT / TH_SW_GOLD / TH_CHANNEL）与入驻流程
 * （SW_STD_JOIN 为入驻系统默认、SW_CERT_JOIN、SW_GOLD_JOIN）及挂载 / 绑定。生产种子已不再创建它们（product/20 V5），
 * 流程引擎 / 门槛引擎的老用例把它们当「一个配了收费档的平台」来测。内容与 2026-12-07 线上种子一致。
 * 依赖 LegacyCatalogSeeder（角色 / 套餐）和 FlowSeeder（审核岗、默认流程）已经跑过。
 */
class LegacyFlowSeeder extends Seeder
{
    public function run(): void
    {
        $this->thresholds();
        $this->flows();
    }

    private function thresholds(): void
    {
        $leaf = static fn (string $metric, string $cmp, mixed $value, array $params = [], ?string $label = null) => array_filter(
            ['metric' => $metric, 'params' => $params, 'cmp' => $cmp, 'value' => $value, 'label' => $label], static fn ($v) => $v !== null);
        $sets = [
            'TH_SW_STD' => ['标准服务商门槛', ['logic' => 'AND', 'items' => [$leaf('cert_passed', 'true', true)]]],
            'TH_SW_CERT' => ['认证服务商门槛', ['logic' => 'AND', 'items' => [
                $leaf('cert_passed', 'true', true),
                $leaf('login_days_streak', 'gte', 30, ['mode' => 'current', 'allow_gap' => 0, 'skip_weekend' => false], '连续活跃满 30 天'),
                $leaf('cube_systems', 'gte', 2, [], '已搭建至少 2 个系统'),
            ]]],
            'TH_SW_GOLD' => ['金牌服务商门槛', ['logic' => 'AND', 'items' => [
                $leaf('role_days', 'gte', 180, ['role_type_code' => 'SW_SP', 'plan_codes' => ['SW_CERT', 'SW_GOLD']], '已是认证服务商满 6 个月'),
                $leaf('role_score', 'gte', 80, ['role_type_code' => 'SW_SP'], '伙伴评分不低于 80'),
                $leaf('served_companies', 'gte', 5, [], '服务企业不少于 5 家'),
            ]]],
            'TH_CHANNEL' => ['推广渠道门槛', ['logic' => 'AND', 'items' => [$leaf('admin_realname', 'true', true, [], '已完成实名认证')]]],
        ];
        foreach ($sets as $code => [$name, $tree]) {
            if (! DB::table('pe_threshold_sets')->where('code', $code)->exists()) {
                DB::table('pe_threshold_sets')->insert([
                    'code' => $code, 'name' => $name, 'rule_tree' => json_encode($tree, JSON_UNESCAPED_UNICODE), 'block_apply' => true,
                    'reapply_cooldown_days' => 30, 'guide_overrides' => '{}', 'status' => 'ACTIVE', 'remark' => '系统种子（12 §8.3）',
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
        // [角色, 套餐, 用途, 门槛组]
        foreach ([
            ['SW_SP', 'SW_STD', 'onboard', 'TH_SW_STD'], ['SW_SP', 'SW_CERT', 'onboard', 'TH_SW_CERT'], ['SW_SP', 'SW_GOLD', 'onboard', 'TH_SW_GOLD'],
            ['SW_SP', 'SW_CERT', 'upgrade', 'TH_SW_CERT'], ['SW_SP', 'SW_GOLD', 'upgrade', 'TH_SW_GOLD'],
            ['SW_SP', 'SW_STD', 'add_role', 'TH_SW_STD'], ['SW_SP', 'SW_CERT', 'add_role', 'TH_SW_CERT'], ['SW_SP', 'SW_GOLD', 'add_role', 'TH_SW_GOLD'],
            ['CHANNEL', '', 'onboard', 'TH_CHANNEL'], ['CHANNEL', '', 'add_role', 'TH_CHANNEL'],
        ] as [$role, $plan, $purpose, $set]) {
            $where = ['role_type_code' => $role, 'plan_code' => $plan, 'purpose' => $purpose];
            if (! DB::table('pe_threshold_bindings')->where($where)->exists()) {
                DB::table('pe_threshold_bindings')->insert($where + ['set_code' => $set, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
    }

    private function flows(): void
    {
        $fs = new FlowSeeder();
        $n = [FlowSeeder::class, 'n'];
        $e = [FlowSeeder::class, 'e'];
        $field = [FlowSeeder::class, 'field'];
        $start = $n('start', 'start', '开始');
        $end = $n('end', 'end_pass', '通过');
        $homepage = $n('act', 'action', '生成主页草稿', ['actions' => [['type' => 'homepage_draft']]]);
        $profile = $n('profile', 'form', '填写服务商资料', ['fields' => [
            $field('industries', '主营行业', 'multi_select', true, ['制造业', '商贸零售', '建筑工程', '服务业', '政府与事业单位', '其他']),
            $field('regions', '服务地区', 'input_text'),
            $field('team_size', '团队规模（人）', 'number'),
            $field('cases', '代表案例', 'textarea', false),
        ]]);
        $files = $n('files', 'upload', '上传营业执照与合作协议', ['slots' => [
            ['key' => 'license', 'name' => '营业执照', 'required' => true],
            ['key' => 'agreement', 'name' => '盖章合作协议（可在页面下载模板）', 'required' => true],
        ]]);
        $notify = $n('notify', 'notify', '通知申请人', ['to' => ['applicant'], 'title' => '伙伴申请已通过', 'content' => '恭喜，您的伙伴申请已通过']);

        $fs->install('SW_STD_JOIN', '标准服务商入驻', 'onboard', true, [$start, $fs->agreement('伙伴合作协议'), $end],
            [$e('start', 'agree'), $e('agree', 'end')], ['withdraw_rule' => 'before_payment']);
        $fs->install('SW_CERT_JOIN', '认证服务商入驻', 'onboard', false, [$start, $profile, $files, $fs->review('平台审核', 48), $fs->pay('缴纳年费与保证金'), $homepage, $notify, $end],
            [$e('start', 'profile'), $e('profile', 'files'), $e('files', 'review'), $e('review', 'pay', 'pass'),
                $e('pay', 'act', 'paid'), $e('act', 'notify'), $e('notify', 'end')], ['withdraw_rule' => 'before_payment']);
        $fs->install('SW_GOLD_JOIN', '金牌服务商入驻', 'onboard', false, [$start, $profile, $fs->review('平台审核', 48), $fs->pay('缴纳年费与保证金'), $notify, $end],
            [$e('start', 'profile'), $e('profile', 'review'), $e('review', 'pay', 'pass'), $e('pay', 'notify', 'paid'), $e('notify', 'end')],
            ['withdraw_rule' => 'before_payment']);
        // 旧世界：SW_STD_JOIN 是入驻的系统默认流程（推广渠道等没单独配流程的角色走它）
        DB::table('pf_flows')->where('purpose', 'onboard')->update(['is_system_default' => false]);
        DB::table('pf_flows')->where('flow_code', 'SW_STD_JOIN')->update(['is_system_default' => true]);
        $fs->applyUpgrades();
        foreach ([
            ['SW_SP', 'SW_STD', 'onboard', 'SW_STD_JOIN'], ['SW_SP', 'SW_CERT', 'onboard', 'SW_CERT_JOIN'], ['SW_SP', 'SW_GOLD', 'onboard', 'SW_GOLD_JOIN'],
            ['SW_SP', 'SW_CERT', 'upgrade', 'UPGRADE_DEFAULT'], ['SW_SP', 'SW_GOLD', 'upgrade', 'UPGRADE_DEFAULT'],
        ] as [$role, $plan, $purpose, $flow]) {
            $w = ['role_type_code' => $role, 'plan_code' => $plan, 'purpose' => $purpose];
            if (! DB::table('pf_bindings')->where($w)->exists()) {
                DB::table('pf_bindings')->insert($w + ['flow_code' => $flow, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
    }
}
