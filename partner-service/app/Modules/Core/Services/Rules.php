<?php

namespace App\Modules\Core\Services;

/**
 * Core 的固定规则（不是配置）：状态枚举（Z14）、限制标记（Z14）、各状态 / 标记对能力的影响（P1 §6.1、§6.2、12 §7.2）、自然人硬约束（Z3）。
 * 其他模块要判断「能不能」请用 PartnerDirectory::can()，不要直接读这里。
 */
final class Rules
{
    public const STATUSES = ['APPLYING', 'ONBOARDING', 'ACTIVE', 'GRACE', 'SUSPENDED', 'DEACTIVATED', 'EXITING', 'EXITED', 'REJECTED', 'WITHDRAWN'];

    public const TERMINAL = ['EXITED', 'REJECTED', 'WITHDRAWN'];

    /** 权益生效的状态（租户资源加成 + p_* 权益） */
    public const ENTITLED = ['ACTIVE', 'GRACE'];

    /** 计入保证金应缴的状态（P1 §6.2） */
    public const DEPOSIT_COUNTED = ['ACTIVE', 'GRACE', 'SUSPENDED', 'DEACTIVATED'];

    /** 会让伙伴商品全部锁定的标记：人工打上、解除都要两个人（契约 61 §8） */
    public const DUAL_FLAGS = ['PLATFORM_FROZEN', 'EXPELLED'];

    public const FLAGS = ['PLATFORM_FROZEN', 'DEPOSIT_SHORTFALL', 'QUALIFICATION_EXPIRED', 'PENALTY_APPEALING', 'ARREARS', 'OUTREACH_BLOCKED', 'EXPELLED'];

    public const SUBJECT_TYPES = ['ENTERPRISE', 'INDIVIDUAL_BUSINESS', 'NATURAL_PERSON'];

    public const STAFF_ROLES = ['PARTNER_ADMIN', 'COOP_MANAGER', 'DELEGATE_STAFF', 'FINANCE'];

    /** 状态机合法跳转（P1 §6.1）。同状态的「续费 / 升级」不算状态跳转 */
    public const TRANSITIONS = [
        'APPLYING' => ['ONBOARDING', 'ACTIVE', 'WITHDRAWN', 'REJECTED'],
        'ONBOARDING' => ['ACTIVE', 'REJECTED', 'WITHDRAWN'],
        'ACTIVE' => ['GRACE', 'DEACTIVATED', 'EXITING'],
        'GRACE' => ['ACTIVE', 'SUSPENDED', 'EXITING'],
        'SUSPENDED' => ['ACTIVE', 'DEACTIVATED', 'EXITING'],
        'DEACTIVATED' => ['ACTIVE', 'EXITING'],
        'EXITING' => ['ACTIVE', 'EXITED'],
        'EXITED' => [],
        'REJECTED' => [],
        'WITHDRAWN' => [],
    ];

    /** 各状态下允许的能力；'*' = 角色类型勾选的全部 */
    public const STATUS_CAPS = [
        'APPLYING' => ['CAP_CONSOLE', 'CAP_HOMEPAGE'],
        'ONBOARDING' => ['CAP_CONSOLE', 'CAP_HOMEPAGE'],
        'ACTIVE' => ['*'],
        'GRACE' => ['*'],
        'SUSPENDED' => ['CAP_CONSOLE', 'CAP_HOMEPAGE'],
        'DEACTIVATED' => ['CAP_CONSOLE', 'CAP_HOMEPAGE'],
        'EXITING' => ['CAP_CONSOLE'],
    ];

    /** 「接新业务」类能力（被保证金不足、资质过期、欠费拦住的那些） */
    public const NEW_BUSINESS_CAPS = ['CAP_RECEIVE_COLLAB', 'CAP_OUTREACH_POOL', 'CAP_OUTREACH_SEARCH', 'CAP_TEMP_CHAT', 'CAP_COLLAB_MAIL', 'CAP_DELEGATE_BUILD', 'CAP_DELEGATE_DATA', 'CAP_DELEGATE_ADMIN', 'CAP_LIST_SOFTWARE', 'CAP_LIST_SERVICE', 'CAP_LIST_HARDWARE', 'CAP_LIST_HW_MODULE'];

    /**
     * 标记 → 被拦的能力；'*' = 除 CAP_CONSOLE 外全部。PENALTY_APPEALING 只做展示（资金冻结由 billing 处理）。
     *
     * @return list<string>
     */
    public static function flagBlocks(string $flag): array
    {
        return match ($flag) {
            'PLATFORM_FROZEN', 'EXPELLED' => ['*'],
            'DEPOSIT_SHORTFALL' => self::NEW_BUSINESS_CAPS,
            'QUALIFICATION_EXPIRED', 'ARREARS' => array_merge(['CAP_DIRECTORY'], self::NEW_BUSINESS_CAPS),
            'OUTREACH_BLOCKED' => ['CAP_OUTREACH_POOL', 'CAP_OUTREACH_SEARCH', 'CAP_COLLAB_MAIL'],
            default => [],
        };
    }

    /** Z3 / P1 §2.2：自然人主体只能有这两项 */
    public const NATURAL_PERSON_CAPS = ['CAP_CONSOLE', 'CAP_REFERRAL'];

    /** P1 §2.2：要求已认证企业的能力 */
    public const ENTERPRISE_ONLY_CAPS = ['CAP_DELEGATE_BUILD', 'CAP_DELEGATE_DATA', 'CAP_DELEGATE_ADMIN'];

    /** 主体概要状态（取「最好」的那个身份状态）的排序 */
    public const SUMMARY_ORDER = ['ACTIVE', 'GRACE', 'SUSPENDED', 'DEACTIVATED', 'EXITING', 'ONBOARDING', 'APPLYING', 'EXITED', 'REJECTED', 'WITHDRAWN'];

    public static function isTerminal(string $status): bool
    {
        return in_array($status, self::TERMINAL, true);
    }
}
