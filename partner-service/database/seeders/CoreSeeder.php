<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Core 种子（服务商体系 V2 · N1，product/20 §1、§2 V4/V5）。
 *
 * 能力字典（24 项，按 code 覆盖）、p_* 权益字典（按 key 覆盖）、通知模板（只补缺），以及 V2 的伙伴目录：
 *   - 角色类型只有一个：PARTNER「合作伙伴」，免费申请（不收年费 / 保证金 / 预存款，不要求先买套餐），企业 / 个体户可申请；
 *   - 四个等级 = 该角色下四个套餐（价格 0、永久有效、不自动续费）：PT_BASIC 基础 / PT_GROWTH 成长 / PT_CORE 核心 / PT_STRATEGIC 战略；
 *     只有基础档可以申请（入驻流程 PARTNER_JOIN），其余由等级引擎（TierEngine）按有效推广组织数自动换档或平台双审指定；
 *   - 等级配置 pt_tiers（门槛 0 / 50 / 150 / 300 家，首购 / 续费 / 官方应用分成见 TIERS）+ 版本快照 v1；
 *   - 等级权益表（委托 / 沙箱 / 名录 / 线索 / 上架配额）= 四个套餐的 pt_plan_entitlements，平台可在「合作等级与分成规则」页改；
 *     上架组合的两个键（p_market_bundles / p_market_joint_bundles）由 MarketListingSeeder 补。
 * 旧体系（SW_SP·SW_STD/CERT/GOLD、CHANNEL、HW_SP）：本种子不再创建；库里已有的一律下线（OFFLINE、不可申请、不可见），
 * 每次跑都检查，可重复执行（V5「种子替换、流程停用」）。旧数据整体清空用 partner:reset-demo。
 * 幂等：字典按 code 覆盖；角色 / 套餐 / 等级 / 权益只补缺，不覆盖平台在后台改过的配置。
 */
class CoreSeeder extends Seeder
{
    public const ROLE = 'PARTNER';

    /** 旧体系角色类型（V5 下线） */
    public const LEGACY_ROLES = ['SW_SP', 'CHANNEL', 'HW_SP'];

    /**
     * 等级（product/20 §1.2；比例为万分比）：[code, 名称, rank, 套餐 code, 门槛（有效推广组织数）, 首购, 续费, 官方专业收费应用]
     * 官方应用按等级 10 / 15 / 20 / 25（§1.3）。
     */
    public const TIERS = [
        ['BASIC', '基础合作伙伴', 1, 'PT_BASIC', 0, 1500, 1000, 1000],
        ['GROWTH', '成长合作伙伴', 2, 'PT_GROWTH', 50, 2500, 1500, 1500],
        ['CORE', '核心合作伙伴', 3, 'PT_CORE', 150, 3500, 2000, 2000],
        ['STRATEGIC', '战略合作伙伴', 4, 'PT_STRATEGIC', 300, 4000, 2500, 2500],
    ];

    /** 等级权益表（V4；基础档也能委托搭建，配额小）。key => [基础, 成长, 核心, 战略] */
    public const ENTITLEMENTS = [
        'p_directory_listed' => [1, 1, 1, 1],
        'p_directory_pin_weight' => [0, 5, 10, 15],
        'p_homepage_cases' => [3, 20, 50, 100],
        'p_concurrent_delegations' => [2, 10, 30, 50],
        'p_delegation_staff' => [3, 10, 30, 50],
        'p_delegation_max_days' => [30, 90, 180, 180],
        'p_sandbox_systems' => [1, 3, 5, 10],
        'p_demo_tenants' => [1, 3, 5, 10],
        'p_pool_monthly_claims' => [5, 20, 50, 80],
        'p_search_daily' => [10, 50, 120, 200],
        'p_outreach_daily' => [3, 10, 20, 30],
        'p_temp_chats' => [10, 30, 60, 100],
        'p_collab_mails_monthly' => [20, 100, 300, 500],
        'p_market_listings' => [3, 20, 50, 100],
        'p_support_level' => ['NORMAL', 'NORMAL', 'DEDICATED', 'DEDICATED'],
    ];

    public const CAPABILITIES = ['CAP_CONSOLE', 'CAP_HOMEPAGE', 'CAP_DIRECTORY', 'CAP_RECEIVE_COLLAB', 'CAP_OUTREACH_POOL', 'CAP_OUTREACH_SEARCH', 'CAP_TEMP_CHAT',
        'CAP_COLLAB_MAIL', 'CAP_DELEGATE_BUILD', 'CAP_DELEGATE_DATA', 'CAP_DEMO_TENANT', 'CAP_LIST_SOFTWARE', 'CAP_REFERRAL', 'CAP_SETTLEMENT'];

    public function run(): void
    {
        DB::transaction(function () {
            $this->capabilities();
            $this->entitlementKeys();
            $roleId = $this->roleType();
            $this->plans($roleId);
            $this->tiers();
            $this->retireLegacy();
            $this->templates();
        });
    }

    private function capabilities(): void
    {
        $listing = ['CAP_LIST_SOFTWARE', 'CAP_LIST_SERVICE', 'CAP_LIST_HARDWARE', 'CAP_LIST_HW_MODULE'];
        $outreach = ['CAP_RECEIVE_COLLAB', 'CAP_OUTREACH_POOL', 'CAP_OUTREACH_SEARCH'];
        // [code, 名称, 分组, 风险, 前置, 执行方, 期次, 自然人可用, 可选]
        $rows = [
            ['CAP_CONSOLE', '进入伙伴控台', 'BASE', 'LOW', null, 'P6', 'P1', true, true],
            ['CAP_HOMEPAGE', '维护伙伴主页', 'EXPOSURE', 'LOW', null, 'P3', 'P1', false, true],
            ['CAP_DIRECTORY', '进入服务商名录资格', 'EXPOSURE', 'LOW', ['any_of' => ['CAP_HOMEPAGE']], 'P3', 'P1', false, true],
            ['CAP_RECEIVE_COLLAB', '接收合作请求', 'MATCH', 'LOW', null, 'P3', 'P1', false, true],
            ['CAP_OUTREACH_POOL', '领取公海池 / 新客线索', 'MATCH', 'MID', null, 'P3', 'P1', false, true],
            ['CAP_OUTREACH_SEARCH', '搜索企业并发起意向联系', 'MATCH', 'MID', null, 'P3', 'P1', false, true],
            ['CAP_TEMP_CHAT', '与企业建立临时对话', 'MATCH', 'LOW', ['any_of' => $outreach], 'P3', 'P1', false, true],
            ['CAP_COLLAB_MAIL', '通过平台发合作邮件', 'MATCH', 'MID', ['any_of' => $outreach], 'P3', 'P1', false, true],
            ['CAP_DELEGATE_BUILD', '接受搭建委托', 'DELEGATION', 'HIGH', ['certified_company' => true], 'P5', 'P1', false, true],
            ['CAP_DELEGATE_DATA', '接受数据委托', 'DELEGATION', 'HIGH', ['certified_company' => true], 'P5', 'P1', false, true],
            ['CAP_DELEGATE_ADMIN', '接受管理类委托', 'DELEGATION', 'HIGH', ['any_of' => ['CAP_DELEGATE_BUILD'], 'certified_company' => true], 'P5', 'P2', false, true],
            ['CAP_DEMO_TENANT', '开演示 / 打样测试企业', 'BUILD', 'LOW', null, 'P5', 'P1', false, true],
            ['CAP_LIST_SOFTWARE', '上架软件商品', 'MARKET', 'MID', null, 'P6', 'MARKET', false, true],
            ['CAP_LIST_SERVICE', '上架服务商品', 'MARKET', 'MID', null, 'P6', 'MARKET2', false, true],
            // V2：硬件不做（product/20），三项硬件能力停用（字典保留，平台不能再勾选）
            ['CAP_LIST_HARDWARE', '上架硬件销售条目', 'MARKET', 'HIGH', null, 'P6', 'OFFLINE', false, false],
            ['CAP_LIST_HW_MODULE', '上架硬件接入模块、驱动', 'MARKET', 'MID', null, 'P6', 'OFFLINE', false, false],
            ['CAP_HW_MODEL_LIB', '维护硬件型号库', 'MARKET', 'MID', null, 'P6', 'OFFLINE', false, false],
            ['CAP_AFTER_SALES', '处理售后工单', 'SERVICE', 'LOW', ['any_of' => $listing], 'P6', 'MARKET', false, true],
            ['CAP_REFERRAL', '推广链接、客户报备', 'CHANNEL', 'MID', null, 'P3', 'P2', true, true],
            ['CAP_SUB_CHANNEL', '发展下级渠道（一级）', 'CHANNEL', 'HIGH', ['any_of' => ['CAP_REFERRAL']], '05', 'P3', false, true],
            ['CAP_RESELL_PLAN', '替客户购买平台套餐、资源包', 'CHANNEL', 'HIGH', null, 'billing', 'P2', false, true],
            ['CAP_SETTLEMENT', '查看结算单、申请结算', 'SETTLEMENT', 'MID', ['any_of' => array_merge($listing, ['CAP_REFERRAL', 'CAP_RESELL_PLAN'])], '05', 'P2', false, true],
            // 接入持牌分账（05 的 A2 模式）之前不可勾选
            ['CAP_INVOICE_ISSUE', '以自己名义给客户开票', 'SETTLEMENT', 'HIGH', ['any_of' => ['CAP_SETTLEMENT']], '05', 'P2', false, false],
            ['CAP_CERT_ENGINEER', '登记平台认证工程师', 'DELEGATION', 'LOW', ['any_of' => ['CAP_DELEGATE_BUILD', 'CAP_DELEGATE_DATA']], 'P5', 'P2', false, true],
        ];
        foreach ($rows as $i => [$code, $name, $group, $risk, $req, $exec, $phase, $np, $enabled]) {
            DB::table('pt_capabilities')->updateOrInsert(['code' => $code], [
                'name' => $name, 'group' => $group, 'risk_level' => $risk, 'system_requires' => $req === null ? null : json_encode($req),
                'executor' => $exec, 'phase' => $phase, 'natural_person_allowed' => $np, 'enabled' => $enabled, 'sort' => $i + 1,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    private function entitlementKeys(): void
    {
        $dlg = ['CAP_DELEGATE_BUILD', 'CAP_DELEGATE_DATA'];
        // [key, 名称, 类型, 单位, 需要的能力（满足其一）, 执行方, 枚举, 默认值]
        $rows = [
            ['p_directory_listed', '进入服务商名录', 'BOOL', null, ['CAP_DIRECTORY'], 'P3', null, '0'],
            ['p_directory_pin_weight', '名录付费排序加权（%，上限 15）', 'NUM', '%', ['CAP_DIRECTORY'], 'P3', null, '0'],
            ['p_directory_badge', '名录等级徽标', 'ENUM', null, ['CAP_DIRECTORY'], 'P3', ['NONE', 'GROWTH', 'CORE', 'STRATEGIC', 'CERT', 'GOLD'], 'NONE'],
            ['p_homepage_cases', '主页案例数', 'NUM', '个', ['CAP_HOMEPAGE'], 'P3', null, '3'],
            ['p_collab_response_hours', '合作请求答复时限（覆盖平台默认）', 'NUM', '小时', ['CAP_RECEIVE_COLLAB'], 'P3', null, '0'],
            // Z12：公海池与新客线索共用月度上限，替换 P1 的 p_pool_daily_claims
            ['p_pool_monthly_claims', '每月公海 / 新客线索领取上限', 'MONTHLY', '条', ['CAP_OUTREACH_POOL'], 'P3', null, '0'],
            ['p_search_daily', '每日搜索企业次数', 'DAILY', '次', ['CAP_OUTREACH_SEARCH'], 'P3', null, '0'],
            ['p_outreach_daily', '每日主动发起意向次数', 'DAILY', '次', ['CAP_OUTREACH_POOL', 'CAP_OUTREACH_SEARCH'], 'P3', null, '0'],
            ['p_temp_chats', '同时进行的临时对话数', 'STOCK', '个', ['CAP_TEMP_CHAT'], 'P3', null, '0'],
            ['p_collab_mails_monthly', '每月合作邮件数', 'MONTHLY', '封', ['CAP_COLLAB_MAIL'], 'P3', null, '0'],
            ['p_concurrent_delegations', '同时进行的委托数', 'STOCK', '个', $dlg, 'P5', null, '0'],
            ['p_delegation_staff', '可参与委托的员工数', 'STOCK', '人', $dlg, 'P5', null, '0'],
            ['p_delegation_max_days', '单次委托最长期限', 'NUM', '天', $dlg, 'P5', null, '30'],
            ['p_sandbox_systems', '每个委托的沙箱系统数', 'NUM', '个', ['CAP_DELEGATE_BUILD'], 'P5', null, '1'],
            ['p_demo_tenants', '演示企业数', 'STOCK', '个', ['CAP_DEMO_TENANT'], 'P5', null, '0'],
            ['p_market_listings', '上架商品数（软件 + 服务）', 'STOCK', '个', ['CAP_LIST_SOFTWARE', 'CAP_LIST_SERVICE'], 'P6', null, '0'],
            ['p_market_hw_listings', '上架硬件条目数', 'STOCK', '个', ['CAP_LIST_HARDWARE', 'CAP_LIST_HW_MODULE'], 'P6', null, '0'],
            ['p_commission_tier', '佣金比例档', 'ENUM', null, ['CAP_LIST_SOFTWARE', 'CAP_LIST_SERVICE', 'CAP_LIST_HARDWARE', 'CAP_LIST_HW_MODULE', 'CAP_REFERRAL'], 'P6', ['T1', 'T2', 'T3'], 'T1'],
            ['p_settlement_cycle', '结算周期档', 'ENUM', null, ['CAP_SETTLEMENT'], '05', ['MONTHLY', 'BIWEEKLY', 'WEEKLY'], 'MONTHLY'],
            ['p_support_level', '平台支持等级', 'ENUM', null, null, 'OPS', ['NORMAL', 'DEDICATED'], 'NORMAL'],
        ];
        foreach ($rows as $i => [$key, $name, $type, $unit, $caps, $exec, $enum, $def]) {
            DB::table('pt_entitlement_keys')->updateOrInsert(['key' => $key], [
                'name' => $name, 'type' => $type, 'unit' => $unit, 'required_caps' => $caps === null ? null : json_encode($caps),
                'executor' => $exec, 'enum_options' => $enum === null ? null : json_encode($enum), 'default_value' => $def, 'sort' => $i + 1,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        // Z12 的替换：老 key 若曾写入，删掉（还没上线过，不会有引用）
        DB::table('pt_entitlement_keys')->where('key', 'p_pool_daily_claims')->delete();
    }



    private function roleType(): int
    {
        $id = DB::table('pt_role_types')->where('code', self::ROLE)->value('id');
        if ($id !== null) {
            return (int) $id;
        }
        $id = DB::table('pt_role_types')->insertGetId([
            'code' => self::ROLE, 'name' => '合作伙伴', 'icon' => 'handshake',
            'description' => '免费申请：推广平台、为企业搭建与运维系统、上架应用。合作等级按真实有效推广组织数自动确定，等级越高分成比例与权益越高。',
            'subject_types' => json_encode(['ENTERPRISE', 'INDIVIDUAL_BUSINESS']),
            'qualifications' => json_encode(['ENTERPRISE' => ['BUSINESS_LICENSE'], 'INDIVIDUAL_BUSINESS' => ['BUSINESS_LICENSE']]),
            'self_apply' => true, 'status' => 'PUBLISHED', 'version' => 1, 'published_version' => 1,
            'default_threshold_code' => null, 'default_onboarding_flow_code' => FlowSeeder::JOIN_FLOW,
            'default_renew_flow_code' => null, 'default_upgrade_flow_code' => null, 'default_exit_flow_code' => 'EXIT_DEFAULT',
            'sort' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach (self::CAPABILITIES as $c) {
            DB::table('pt_role_type_capabilities')->insert(['role_type_id' => $id, 'version' => 1, 'capability_code' => $c]);
        }

        return (int) $id;
    }

    /** 四个等级套餐：价格 0（不建价格行 = 0）、保证金 / 预存款 0、period_months=0 表示永久有效（不到期、不续费） */
    private function plans(int $roleId): void
    {
        $keyTypes = DB::table('pt_entitlement_keys')->pluck('type', 'key')->all();
        foreach (self::TIERS as $i => [$tier, $name, $rank, $code]) {
            if (DB::table('pt_plans')->where('role_type_id', $roleId)->where('code', $code)->exists()) {
                continue;
            }
            $id = DB::table('pt_plans')->insertGetId([
                'role_type_id' => $roleId, 'code' => $code, 'name' => $name, 'tier_rank' => $rank, 'version' => 1, 'is_latest' => true, 'visible' => true,
                'applicable' => $rank === 1, 'period_months' => 0, 'grace_days' => 0, 'suspend_days' => 0, 'deactivated_hold_days' => 30,
                'deposit_wallet_code' => 'DEPOSIT', 'deposit_required_cents' => 0, 'prepay_required_cents' => 0,
                'threshold_code' => null, 'threshold_by_subject' => null,
                'onboarding_flow_code' => $rank === 1 ? FlowSeeder::JOIN_FLOW : null, 'renew_flow_code' => null, 'upgrade_flow_code' => null, 'exit_flow_code' => null,
                'gift_bundle_id' => null, 'exit_fee_refund' => 'NONE', 'auto_renew_default' => false,
                'description' => $rank === 1 ? '申请通过即为基础合作伙伴' : '有效推广组织数达到门槛后自动晋级，不能直接申请',
                'status' => 'PUBLISHED', 'created_at' => now(), 'updated_at' => now(),
            ]);
            foreach (self::ENTITLEMENTS as $key => $values) {
                $v = $values[$i];
                $enum = ($keyTypes[$key] ?? null) === 'ENUM';
                DB::table('pt_plan_entitlements')->insert(['plan_id' => $id, 'key' => $key, 'source' => 'PARTNER', 'value' => $enum ? 0 : (int) $v, 'value_str' => $enum ? (string) $v : null, 'combine_mode' => null]);
            }
        }
    }

    /** 等级配置 + v1 快照（只补缺：平台改过的门槛 / 比例不覆盖） */
    private function tiers(): void
    {
        foreach (self::TIERS as [$code, $name, $rank, $plan, $min, $first, $renew, $app]) {
            if (DB::table('pt_tiers')->where('code', $code)->exists()) {
                continue;
            }
            $row = ['code' => $code, 'name' => $name, 'rank' => $rank, 'plan_code' => $plan, 'min_effective_clients' => $min,
                'first_rate_bp' => $first, 'renew_rate_bp' => $renew, 'app_rate_bp' => $app, 'description' => null, 'version' => 1];
            DB::table('pt_tiers')->insert($row + ['created_at' => now(), 'updated_at' => now()]);
            $ents = DB::table('pt_plans as p')->join('pt_role_types as r', 'r.id', '=', 'p.role_type_id')->join('pt_plan_entitlements as e', 'e.plan_id', '=', 'p.id')
                ->where('r.code', self::ROLE)->where('p.code', $plan)->where('p.is_latest', true)->get(['e.key', 'e.value', 'e.value_str'])
                ->mapWithKeys(fn ($e) => [(string) $e->key => $e->value_str ?? (int) $e->value])->all();
            DB::table('pt_tier_versions')->insertOrIgnore(['tier_code' => $code, 'version' => 1, 'snapshot' => json_encode($row + ['entitlements' => $ents], JSON_UNESCAPED_UNICODE),
                'effective_from' => '2026-01-01 00:00:00', 'changed_by' => 0, 'reason' => '系统种子（product/20 §1.2）', 'created_at' => now()]);
        }
    }

    /** V5：旧角色 / 套餐下线（不删除：被引用过的配置只停用，P1 §6.5）。可重复执行 */
    private function retireLegacy(): void
    {
        $ids = DB::table('pt_role_types')->whereIn('code', self::LEGACY_ROLES)->pluck('id');
        if ($ids->isEmpty()) {
            return;
        }
        DB::table('pt_role_types')->whereIn('id', $ids)->where(fn ($q) => $q->where('status', '!=', 'OFFLINE')->orWhere('self_apply', true))
            ->update(['status' => 'OFFLINE', 'self_apply' => false, 'updated_at' => now()]);
        DB::table('pt_plans')->whereIn('role_type_id', $ids)->where(fn ($q) => $q->where('status', '!=', 'OFFLINE')->orWhere('applicable', true)->orWhere('visible', true))
            ->update(['status' => 'OFFLINE', 'applicable' => false, 'visible' => false, 'updated_at' => now()]);
    }

    private function templates(): void
    {
        $l = 'partner-center_memberships?id={membership_id}';
        $tierLink = 'partner-center_overview';
        $rows = [
            'membership.pay_required' => ['{role_name}待缴费', '你的「{role_name}·{plan_name}」申请已通过，请缴纳 {amount} 元完成入驻。', ['inbox', 'sms']],
            'membership.activated' => ['{role_name}已开通', '「{role_name}·{plan_name}」已开通，有效期：{expires_at}。', ['inbox']],
            'membership.expiring' => ['{role_name}将在 {days} 天后到期', '「{role_name}·{plan_name}」将于 {expires_at} 到期，请及时续费。', ['inbox', 'sms']],
            'membership.autopay_failed' => ['{role_name}自动续费失败', '自动续费没有扣款成功（{error}），请手动续费。', ['inbox']],
            'membership.renewed' => ['{role_name}已续费', '「{role_name}·{plan_name}」已续费，有效期至 {expires_at}。', ['inbox']],
            'membership.grace' => ['{role_name}已进入宽限期', '「{role_name}」已到期，宽限期至 {grace_ends_at}，期间权益保留，请尽快续费。', ['inbox', 'sms']],
            'membership.suspended' => ['{role_name}已暂停', '「{role_name}」宽限期结束未续费，已暂停：名录下架、不能接新合作和新委托。续费后立即恢复。', ['inbox', 'sms']],
            'membership.deactivated' => ['{role_name}已停用', '「{role_name}」已停用（{reason}）。', ['inbox', 'sms']],
            'membership.restored' => ['{role_name}已恢复', '「{role_name}」已恢复，有效期至 {expires_at}。', ['inbox', 'sms']],
            'membership.plan_changed' => ['{role_name}套餐已变更', '套餐已由「{from_plan}」变更为「{plan_name}」。', ['inbox']],
            'membership.deposit_required' => ['保证金不足，请补缴', '「{role_name}·{plan_name}」需要的保证金不足，请到钱包页补缴。', ['inbox', 'sms']],
            'membership.flag_on' => ['{role_name}被限制：{flag_name}', '原因：{reason}。', ['inbox', 'sms']],
            'membership.exiting' => ['{role_name}进入退出结算', '「{role_name}」进入退出结算（{reason}），请处理在途合作与委托。', ['inbox']],
            'membership.exited' => ['{role_name}已退出', '「{role_name}」已完成退出，相关款项按规则退回企业余额。', ['inbox']],
            // V2 合作等级（TierEngine）
            'tier.promoted' => ['合作等级已升级为「{tier_name}」', '过去 {window} 个月有效推广组织 {clients} 家，合作等级已升级为「{tier_name}」，新的分成比例与权益即时生效。', ['inbox', 'sms']],
            'tier.downgrade_notice' => ['合作等级将于 {effective_date} 调整', '月度复核：过去 {window} 个月有效推广组织 {clients} 家，未达到「{tier_name}」的门槛 {threshold} 家。{effective_date} 前达标则保持不变，否则调整为「{to_tier_name}」。', ['inbox', 'sms']],
            'tier.downgrade_cancelled' => ['合作等级保持「{tier_name}」', '有效推广组织已回到 {clients} 家，之前通知的等级调整已取消。', ['inbox']],
            'tier.downgraded' => ['合作等级已调整为「{tier_name}」', '宽限期满，过去 {window} 个月有效推广组织 {clients} 家，合作等级调整为「{tier_name}」。', ['inbox', 'sms']],
            'tier.assigned' => ['平台已调整你的合作等级', '平台将你的合作等级指定为「{tier_name}」。原因：{reason}', ['inbox']],
        ];
        foreach ($rows as $event => [$title, $content, $channels]) {
            if (! DB::table('pt_notify_templates')->where('event', $event)->exists()) {
                DB::table('pt_notify_templates')->insert(['event' => $event, 'title' => $title, 'content' => $content, 'link' => str_starts_with($event, 'tier.') ? $tierLink : $l, 'channels' => json_encode($channels), 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
    }
}
