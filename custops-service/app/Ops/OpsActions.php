<?php

namespace App\Ops;

use App\Support\CustopsException;
use Illuminate\Support\Facades\Validator;

/**
 * 客户运维动作字典（Y2；契约 24 F2 / F4，A2 §3.4，07 §2.4）。每个动作：
 *   perm     F2 权限点（ops:<模块>:<资源>:<动作>），Y1 发布 Y1-权限点.md 后对齐
 *   level    按 Y1-权限点.md（本包 9 个动作全是 L3：要 F4 二次验证）
 *   reason   一律必填；review 一律双人（发起人 ≠ 复核人，A2 §3.4 边界②）
 *   notify   执行成功后是否站内信通知客户超管
 *   service  执行落到哪个服务（改版本 / 延期 / 赠送 / 冻结只走 billing，不碰上游 company_subscriptions）
 */
final class OpsActions
{
    /** 复核（并执行）运维单；Y1-权限点.md §2 g-customer */
    public const APPROVE_PERM = 'ops:customer:ops-request:approve';

    public const VIEW_PERM = 'ops:customer:ops-request:view';

    /**
     * 键 = 网关路径里的动作（POST platform/customer-center/ops-requests/{action}，Y1 §4.3 预登记）。
     * perm / level 与 Y1-权限点.md §2 一致（全部 L3：发起与复核都要 2FA 凭证，且发起人 ≠ 复核人）。
     *
     * @var array<string, array{label: string, perm: string, level: string, service: string, notify: bool, effect: string}>
     */
    public const DEFS = [
        'recover-system' => ['label' => '找回已删除的系统', 'perm' => 'ops:customer:system-trash:edit', 'level' => 'L3', 'service' => 'company', 'notify' => true,
            'effect' => '通过后系统回到这家企业的「已关闭」列表，数据、权限和删除前一样；由企业自己点恢复后才能使用。放不下（系统数、记录数、附件空间超上限）会执行失败。'],
        'extend-system-trash' => ['label' => '延长留底', 'perm' => 'ops:customer:system-trash:edit', 'level' => 'L3', 'service' => 'company', 'notify' => false,
            'effect' => '通过后在原到期日上顺延；已经过期还没清理的从今天算起。'],
        'suspend' => ['label' => '暂停企业', 'perm' => 'ops:customer:status:edit', 'level' => 'L3', 'service' => 'company', 'notify' => true,
            'effect' => '通过后立即暂停企业：所有成员被强制下线、不能再登录，直到恢复。'],
        'resume' => ['label' => '恢复企业', 'perm' => 'ops:customer:status:edit', 'level' => 'L3', 'service' => 'company', 'notify' => true,
            'effect' => '通过后立即恢复为正常状态，成员可重新登录（已注销的企业不能在这里恢复）。'],
        'freeze' => ['label' => '冻结计费', 'perm' => 'ops:customer:freeze:edit', 'level' => 'L3', 'service' => 'billing', 'notify' => true,
            'effect' => '通过后立即冻结钱包自动扣费 / 停止超额续用（按所选范围），直到解冻。'],
        'unfreeze' => ['label' => '解冻计费', 'perm' => 'ops:customer:freeze:edit', 'level' => 'L3', 'service' => 'billing', 'notify' => true,
            'effect' => '通过后立即恢复自动扣费 / 超额续用（按所选范围）。'],
        'extend' => ['label' => '延期订阅', 'perm' => 'ops:customer:extend:edit', 'level' => 'L3', 'service' => 'billing', 'notify' => true,
            'effect' => '通过后在当前到期日（已过期则从今天）基础上顺延，版本不变。'],
        'gift' => ['label' => '赠送', 'perm' => 'ops:customer:gift:create', 'level' => 'L3', 'service' => 'billing', 'notify' => true,
            'effect' => '通过后立即到账：点数 / 额度进赠送包，资源包按包定义发放，天数顺延订阅到期日。'],
        'change-edition' => ['label' => '改版本', 'perm' => 'ops:customer:subscription:edit', 'level' => 'L3', 'service' => 'billing', 'notify' => true,
            'effect' => '通过后立即改为所选版本（只改 billing 订阅，再由 billing 回写上游），已付款的到期降级会保留。'],
        'revoke-partner' => ['label' => '撤销服务商授权', 'perm' => 'ops:customer:partner-grant:delete', 'level' => 'L3', 'service' => 'partner', 'notify' => true,
            'effect' => '通过后立即终止这张委托单：服务商失去对该企业的协助权限，名下会话失效。'],
        'reset-admin' => ['label' => '重置超管（发送重置链接）', 'perm' => 'ops:customer:admin-reset:sensitive', 'level' => 'L3', 'service' => 'notify', 'notify' => false,
            'effect' => '通过后只给企业超管发一条站内信，附「找回密码」入口，由超管本人用绑定手机号验证后自设新密码；平台不设置、不知道任何密码。'],
        // 到期与数据释放（契约 product/67）
        'release-extend' => ['label' => '推迟到期处理日期', 'perm' => 'ops:customer:data-release:edit', 'level' => 'L3', 'service' => 'billing', 'notify' => true,
            'effect' => '通过后，这家企业的停用日（或数据保留截止日）往后推，只会变晚。'],
        'release-pause' => ['label' => '暂停到期处理', 'perm' => 'ops:customer:data-release:edit', 'level' => 'L3', 'service' => 'billing', 'notify' => false,
            'effect' => '通过后，这家企业不再自动停用，也不会进清除名单，直到取消暂停。'],
        'release-unpause' => ['label' => '取消暂停到期处理', 'perm' => 'ops:customer:data-release:edit', 'level' => 'L3', 'service' => 'billing', 'notify' => false,
            'effect' => '通过后恢复自动处理；暂停了几天，截止日就往后推几天。'],
        'release-restore' => ['label' => '恢复使用（不续费）', 'perm' => 'ops:customer:data-release:edit', 'level' => 'L3', 'service' => 'billing', 'notify' => true,
            'effect' => '通过后这家企业马上恢复，按免费版使用；数据没动过。'],
        'release-force' => ['label' => '放行到期处理', 'perm' => 'ops:customer:data-release:edit', 'level' => 'L3', 'service' => 'billing', 'notify' => false,
            'effect' => '通过后 7 天内，不再因为选中的原因挡住停用。只能放行「在办审批」和「没付完的订单」。'],
    ];

    /** 可以放行的挡住原因；和计费 ReleaseHolds::FORCEABLE 一致，计费会再查一次 */
    public const RELEASE_FORCE = ['APPROVAL_RUNNING' => '在办审批', 'ORDER_PENDING' => '没付完的订单'];

    /** 针对某一条留底的动作：同一条留底同时只能有一张在走 */
    public const TRASH = ['recover-system', 'extend-system-trash']; // jdy2-close: actions

    public const GIFT_KINDS = ['points', 'pack', 'days'];

    public const FREEZE_SCOPES = ['auto_deduct', 'overage', 'all'];

    /** custops 不允许改到的版本（INTERNAL 全面免计费、SANDBOX 是委托沙箱专用，请到计费后台按配置处理） */
    public const BLOCKED_EDITIONS = ['INTERNAL', 'SANDBOX'];

    public static function has(string $action): bool
    {
        return isset(self::DEFS[$action]);
    }

    /** @return array{label: string, perm: string, level: string, service: string, notify: bool, effect: string} */
    public static function def(string $action): array
    {
        if (! self::has($action)) {
            throw new CustopsException('OPS_ACTION_UNKNOWN', '不认识的运维动作', 422);
        }

        return self::DEFS[$action];
    }

    /**
     * 校验并规整参数（只留白名单键）。
     *
     * @param array<string, mixed> $in
     * @return array<string, mixed>
     */
    public static function normalize(string $action, array $in): array
    {
        $rules = match ($action) {
            'suspend' => ['reason_type' => 'nullable|in:violation,overdue,other'],
            'resume', 'reset-admin' => [],
            'freeze', 'unfreeze' => ['scope' => 'nullable|in:'.implode(',', self::FREEZE_SCOPES)],
            'extend' => ['days' => 'required|integer|min:1|max:366'],
            'gift' => [
                'kind' => 'required|in:'.implode(',', self::GIFT_KINDS),
                'meter' => 'required_if:kind,points|nullable|string|max:48|regex:/^[a-z0-9_]+$/',
                'qty' => 'required_if:kind,points|nullable|integer|min:1|max:100000000',
                'pack_code' => 'required_if:kind,pack|nullable|string|max:48|regex:/^[A-Za-z0-9_-]+$/',
                'days' => 'required_if:kind,days|nullable|integer|min:1|max:366',
                'valid_days' => 'nullable|integer|min:1|max:3650',
            ],
            'change-edition' => [
                'edition_code' => 'required|string|max:32|regex:/^[A-Za-z0-9_]+$/',
                'expires_at' => 'nullable|date_format:Y-m-d',
                'cycle' => 'nullable|in:MONTH,YEAR',
            ],
            'revoke-partner' => ['delegation_id' => 'required|integer|min:1'],
            'recover-system' => ['trash_id' => 'required|integer|min:1'],
            'extend-system-trash' => ['trash_id' => 'required|integer|min:1', 'months' => 'required|integer|min:1|max:24'],
            'release-extend' => ['days' => 'required|integer|min:1|max:365'],
            'release-pause', 'release-unpause', 'release-restore' => [],
            'release-force' => ['codes' => 'required|array|min:1|max:2', 'codes.*' => 'required|string|distinct|in:'.implode(',', array_keys(self::RELEASE_FORCE))],
            default => throw new CustopsException('OPS_ACTION_UNKNOWN', '不认识的运维动作', 422),
        };
        $v = Validator::make($in, $rules)->validate();

        $out = match ($action) {
            'suspend' => ['reason_type' => (string) ($v['reason_type'] ?? 'other')],
            'freeze', 'unfreeze' => ['scope' => (string) ($v['scope'] ?? 'all')],
            'extend' => ['days' => (int) $v['days']],
            'gift' => match ((string) $v['kind']) {
                'points' => ['kind' => 'points', 'meter' => (string) $v['meter'], 'qty' => (int) $v['qty'], 'valid_days' => (int) ($v['valid_days'] ?? 365)],
                'pack' => ['kind' => 'pack', 'pack_code' => strtoupper((string) $v['pack_code']), 'valid_days' => isset($v['valid_days']) ? (int) $v['valid_days'] : null],
                default => ['kind' => 'days', 'days' => (int) $v['days']],
            },
            'change-edition' => ['edition_code' => strtoupper((string) $v['edition_code']), 'expires_at' => $v['expires_at'] ?? null, 'cycle' => $v['cycle'] ?? null],
            'revoke-partner' => ['delegation_id' => (int) $v['delegation_id']],
            'recover-system' => ['trash_id' => (int) $v['trash_id']],
            'extend-system-trash' => ['trash_id' => (int) $v['trash_id'], 'months' => (int) $v['months']],
            'release-extend' => ['days' => (int) $v['days']],
            'release-force' => ['codes' => array_values($v['codes'])],
            default => [],
        };
        if ($action === 'change-edition' && in_array($out['edition_code'], self::BLOCKED_EDITIONS, true)) {
            throw new CustopsException('OPS_EDITION_BLOCKED', '内部版 / 沙箱版不能在客户中心指派，请到计费后台按部署配置处理', 422);
        }
        // billing 指派时到期日为空 = 永不过期；运维单只允许免费版不填，付费版本必须给到期日（避免误发永久版）
        if ($action === 'change-edition' && $out['expires_at'] === null && $out['edition_code'] !== 'FREE') {
            throw new CustopsException('VALIDATION_FAILED', '改为付费版本必须填写到期日', 422, ['errors' => ['expires_at' => ['改为付费版本必须填写到期日']]]);
        }
        if ($action === 'change-edition' && $out['expires_at'] !== null && $out['expires_at'] <= now('Asia/Shanghai')->format('Y-m-d')) {
            throw new CustopsException('VALIDATION_FAILED', '到期日必须晚于今天', 422, ['errors' => ['expires_at' => ['到期日必须晚于今天']]]);
        }

        return $out;
    }

    /** 级别（发起时冻结到单子上）：按字典 */
    public static function level(string $action, array $params): string
    {
        return self::def($action)['level'];
    }

    /** 一行中文摘要（待审单标题 / 站内信） */
    public static function describe(string $action, array $p): string
    {
        $scope = ['auto_deduct' => '自动扣费', 'overage' => '超额续用', 'all' => '自动扣费 + 超额续用'];

        return match ($action) {
            'suspend' => '暂停企业',
            'resume' => '恢复企业',
            'freeze' => '冻结计费（'.($scope[$p['scope'] ?? 'all'] ?? '').'）',
            'unfreeze' => '解冻计费（'.($scope[$p['scope'] ?? 'all'] ?? '').'）',
            'extend' => '订阅延期 '.(int) ($p['days'] ?? 0).' 天',
            'gift' => match ($p['kind'] ?? '') {
                'points' => '赠送 '.($p['meter'] ?? '').' × '.(int) ($p['qty'] ?? 0).'（有效 '.(int) ($p['valid_days'] ?? 365).' 天）',
                'pack' => '赠送资源包 '.($p['pack_code'] ?? ''),
                default => '赠送订阅天数 '.(int) ($p['days'] ?? 0).' 天',
            },
            'change-edition' => '版本改为 '.($p['edition_code'] ?? '').(($p['expires_at'] ?? null) ? '，到期 '.$p['expires_at'] : ''),
            'revoke-partner' => '撤销服务商授权（委托单 #'.(int) ($p['delegation_id'] ?? 0).'）',
            'reset-admin' => '给企业超管发送密码重置入口',
            'recover-system' => '找回系统「'.($p['system_name'] ?? '').'」',
            'extend-system-trash' => '系统「'.($p['system_name'] ?? '').'」的留底延长 '.(int) ($p['months'] ?? 0).' 个月',
            'release-extend' => '到期处理日期推迟 '.(int) ($p['days'] ?? 0).' 天',
            'release-pause' => '暂停到期处理',
            'release-unpause' => '取消暂停到期处理',
            'release-restore' => '恢复使用，按免费版',
            'release-force' => '放行到期处理（'.implode('、', array_map(static fn (string $c): string => self::RELEASE_FORCE[$c] ?? $c, (array) ($p['codes'] ?? []))).'）',
            default => $action,
        };
    }

    /**
     * 待审单的 diff（X4 ReviewChange.diff）：before 来自发起时的现状，after 为执行后的预期。
     *
     * @param array<string, mixed> $before
     * @return list<array{key: string, label: string, kind: string, before: mixed, after: mixed}>
     */
    public static function diff(string $action, array $p, array $before): array
    {
        $row = static fn (string $k, string $label, mixed $b, mixed $a) => ['key' => $k, 'label' => $label, 'kind' => 'value', 'before' => $b, 'after' => $a];

        return match ($action) {
            'suspend' => [$row('company_status', '企业状态', $before['company_status'] ?? null, 'suspended')],
            'resume' => [$row('company_status', '企业状态', $before['company_status'] ?? null, 'active')],
            'freeze', 'unfreeze' => [$row('billing_freeze', '计费冻结（'.($p['scope'] ?? 'all').'）', $before['auto_deduct_frozen'] ?? null, $action === 'freeze')],
            'extend' => [$row('expires_at', '订阅到期', $before['expires_at'] ?? null, '+'.(int) $p['days'].' 天')],
            'gift' => [$row('gift', '赠送', null, self::describe('gift', $p))],
            'change-edition' => [
                $row('edition_code', '版本', $before['edition_code'] ?? null, $p['edition_code']),
                $row('expires_at', '到期', $before['expires_at'] ?? null, $p['expires_at'] ?? '（按版本规则）'),
            ],
            'revoke-partner' => [$row('delegation', '委托单 #'.(int) $p['delegation_id'], $before['delegation_status'] ?? null, 'TERMINATED')],
            'release-extend' => [$row('release_date', '最后一天', $before['release_last_on'] ?? null, '+'.(int) $p['days'].' 天')],
            'release-pause', 'release-unpause' => [$row('release_paused', '到期处理', $action === 'release-pause' ? '自动' : '暂停', $action === 'release-pause' ? '暂停' : '自动')],
            'release-restore' => [$row('release_status', '状态', $before['release_status'] ?? null, '恢复使用，按免费版')],
            'release-force' => [$row('release_force', '放行', null, self::describe($action, $p))],
            'reset-admin' => [$row('notice', '站内信', null, '发给企业超管：找回密码入口')],
            'recover-system' => [$row('system', '系统「'.($p['system_name'] ?? '').'」', '已删除，留底到 '.mb_substr((string) ($before['trash_expires_at'] ?? ''), 0, 10), '已关闭（企业可自行恢复）')],
            'extend-system-trash' => [$row('trash_expires_at', '系统「'.($p['system_name'] ?? '').'」留底到', mb_substr((string) ($before['trash_expires_at'] ?? ''), 0, 10), '+'.(int) $p['months'].' 个月')],
            default => [],
        };
    }

    /** 给前端的动作清单（运维页签按钮） */
    public static function catalog(): array
    {
        $out = [];
        foreach (self::DEFS as $key => $d) {
            if (in_array($key, self::TRASH, true)) { // jdy2-close: not a button
                continue;
            }
            if (str_starts_with($key, 'release-')) {
                continue; // 到期与数据释放的动作在它自己的页面上，不放进客户详情的运维页签
            }
            $out[] = ['action' => $key, 'label' => $d['label'], 'perm' => $d['perm'], 'level' => $d['level'], 'needs_2fa' => $d['level'] === 'L3',
                'needs_reason' => true, 'needs_review' => true, 'notify_customer' => $d['notify'] || $key === 'reset-admin', 'effect' => $d['effect']];
        }

        return $out;
    }
}
