<?php

namespace App\Modules\Score\Support;

/**
 * 种子默认值（P4 §1.4/§1.5/§3.2/§4，12 §8.5，Z9/Z13）。平台后台全部可改；这里只是第一次 seed 和「缺键兜底」用。
 */
final class Defaults
{
    /** 全局设置（ps_settings） */
    public static function settings(): array
    {
        return [
            // Z9：影子期（默认 90 天，可 0）。起点 = 第一次 seed 的时间（ScoreSeeder 写 shadow_started_at）
            'shadow_days' => 90,
            'shadow_started_at' => null,
            // D8：各用途逐项启停；effects = 分数触发的处罚规则总开关
            'uses' => ['directory' => true, 'pool' => true, 'search' => true, 'renewal_discount' => true, 'deposit_link' => true, 'effects' => true],
            'directory_min_score' => 60,   // Z13
            'search_min_score' => 70,      // Z13
            // Z12：每月公海 / 新客线索领取上限的评分档上限（实际 = min(套餐权益, 本值)）；P4 的「周」×4 换成月
            'pool_band_caps' => ['S' => 80, 'A' => 40, 'B' => 20, 'C' => 8, 'D' => 0],
            'renewal_discount' => ['S' => 90, 'A' => 95],
            // 12 §7.2：违约账单申诉期与扣款顺序
            'penalty_appeal_days' => 7,
            'penalty_deduct_order' => ['CASH', 'DEPOSIT'],
            // P4 §5.3：受理 2 / 申辩 5 / 裁定 10 个工作日；申诉 7 天；复核 5 个工作日
            'complaint_sla' => ['accept_wd' => 2, 'defense_wd' => 5, 'ruling_wd' => 10, 'appeal_days' => 7, 'review_wd' => 5],
            'review_window_days' => 30,
            'model_buffer_days' => 30,     // P4 §2.3：新版本生效 30 天内降档效果只提醒
        ];
    }

    /** 指标定义的简写：code, name, weight, agg, fact, scale, good, bad, x_good, n_min, unit, window */
    private static function ind(string $code, string $name, float $w, string $agg, ?string $fact, string $scale, ?float $good, ?float $bad, ?float $xGood, int $nMin, ?string $unit = null, ?int $window = null): array
    {
        return ['code' => $code, 'name' => $name, 'weight' => $w, 'enabled' => true, 'agg' => $agg, 'fact' => $fact, 'scale' => $scale,
            'good' => $good, 'bad' => $bad, 'x_good' => $xGood, 'n_min' => $nMin, 'unit' => $unit, 'window_days' => $window];
    }

    /** 默认模型配置（软件服务商 isv/si）；$variant = SW / CHANNEL / HW 只调维度权重（P4 §2.2） */
    public static function modelConfig(string $variant = 'SW'): array
    {
        $w = match ($variant) {
            'CHANNEL' => ['D1' => 20, 'D2' => 0, 'D3' => 25, 'D4' => 30, 'D5' => 20, 'D6' => 0, 'D7' => 5],
            'HW' => ['D1' => 20, 'D2' => 25, 'D3' => 20, 'D4' => 10, 'D5' => 20, 'D6' => 0, 'D7' => 5],
            default => ['D1' => 15, 'D2' => 25, 'D3' => 20, 'D4' => 15, 'D5' => 15, 'D6' => 5, 'D7' => 5],
        };
        $dims = [
            ['code' => 'D1', 'name' => '响应', 'window_days' => 90, 'indicators' => [
                self::ind('r1', '合作请求按时答复率', 40, 'AVG', 'RESP_ONTIME', 'LINEAR', 95, 60, null, 5, '%'),
                self::ind('r2', '合作请求答复时长中位数', 20, 'MEDIAN', 'RESP_MINUTES', 'LINEAR', 120, 2880, null, 5, '分钟'),
                self::ind('r3', '对话首次响应时长中位数', 25, 'MEDIAN', 'CHAT_FIRST_REPLY', 'LINEAR', 30, 480, null, 5, '分钟'),
                self::ind('r4', '委托确认时长中位数', 15, 'MEDIAN', 'DELEG_CONFIRM_MIN', 'LINEAR', 240, 4320, null, 3, '分钟'),
            ]],
            ['code' => 'D2', 'name' => '服务交付', 'window_days' => 90, 'indicators' => [
                self::ind('s1', '委托按时完成率', 30, 'AVG', 'DELEG_ONTIME', 'LINEAR', 95, 60, null, 3, '%'),
                self::ind('s2', '企业审核一次通过率', 25, 'AVG', 'DELEG_FIRST_PASS', 'LINEAR', 90, 50, null, 3, '%'),
                self::ind('s3', '平均驳回次数', 10, 'AVG', 'DELEG_REJECTS', 'LINEAR', 0.2, 2, null, 3, '次'),
                self::ind('s4', '交付后 30 天使用度', 35, 'AVG', 'DELEG_USAGE', 'LINEAR', 80, 10, null, 2, '分'),
            ]],
            ['code' => 'D3', 'name' => '客户满意', 'window_days' => 365, 'indicators' => [
                self::ind('c1', '评价星级（贝叶斯）', 45, 'REVIEW_BAYES', null, 'LINEAR', 4.8, 3.0, null, 0, '星'),
                self::ind('c2', '差评率', 15, 'AVG', 'REVIEW_LOW', 'LINEAR', 0, 20, null, 5, '%'),
                self::ind('c3', '续约/复购率', 25, 'AVG', 'COOP_RENEW', 'LINEAR', 70, 20, null, 3, '%', 180),
                self::ind('c4', '客户流失率', 15, 'AVG', 'COOP_CHURN', 'LINEAR', 0, 30, null, 3, '%', 180),
            ]],
            ['code' => 'D4', 'name' => '活跃与平台使用', 'window_days' => 90, 'indicators' => [
                self::ind('a1', '有效活跃天比', 15, 'ACTIVE_DAYS', null, 'LINEAR', 60, 10, null, 5, '%'),
                self::ind('a2', '平台搭建量', 25, 'COUNT', 'BUILD_PUBLISHED', 'LOG', null, null, 50, 3, '个'),
                self::ind('a3', '有效服务客户数', 30, 'EFFECTIVE_CLIENTS', null, 'LOG', null, null, 20, 3, '家'),
                self::ind('a4', '带来的付费转化', $variant === 'CHANNEL' ? 60 : 30, 'SUM', 'PAID_CONVERSION', 'LOG', null, null, 50000, 3, '元'),
            ]],
            ['code' => 'D5', 'name' => '合规与信用', 'window_days' => 365, 'indicators' => [
                self::ind('g1', '成立投诉率', 35, 'COMPLAINT_RATE', null, 'LINEAR', 0, 20, null, 5, '%'),
                self::ind('g2', '违规记录', 15, 'VIOLATIONS', null, 'RAW', null, null, null, 3, '分'),
                self::ind('g3', '年费按时', 20, 'LATEST', 'FEE_STATUS', 'RAW', null, null, null, 1, '分'),
                self::ind('g4', '保证金足额', 20, 'LATEST', 'DEPOSIT_STATUS', 'RAW', null, null, null, 1, '分'),
                self::ind('g5', '资质有效', 10, 'LATEST', 'CERT_STATUS', 'RAW', null, null, null, 1, '分'),
            ]],
            // 应用市场未接入前「不适用」：enabled=false，权重自动摊给其他维度
            ['code' => 'D6', 'name' => '生态贡献', 'window_days' => 90, 'enabled_default' => false, 'indicators' => [
                self::ind('e1', '在售商品数', 50, 'LATEST', 'MARKET_LISTED_COUNT', 'LOG', null, null, 10, 1, '个'),
                self::ind('e3', '商品销量', 50, 'COUNT', 'MARKET_ORDER', 'LOG', null, null, 100, 3, '单'),
            ]],
            ['code' => 'D7', 'name' => '资历', 'window_days' => 3650, 'indicators' => [
                self::ind('q1', '入驻时长', 50, 'TENURE', null, 'LINEAR', 24, 0, null, 6, '月'),
                self::ind('q2', '资质认证数', 50, 'COUNT', 'CERT_ADDED', 'LOG', null, null, 5, 2, '个'),
            ]],
        ];
        foreach ($dims as &$d) {
            $d['weight'] = $w[$d['code']];
            $d['enabled'] = ($d['enabled_default'] ?? true) && $w[$d['code']] > 0;
            unset($d['enabled_default']);
        }

        return [
            'prior' => 70, 'initial' => 70, 'b_max' => 10, 'protect_days' => 90,
            'protect_exit' => ['clients' => 5, 'reviews' => 3],
            'bands' => ['S' => 90, 'A' => 80, 'B' => 70, 'C' => 60],
            'star_prior_c' => 5, 'star_prior_m' => 4.5,
            'dims' => $dims,
        ];
    }

    /** 事件奖惩默认表（P4 §1.5 + 12 §7.2「违约账单」可配置事件）。trigger_event 里的「合成名」由 EventIngest 生成 */
    public static function eventTypes(): array
    {
        $e = static fn (string $code, string $name, ?string $trigger, float $pts, int $full, int $decay, ?float $cap = null, bool $appealable = true, bool $incident = false, string $scope = 'ROLE', bool $enabled = true) => [
            'code' => $code, 'name' => $name, 'trigger_event' => $trigger, 'points' => $pts, 'full_days' => $full, 'decay_days' => $decay,
            'cap_30d' => $cap, 'scope' => $scope, 'appealable' => $appealable, 'incident_exempt' => $incident, 'enabled' => $enabled,
        ];

        return [
            $e('RESP_OVERDUE', '合作请求答复超时', 'coop.response_overdue', -2, 30, 60, 10, true, true),
            $e('RESP_EXPIRED', '超时未答复到自动关闭', 'coop.request_expired', -3, 30, 60, 12, true, true),
            $e('LEAD_OVERDUE', '新客线索超时未联系', 'lead.first_contact_overdue', -2, 30, 60, 10, true, true),
            $e('LEAD_UNFOLLOWED', '领取线索未跟进', 'lead.claim_unfollowed', -1, 30, 60, 5, true, true),
            $e('DELEG_ACCEPT_EXPIRED', '委托超时未接受', 'delegation.accept_expired', -1, 30, 60, 5, true, true),
            $e('DELEG_OVERDUE', '委托逾期未交付', 'delegation.delivery_overdue|delegation.overdue', -2, 60, 90, 10, true, true),
            $e('DELEG_REJECT_3', '同一委托被驳回第 3 次', 'delegation.rejected_3', -2, 60, 90),
            $e('COOP_FAULT', '合作争议裁定伙伴责任', 'coop.dispute_partner_fault', -3, 90, 90),
            $e('REPORT_UPHELD', '被举报查实（D 举报处理结果 DEDUCT）', 'report.upheld', -3, 90, 90),
            // D：会话里伙伴累计发联系方式达阈值即发 chat.contact_leak_suspected；只是「疑似」，默认小额、可申诉、30 天封顶
            $e('CONTACT_LEAK', '疑似私下引流（合作前发联系方式）', 'chat.contact_leak_suspected', -1, 30, 60, 3),
            $e('COMPLAINT_MINOR', '轻微投诉成立', null, -3, 90, 90),
            $e('COMPLAINT_GENERAL', '一般投诉成立', null, -8, 180, 180),
            $e('COMPLAINT_SEVERE', '严重投诉成立', null, -20, 365, 365, null, true, false, 'PARTNER'),
            $e('VIOLATION_GENERAL', '一般违规', null, -10, 180, 180),
            $e('VIOLATION_SEVERE', '严重违规', null, -30, 365, 365, null, true, false, 'PARTNER'),
            $e('FEE_OVERDUE', '年费逾期', 'partner.fee.overdue', -5, 90, 90, null, false),
            $e('DEPOSIT_DEDUCTED', '保证金被扣', null, 0, 0, 0, null, false, false, 'ROLE', false),
            $e('PENALTY_BILL', '违约账单执行', 'penalty.executed', -5, 180, 180),
            $e('MARKET_LISTED', '应用市场商品上架', 'market.product.listed', 1, 90, 90, 3, false),
            $e('MARKET_FEATURED', '商品被评为精选', 'market.product.featured', 3, 180, 180, null, false),
            // MB（应用市场 M2 §6.2 事件 3–16）：分值只是建议初值，平台可在模型里改。带 .xxx 后缀的是 EventIngest 按载荷合成的触发名
            $e('MARKET_FORCE_DELISTED', '商品被平台强制下架（一般）', 'market.product.force_delisted.general', -5, 180, 180),
            $e('MARKET_FORCE_DELISTED_SEVERE', '商品被平台强制下架（严重）', 'market.product.force_delisted.severe', -15, 365, 365, null, true, false, 'PARTNER'),
            $e('MARKET_REVIEW_SECURITY', '上架审核因安全问题驳回', 'market.review.rejected.security', -3, 90, 90, 9),
            $e('MARKET_PLAGIARISM', '抄袭经裁定成立', 'market.plagiarism.confirmed', -15, 365, 365, null, true, false, 'PARTNER'),
            $e('MARKET_REFUND_QUALITY', '质量原因退款', 'market.refund.quality', -1, 90, 90, 5),
            $e('MARKET_REFUND_RATE', '质量退款率超阈值', 'market.refund_rate.exceeded', -3, 90, 90, 6, true, true),
            $e('MARKET_INSTALL_FAILED', '安装失败率超阈值', 'market.install.failed_rate.exceeded', -2, 90, 90, 6, true, true),
            $e('MARKET_VERSION_RELEASED', '新版本过审（持续维护）', 'market.version.released', 0.5, 90, 90, 2, false),
            $e('MARKET_QA_TIMEOUT', '买家提问 48 小时未答', 'market.qa.response_timeout', -0.5, 30, 60, 3, true, true),
            $e('MARKET_MILESTONE_OVERDUE', '服务里程碑逾期', 'market.service.milestone_overdue', -2, 60, 90, 10, true, true),
            $e('MARKET_SERVICE_ACCEPTED', '服务里程碑一次验收通过', 'market.service.accepted', 0.5, 90, 90, 2, false),
            $e('MARKET_COMPLAINT_UPHELD', '市场投诉裁定成立', 'market.complaint.upheld', -8, 180, 180),
            $e('MARKET_PRICE_VIOLATION', '恶意差价 / 虚标原价经裁定成立', 'market.price.violation', -5, 180, 180),
            $e('CERT_ADDED', '新增平台认证工程师', 'partner.engineer.certified', 1, 180, 180, 3, false),
            $e('CASE_PUBLISHED', '优秀案例被收录', null, 2, 180, 180, 4, false),
            $e('PRAISE', '企业表扬', 'review.praise', 0.5, 90, 90, 2, false),
            $e('MANUAL_ADJUST', '平台手工调整', null, 0, 90, 90),
            // PR（服务商推广）：扫码注册的新企业绑定到服务商。小额加分、30 天封顶，防刷；不可申诉（加分项）。已有模型用 partner:referral-score-event-types 补
            $e('REFERRAL_BOUND', '推广带来新企业（扫码绑定）', 'referral.bound', 0.5, 90, 90, 2, false),
        ];
    }

    /** 处罚规则：Z9 种子全部 CONFIRM */
    public static function penaltyRules(): array
    {
        $r = static fn (string $code, string $name, string $desc, array $trigger, string $action, ?string $flag, bool $expel = false, bool $shadowExempt = false) => [
            'code' => $code, 'name' => $name, 'description' => $desc, 'trigger' => $trigger, 'action' => $action, 'flag' => $flag,
            'expel' => $expel, 'mode' => 'CONFIRM', 'shadow_exempt' => $shadowExempt, 'enabled' => true,
        ];

        return [
            $r('SCORE_RESTRICT', '分数 D 档限制', 'D 档连续 30 天：停公海领取与主动搜索（限制主动联系）', ['kind' => 'BAND', 'band' => 'D', 'days' => 30], 'SET_FLAG', 'OUTREACH_BLOCKED'),
            $r('SCORE_FREEZE', '低分暂停', '总分 < 50 连续 30 天：平台冻结', ['kind' => 'BELOW', 'below' => 50, 'days' => 30], 'SET_FLAG', 'PLATFORM_FROZEN'),
            $r('SCORE_EXPEL_REVIEW', '低分清退评审', '总分 < 40：进入清退评审（确认后需第二人复核）', ['kind' => 'BELOW', 'below' => 40, 'days' => 1], 'FORCE_EXIT', null, true),
            $r('SCORE_RESTORE', '恢复', '限制中回到 C 档以上连续 14 天：解除限制主动联系', ['kind' => 'RECOVER', 'band' => 'C', 'days' => 14], 'CLEAR_FLAG', 'OUTREACH_BLOCKED'),
            $r('COMPLAINT_RESTRICT', '投诉处罚：限制', '投诉裁定附带「限制」，终局后执行', ['kind' => 'EVENT', 'event' => 'RESTRICT'], 'SET_FLAG', 'OUTREACH_BLOCKED', false, true),
            $r('COMPLAINT_FREEZE', '投诉处罚：冻结', '投诉裁定附带「冻结」，终局后执行', ['kind' => 'EVENT', 'event' => 'FREEZE'], 'SET_FLAG', 'PLATFORM_FROZEN', false, true),
            $r('COMPLAINT_EXPEL', '投诉处罚：清退评审', '严重投诉 / 严重违规成立，终局后进入清退评审（需第二人复核）', ['kind' => 'EVENT', 'event' => 'EXPEL_REVIEW'], 'FORCE_EXIT', null, true, true),
        ];
    }

    /** 标签：12 §8.5 的四个种子 + 系统标签「整改中」 */
    public static function tagDefs(): array
    {
        return [
            ['code' => 'NEW', 'name' => '新晋伙伴', 'kind' => 'RULE', 'visibility' => 'PUBLIC', 'priority' => 10, 'color' => '#409eff', 'revoke_after_days' => 0,
                'rule' => ['op' => 'AND', 'conds' => [['field' => 'days_since_active', 'cmp' => '<=', 'value' => 90]]], 'description' => '入驻 90 天内'],
            ['code' => 'QUALITY', 'name' => '优质伙伴', 'kind' => 'RULE', 'visibility' => 'PUBLIC', 'priority' => 50, 'color' => '#67c23a', 'revoke_after_days' => 14,
                'rule' => ['op' => 'AND', 'conds' => [
                    ['field' => 'total', 'cmp' => '>=', 'value' => 85],
                    ['field' => 'counts.complaints_upheld_90d', 'cmp' => '=', 'value' => 0],
                    ['field' => 'counts.effective_clients', 'cmp' => '>=', 'value' => 5],
                ]], 'description' => '≥ 85 分且 90 天无成立投诉且服务客户 ≥ 5'],
            ['code' => 'FAST', 'name' => '响应迅速', 'kind' => 'RULE', 'visibility' => 'PUBLIC', 'priority' => 40, 'color' => '#e6a23c', 'revoke_after_days' => 7,
                'rule' => ['op' => 'AND', 'conds' => [
                    ['field' => 'ind_raw.r2', 'cmp' => '<=', 'value' => 240],
                    ['field' => 'ind_n.r2', 'cmp' => '>=', 'value' => 5],
                ]], 'description' => '合作请求答复时长中位数 ≤ 4 小时（样本 ≥ 5）'],
            ['code' => 'GOLD', 'name' => '核心伙伴', 'kind' => 'RULE', 'visibility' => 'PUBLIC', 'priority' => 100, 'color' => '#d4a017', 'revoke_after_days' => 14,
                'rule' => ['op' => 'AND', 'conds' => [
                    // V2：核心 / 战略合作伙伴（SW_GOLD 为旧体系档位，已下线）
                    ['field' => 'plan_code', 'cmp' => 'in', 'value' => ['PT_CORE', 'PT_STRATEGIC', 'SW_GOLD']],
                    ['field' => 'total', 'cmp' => '>=', 'value' => 80],
                ]], 'description' => '核心 / 战略合作伙伴且 ≥ 80 分'],
            ['code' => 'RECTIFYING', 'name' => '整改中', 'kind' => 'SYSTEM', 'visibility' => 'PARTNER', 'priority' => 0, 'color' => '#f56c6c', 'revoke_after_days' => 0,
                'rule' => ['op' => 'AND', 'conds' => [['field' => 'flags', 'cmp' => 'in', 'value' => ['OUTREACH_BLOCKED']]]], 'description' => '被限制主动联系期间（仅伙伴本人和平台可见）'],
        ];
    }
}
