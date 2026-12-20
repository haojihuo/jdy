<?php

namespace Database\Seeders;

use App\Modules\Flow\Definition\FlowCompiler;
use App\Modules\Flow\Definition\FlowValidator;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * B 包流程种子（12 §8.4；P2 §3.5 每个用途一个系统默认流程）。
 * 服务商体系 V2（product/20 V5、N1）：入驻只剩一个免费流程 PARTNER_JOIN（填资料 → 签协议 → 平台审核，审核岗 PARTNER_REVIEW 至少 1 人通过），
 * 是入驻的系统默认流程并绑定到 PARTNER；旧档位的 SW_STD_JOIN / SW_CERT_JOIN / SW_GOLD_JOIN 不再创建，库里已有的解除绑定、取消默认（停用，
 * 在途实例按快照跑完）。旧流程整体清掉用 partner:reset-demo。
 * 幂等：流程按 flow_code 只补缺；已存在的不动（平台可能在后台改过）。
 * 种子直接写「已发布 v1」：发布校验照跑，只放过 V9「审核岗位还没有成员」——岗位成员是上线后平台在后台配的；
 * 没配成员时审核任务照常生成在岗位上，配好成员后即可认领。
 */
class FlowSeeder extends Seeder
{
    public const REVIEW_POST = 'PARTNER_REVIEW';

    /** V2 免费入驻流程 */
    public const JOIN_FLOW = 'PARTNER_JOIN';

    /** 旧体系的入驻流程与角色（V5 停用） */
    public const LEGACY_FLOWS = ['SW_STD_JOIN', 'SW_CERT_JOIN', 'SW_GOLD_JOIN'];

    public const LEGACY_ROLES = ['SW_SP', 'CHANNEL', 'HW_SP'];

    public function run(): void
    {
        if (! DB::table('pf_review_posts')->where('code', self::REVIEW_POST)->exists()) {
            DB::table('pf_review_posts')->insert(['code' => self::REVIEW_POST, 'name' => '伙伴审核岗', 'status' => 'ACTIVE', 'created_at' => now(), 'updated_at' => now()]);
        }
        foreach ($this->flows() as $code => [$name, $purpose, $default, $nodes, $edges, $settings]) {
            $this->install($code, $name, $purpose, $default, $nodes, $edges, $settings);
        }
        $this->applyUpgrades();
        // 绑定（A 的套餐上也写了 onboarding_flow_code，B 优先用 A 带来的编码；这里是兜底）
        foreach ([
            ['PARTNER', 'PT_BASIC', 'onboard', self::JOIN_FLOW], ['PARTNER', '', 'onboard', self::JOIN_FLOW],
        ] as [$role, $plan, $purpose, $flow]) {
            $w = ['role_type_code' => $role, 'plan_code' => $plan, 'purpose' => $purpose];
            if (! DB::table('pf_bindings')->where($w)->exists()) {
                DB::table('pf_bindings')->insert($w + ['flow_code' => $flow, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
        $this->retireLegacy();
    }

    /** V5：旧入驻流程停用 —— 解除旧角色的绑定、取消系统默认（版本与在途实例不动）。可重复执行 */
    public function retireLegacy(): void
    {
        DB::table('pf_bindings')->whereIn('role_type_code', self::LEGACY_ROLES)->delete();
        DB::table('pf_flows')->whereIn('flow_code', self::LEGACY_FLOWS)->where('is_system_default', true)->update(['is_system_default' => false, 'updated_at' => now()]);
        if (DB::table('pf_flows')->where('flow_code', self::JOIN_FLOW)->exists()
            && ! DB::table('pf_flows')->where('purpose', 'onboard')->where('is_system_default', true)->exists()) {
            DB::table('pf_flows')->where('flow_code', self::JOIN_FLOW)->update(['is_system_default' => true, 'updated_at' => now()]);
        }
    }

    /** 写入一个已发布 v1 的种子流程（已存在则不动）。测试夹具也用它装旧体系的流程 */
    public function install(string $code, string $name, string $purpose, bool $default, array $nodes, array $edges, array $settings): void
    {
        if (DB::table('pf_flows')->where('flow_code', $code)->exists()) {
            return;
        }
        $graph = ['nodes' => $nodes, 'edges' => $edges];
        $issues = array_filter((new FlowValidator($purpose, $code))->validate($graph), static fn ($i) => $i['level'] === 'error' && $i['rule'] !== 'V9');
        if ($issues !== []) {
            throw new \RuntimeException("种子流程 {$code} 校验失败：".json_encode(array_values($issues), JSON_UNESCAPED_UNICODE));
        }
        $compiled = FlowCompiler::compile($code, 1, $purpose, $graph, FlowCompiler::settings($settings));
        DB::transaction(function () use ($code, $name, $purpose, $default, $graph, $settings, $compiled): void {
            DB::table('pf_flows')->insert(['flow_code' => $code, 'name' => $name, 'purpose' => $purpose, 'is_system_default' => $default,
                'remark' => '系统种子（12 §8.4）', 'created_at' => now(), 'updated_at' => now()]);
            DB::table('pf_flow_versions')->insert([
                'flow_code' => $code, 'version' => 1, 'status' => 'published', 'draft_key' => null,
                'graph_json' => json_encode($graph, JSON_UNESCAPED_UNICODE), 'settings' => json_encode(FlowCompiler::settings($settings), JSON_UNESCAPED_UNICODE),
                'compiled_json' => json_encode($compiled, JSON_UNESCAPED_UNICODE), 'refs' => json_encode($compiled['refs'], JSON_UNESCAPED_UNICODE),
                'checksum' => $compiled['checksum'], 'published_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
        });
    }

    /**
     * W5（Y §4 遗留第 5 条）：种子流程的「新种子版本」。已发布的版本一律不动（在途实例按各自快照跑完，版本号 + 图不变），
     * 只在后面追加一个新版本。追加条件（任何一条不满足就跳过，保证重复跑幂等、不覆盖平台改过的配置）：
     *   - 流程存在，且当前最高版本号 = 目标版本 - 1（已有目标版本或更高版本 = 已追加过或平台自己发过新版本）；
     *   - 没有草稿（平台正在设计器里改，不插队）。
     *
     * 追加成什么状态由 UPGRADE_STATUS 决定，默认 draft（草稿）：平台在「伙伴流程」设计器里看到草稿 v2、确认后点发布才生效。
     * 为什么默认不直接发布：发布即改变线上行为（标准档从「自查即通过」变成要人工审核），且现有 B 包用例
     * OnboardingFlowTest::test_standard_plan_free_flow 断言标准档自查即通过——按约定不改别人的测试。
     * 总控确认要直接生效时把 UPGRADE_STATUS 改为 'published'，并同步改该用例（见 W5 交接）。
     */
    public const UPGRADE_STATUS = 'draft';

    /** @return array<string, array{version:int, purpose:string, nodes:list<array>, edges:list<array>, settings:array, note:string}> */
    private function upgrades(): array
    {
        $start = self::n('start', 'start', '开始');
        $end = self::n('end', 'end_pass', '通过');

        return [
            // 标准档入驻加平台审核节点（Y §4：种子 SW_STD_JOIN 自查即通过，标准档也要平台人工审核）
            'SW_STD_JOIN' => ['version' => 2, 'purpose' => 'onboard', 'nodes' => [$start, $this->agreement('伙伴合作协议'), $this->review('平台审核', 48), $end],
                'edges' => [self::e('start', 'agree'), self::e('agree', 'review'), self::e('review', 'end', 'pass')],
                'settings' => ['withdraw_rule' => 'before_payment'], 'note' => '加平台审核节点'],
        ];
    }

    /**
     * 追加种子新版本（幂等）。$status 只给测试覆盖两种状态用；正常部署走 UPGRADE_STATUS。
     * @return list<string> 本次追加了的「流程编码@版本」
     */
    public function applyUpgrades(?string $status = null): array
    {
        $status ??= self::UPGRADE_STATUS;
        $done = [];
        foreach ($this->upgrades() as $code => $u) {
            $flow = DB::table('pf_flows')->where('flow_code', $code)->first();
            if ($flow === null) {
                continue;
            }
            $max = (int) DB::table('pf_flow_versions')->where('flow_code', $code)->max('version');
            if ($max !== $u['version'] - 1 || DB::table('pf_flow_versions')->where('flow_code', $code)->where('status', 'draft')->exists()) {
                continue;
            }
            $graph = ['nodes' => $u['nodes'], 'edges' => $u['edges']];
            $purpose = (string) $flow->purpose;
            $issues = array_filter((new FlowValidator($purpose, $code))->validate($graph), static fn ($i) => $i['level'] === 'error' && $i['rule'] !== 'V9');
            if ($issues !== []) {
                throw new \RuntimeException("种子流程 {$code} v{$u['version']} 校验失败：".json_encode(array_values($issues), JSON_UNESCAPED_UNICODE));
            }
            $settings = FlowCompiler::settings($u['settings']);
            $row = [
                'flow_code' => $code, 'version' => $u['version'], 'graph_json' => json_encode($graph, JSON_UNESCAPED_UNICODE),
                'settings' => json_encode($settings, JSON_UNESCAPED_UNICODE), 'created_at' => now(), 'updated_at' => now(),
            ];
            if ($status === 'published') {
                $compiled = FlowCompiler::compile($code, $u['version'], $purpose, $graph, $settings);
                $row += ['status' => 'published', 'draft_key' => null, 'compiled_json' => json_encode($compiled, JSON_UNESCAPED_UNICODE),
                    'refs' => json_encode($compiled['refs'], JSON_UNESCAPED_UNICODE), 'checksum' => $compiled['checksum'], 'published_at' => now()];
            } else {
                // 草稿：同设计器「取草稿」的形状（draft_key = 流程编码，每个流程最多一份）；发布时由 DefinitionService::publish 编译
                $row += ['status' => 'draft', 'draft_key' => $code];
            }
            // 唯一键（flow_code, version）/ draft_key 兜住并发的两次 seed：后到的插不进去即视为已追加
            if (DB::table('pf_flow_versions')->insertOrIgnore($row) > 0) {
                $done[] = $code.'@'.$u['version'];
            }
        }

        return $done;
    }

    public static function n(string $id, string $type, string $name, array $config = []): array
    {
        return ['id' => $id, 'type' => $type, 'name' => $name, 'config' => $config];
    }

    public static function e(string $s, string $t, string $port = 'next'): array
    {
        return ['source' => $s, 'target' => $t, 'port' => $port];
    }

    public static function field(string $code, string $label, string $type = 'input_text', bool $required = true, array $options = []): array
    {
        $f = ['id' => $code, 'code' => $code, 'label' => $label, 'type' => $type, 'required' => $required];
        if ($options !== []) {
            $f['specialSettings'] = ['options' => array_map(static fn ($o) => ['label' => $o, 'value' => $o], $options)];
        }

        return $f;
    }

    public function review(string $name = '平台审核', float $sla = 48): array
    {
        return self::n('review', 'review', $name, ['post_code' => self::REVIEW_POST, 'mode' => 'any', 'sla_hours' => $sla, 'timeout_action' => 'escalate', 'opinion_required' => false]);
    }

    /** 缴费：入驻 / 续费 / 升级默认用 A 的身份订单（A 按套餐算年费 + 保证金差额），这里不配费用项 */
    public function pay(string $name): array
    {
        return self::n('pay', 'payment', $name, ['fee_source' => 'auto', 'expire_hours' => 72, 'pay_channels' => ['BALANCE', 'TRANSFER'], 'refund_policy' => 'to_cash']);
    }

    public function agreement(string $title): array
    {
        return self::n('agree', 'self_check', '确认合作协议', [
            'items' => [['key' => 'truthful', 'text' => '提交的资料真实有效', 'required' => true]],
            'agreement' => ['title' => $title, 'min_read_seconds' => 10],
        ]);
    }

    /** @return array<string, array{0:string,1:string,2:bool,3:list<array>,4:list<array>,5:array}> */
    private function flows(): array
    {
        $start = self::n('start', 'start', '开始');
        $end = self::n('end', 'end_pass', '通过');
        $homepage = self::n('act', 'action', '生成主页草稿', ['actions' => [['type' => 'homepage_draft']]]);
        $reason = self::n('reason', 'form', '填写原因', ['fields' => [self::field('reason', '原因', 'textarea')]]);
        $partnerProfile = self::n('profile', 'form', '填写合作伙伴资料', ['fields' => [
            self::field('industries', '主营行业', 'multi_select', true, ['制造业', '商贸零售', '建筑工程', '服务业', '政府与事业单位', '其他']),
            self::field('regions', '服务地区', 'input_text'),
            self::field('team_size', '团队规模（人）', 'number'),
            self::field('promotion_plan', '推广计划（目标客户、渠道等）', 'textarea', false),
            self::field('cases', '代表案例', 'textarea', false),
        ]]);
        $joinNotify = self::n('notify', 'notify', '通知申请人', ['to' => ['applicant'], 'title' => '合作伙伴申请已通过', 'content' => '恭喜，您已成为基础合作伙伴。推广有效组织达到 50 / 150 / 300 家后自动晋级成长 / 核心 / 战略合作伙伴。']);

        return [
            // V2 免费入驻（product/20 V6）：填资料 → 签合作协议 → 平台审核（审核岗任一人通过即可，至少 1 名审核人）→ 生成主页草稿 → 通知。不缴费
            self::JOIN_FLOW => ['合作伙伴免费入驻', 'onboard', true, [$start, $partnerProfile, $this->agreement('合作伙伴协议'), $this->review('平台审核', 48), $homepage, $joinNotify, $end],
                [self::e('start', 'profile'), self::e('profile', 'agree'), self::e('agree', 'review'), self::e('review', 'act', 'pass'), self::e('act', 'notify'), self::e('notify', 'end')],
                ['withdraw_rule' => 'any']],
            // 退出：在途委托 / 合作由 A 的退出结算义务（registerObligation）兜住，流程里只收原因并审核
            'EXIT_DEFAULT' => ['退出（默认）', 'exit', true, [$start, $reason, $this->review('平台审核退出', 72), $end],
                [self::e('start', 'reason'), self::e('reason', 'review'), self::e('review', 'end', 'pass')], ['withdraw_rule' => 'any']],
            'RENEW_DEFAULT' => ['续费（默认）', 'renew', true, [$start, $this->pay('缴纳续费'), $end],
                [self::e('start', 'pay'), self::e('pay', 'end', 'paid')], ['withdraw_rule' => 'any']],
            'UPGRADE_DEFAULT' => ['升级（默认）', 'upgrade', true, [$start, $this->review('平台审核升级', 48), $this->pay('补缴差价'), $end],
                [self::e('start', 'review'), self::e('review', 'pay', 'pass'), self::e('pay', 'end', 'paid')], ['withdraw_rule' => 'before_payment']],
            'DOWNGRADE_DEFAULT' => ['降级（默认）', 'downgrade', true, [$start, $reason, $this->review('平台审核降级', 48), $end],
                [self::e('start', 'reason'), self::e('reason', 'review'), self::e('review', 'end', 'pass')], ['withdraw_rule' => 'any']],
            'ADD_ROLE_DEFAULT' => ['加身份（默认）', 'add_role', true, [$start, $this->agreement('伙伴合作协议'), $this->review('平台审核', 48), $this->pay('缴纳年费与保证金'), $end],
                [self::e('start', 'agree'), self::e('agree', 'review'), self::e('review', 'pay', 'pass'), self::e('pay', 'end', 'paid')], ['withdraw_rule' => 'before_payment']],
            'REACTIVATE_DEFAULT' => ['恢复（默认）', 'reactivate', true, [$start, $reason, $this->review('平台审核恢复', 48), $end],
                [self::e('start', 'reason'), self::e('reason', 'review'), self::e('review', 'end', 'pass')], ['withdraw_rule' => 'any']],
            'PROFILE_CHANGE_DEFAULT' => ['资料变更（默认）', 'profile_change', true, [$start, self::n('profile', 'form', '填写变更后的资料', ['fields' => [
                self::field('field', '变更项', 'select', true, ['公司名称', '联系人', '服务地区', '主营行业', '其他']), self::field('value', '变更后内容', 'textarea'),
            ]]), self::n('files', 'upload', '上传证明材料', ['slots' => [['key' => 'proof', 'name' => '证明材料', 'required' => false, 'multiple' => true]]]),
                $this->review('平台审核变更', 48), $end],
                [self::e('start', 'profile'), self::e('profile', 'files'), self::e('files', 'review'), self::e('review', 'end', 'pass')], ['withdraw_rule' => 'any']],
        ];
    }
}
