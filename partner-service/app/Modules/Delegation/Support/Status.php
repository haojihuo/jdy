<?php

namespace App\Modules\Delegation\Support;

/**
 * 委托单状态机（P5 §4.2）。所有状态变化只走 DelegationService::transition()，它按这张表校验，非法跳转抛 STATE_CONFLICT。
 */
final class Status
{
    public const DRAFT = 'DRAFT';
    public const PENDING_ACCEPT = 'PENDING_ACCEPT';
    public const DECLINED = 'DECLINED';
    public const EXPIRED = 'EXPIRED';
    public const CANCELLED = 'CANCELLED';
    public const PREPARING = 'PREPARING';
    public const PREPARE_FAILED = 'PREPARE_FAILED';
    public const READY = 'READY';
    public const IN_PROGRESS = 'IN_PROGRESS';
    public const PAUSED = 'PAUSED';
    public const SUBMITTED = 'SUBMITTED';
    public const REJECTED = 'REJECTED';
    public const APPROVED = 'APPROVED';
    public const PUBLISHING = 'PUBLISHING';
    public const PUBLISHED = 'PUBLISHED';
    public const PUBLISH_FAILED = 'PUBLISH_FAILED';
    public const ACCEPTANCE = 'ACCEPTANCE';
    public const ROLLED_BACK = 'ROLLED_BACK';
    public const COMPLETED = 'COMPLETED';
    public const CLOSED = 'CLOSED';
    public const TERMINATED = 'TERMINATED';

    /** 合法跳转 */
    public const TRANSITIONS = [
        self::DRAFT => [self::PENDING_ACCEPT, self::CANCELLED],
        self::PENDING_ACCEPT => [self::DECLINED, self::EXPIRED, self::CANCELLED, self::PREPARING, self::READY, self::TERMINATED],
        self::PREPARING => [self::READY, self::PREPARE_FAILED, self::TERMINATED, self::PAUSED],
        self::PREPARE_FAILED => [self::PREPARING, self::TERMINATED],
        self::READY => [self::IN_PROGRESS, self::PAUSED, self::TERMINATED],
        self::IN_PROGRESS => [self::PAUSED, self::SUBMITTED, self::TERMINATED],
        self::PAUSED => [self::IN_PROGRESS, self::READY, self::PREPARING, self::SUBMITTED, self::REJECTED, self::TERMINATED],
        self::SUBMITTED => [self::IN_PROGRESS, self::REJECTED, self::APPROVED, self::ACCEPTANCE, self::PAUSED, self::TERMINATED],
        self::REJECTED => [self::IN_PROGRESS, self::PAUSED, self::TERMINATED],
        self::APPROVED => [self::PUBLISHING, self::TERMINATED],
        // TERMINATED：只给平台「卡在发布中」的双人终止用（W4，F §5 第 24 条）——发布任务已结束或超时后才放行，见 DelegationService::forceTerminatePublishing
        self::PUBLISHING => [self::PUBLISHED, self::PUBLISH_FAILED, self::TERMINATED],
        self::PUBLISH_FAILED => [self::APPROVED, self::TERMINATED],
        self::PUBLISHED => [self::ACCEPTANCE, self::TERMINATED],
        self::ACCEPTANCE => [self::ROLLED_BACK, self::COMPLETED, self::TERMINATED],
        self::ROLLED_BACK => [self::IN_PROGRESS, self::TERMINATED],
        self::COMPLETED => [self::CLOSED],
        self::CANCELLED => [], self::DECLINED => [], self::EXPIRED => [], self::TERMINATED => [], self::CLOSED => [],
    ];

    /** 终态：权限全部回收，不再有任何授权 */
    public const FINAL = [self::CANCELLED, self::DECLINED, self::EXPIRED, self::TERMINATED, self::CLOSED, self::COMPLETED];

    /** 伙伴员工可以拿委托 token 干活的状态（进入生产做数据 / 进入沙箱搭建） */
    public const PARTNER_WORKING = [self::READY, self::IN_PROGRESS, self::REJECTED, self::ROLLED_BACK];

    /** 客户审核人可进沙箱试填的状态 */
    public const REVIEWER_PREVIEW = [self::SUBMITTED, self::APPROVED, self::PUBLISH_FAILED, self::PUBLISHED, self::ACCEPTANCE];

    /** 「在途」（伙伴退出时要登记义务、占同时委托数） */
    public const OPEN = [self::PREPARING, self::PREPARE_FAILED, self::READY, self::IN_PROGRESS, self::PAUSED, self::SUBMITTED, self::REJECTED,
        self::APPROVED, self::PUBLISHING, self::PUBLISHED, self::PUBLISH_FAILED, self::ACCEPTANCE, self::ROLLED_BACK];

    /** 客户可以「终止 / 收回权限」的状态 */
    public const TERMINABLE = [self::PREPARING, self::PREPARE_FAILED, self::READY, self::IN_PROGRESS, self::PAUSED, self::SUBMITTED,
        self::REJECTED, self::APPROVED, self::PUBLISH_FAILED, self::ROLLED_BACK];

    /** 客户可以暂停的状态 */
    public const PAUSABLE = [self::PREPARING, self::READY, self::IN_PROGRESS, self::SUBMITTED, self::REJECTED];

    /** 数据变更可回滚的状态（另：终止后 14 天内） */
    public const DATA_ROLLBACK = [self::IN_PROGRESS, self::PAUSED, self::SUBMITTED, self::REJECTED, self::APPROVED, self::PUBLISHING,
        self::PUBLISHED, self::PUBLISH_FAILED, self::ACCEPTANCE, self::ROLLED_BACK, self::READY];

    /** 平台可直接（单人）终止的状态；PUBLISHING 不在内，要走双人的「终止卡住的发布」 */
    public const PLATFORM_TERMINABLE = [self::PENDING_ACCEPT, self::PREPARING, self::PREPARE_FAILED, self::READY, self::IN_PROGRESS, self::PAUSED,
        self::SUBMITTED, self::REJECTED, self::APPROVED, self::PUBLISH_FAILED, self::ROLLED_BACK, self::PUBLISHED, self::ACCEPTANCE];

    public static function can(string $from, string $to): bool
    {
        return in_array($to, self::TRANSITIONS[$from] ?? [], true);
    }

    public static function isFinal(string $s): bool
    {
        return in_array($s, self::FINAL, true);
    }
}
