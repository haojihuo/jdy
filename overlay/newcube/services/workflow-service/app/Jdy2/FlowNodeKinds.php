<?php

namespace App\Jdy2;

/**
 * jdy2 overlay 新增文件（需求 4 流转设置，product/47）：流转节点的类型规则。
 *
 * 节点仍是 type=approval，新增可选字段 kind：
 *   - 缺省 / approve：审批（同意、拒绝、退回、转交、加签，照旧）
 *   - notify：告知确认，只能「确认收到」，不能驳回、退回、加签；可要求填意见、签字、限时
 *   - handle：下发办理，「办完提交」，可改节点开放的字段，可退回给发起人；拒绝看按钮配置（默认关）
 *
 * 为什么不新开 type：老引擎 advanceChain 对不认识的 type 直接跳过，回退或老生成器碰到会静默放行；
 * 挂在 approval 上最坏是按普通审批走，仍然要有人点。
 */
final class FlowNodeKinds
{
    public const APPROVE = 'approve';

    public const NOTIFY = 'notify';

    public const HANDLE = 'handle';

    public const TIMEOUT_REMIND = 'remind';

    public const TIMEOUT_AUTO_PASS = 'autoPass';

    public const TIMEOUT_ESCALATE = 'escalate';

    /** 限时上限：一年 */
    private const MAX_DEADLINE_HOURS = 8760;

    public static function kindOf(?array $node): string
    {
        $kind = is_array($node) ? (string) ($node['kind'] ?? '') : '';

        return in_array($kind, [self::NOTIFY, self::HANDLE], true) ? $kind : self::APPROVE;
    }

    public static function label(string $kind): string
    {
        return match ($kind) {
            self::NOTIFY => '告知确认',
            self::HANDLE => '下发办理',
            default => '审批',
        };
    }

    /** @return array<string, mixed> */
    private static function configOf(?array $node): array
    {
        return is_array($node) && is_array($node['notify'] ?? null) ? $node['notify'] : [];
    }

    public static function commentRequired(?array $node): bool
    {
        return self::kindOf($node) !== self::APPROVE && (self::configOf($node)['commentRequired'] ?? false) === true;
    }

    /**
     * 处理人的动作在这个节点上成立吗；不成立抛 InvalidArgumentException（控制器转 422）。
     *
     * 只管节点类型带来的限制；按钮开关、签名、依次审批顺序等照旧由引擎判断。
     */
    public static function assertAction(?array $node, string $action, ?string $comment): void
    {
        $kind = self::kindOf($node);
        if ($kind === self::APPROVE) {
            return;
        }

        if ($kind === self::NOTIFY && in_array($action, ['reject', 'rollback', 'addsign'], true)) {
            throw new \InvalidArgumentException('告知确认节点只能确认收到，不能驳回、退回或加签');
        }
        // 下发办理默认不能拒绝：只有按钮里明确打开了「拒绝」才行（接口直写、没配按钮的节点也一样；复测问题 5）
        if ($kind === self::HANDLE && $action === 'reject' && self::buttonEnabled($node ?? [], 'reject') !== true) {
            throw new \InvalidArgumentException('下发办理节点没有开放拒绝，有问题请退回给发起人');
        }
        if ($kind === self::HANDLE && $action === 'addsign') {
            throw new \InvalidArgumentException('下发办理节点不能加签，需要更多人办理请在流转设置里加人');
        }

        if ($action === 'approve' && self::commentRequired($node) && trim((string) $comment) === '') {
            throw new \InvalidArgumentException($kind === self::NOTIFY ? '请填写意见后再确认' : '请填写办理情况后再提交');
        }
    }

    /**
     * 限时配置；不限时返回 null。
     *
     * @return array{hours: float, on_timeout: string, escalate_members: list<mixed>}|null
     */
    public static function deadlineOf(?array $node): ?array
    {
        if (self::kindOf($node) === self::APPROVE) {
            return null;
        }
        $cfg = self::configOf($node);
        $hours = is_numeric($cfg['deadlineHours'] ?? null) ? (float) $cfg['deadlineHours'] : 0.0;
        if ($hours <= 0) {
            return null;
        }
        $on = (string) ($cfg['onTimeout'] ?? self::TIMEOUT_REMIND);
        if (! in_array($on, [self::TIMEOUT_REMIND, self::TIMEOUT_AUTO_PASS, self::TIMEOUT_ESCALATE], true)) {
            $on = self::TIMEOUT_REMIND;
        }

        return [
            'hours' => min($hours, (float) self::MAX_DEADLINE_HOURS),
            'on_timeout' => $on,
            'escalate_members' => is_array($cfg['escalateMembers'] ?? null) ? array_values($cfg['escalateMembers']) : [],
        ];
    }

    /**
     * 保存 / 启用时的格式检查（接口直写也拦；设计器和 AI 同步器发的都是正确类型）。
     * kind 只能是 approve / notify / handle；notify 必须是对象，deadlineHours 为 0（不限时）到上限的整数，
     * onTimeout 只能取三种，commentRequired 必须是布尔，escalateMembers 必须是数组。
     *
     * @return list<string>
     */
    public static function configErrors(array $node): array
    {
        $name = trim((string) ($node['name'] ?? ''));
        $prefix = '节点「'.($name !== '' ? $name : '未命名节点').'」';
        $errors = [];
        if (array_key_exists('kind', $node) && $node['kind'] !== null
            && ! in_array($node['kind'], [self::APPROVE, self::NOTIFY, self::HANDLE], true)) {
            $errors[] = $prefix.'的节点类型只能是审批、告知确认或下发办理';
        }
        if (! array_key_exists('notify', $node) || $node['notify'] === null) {
            return $errors;
        }
        $cfg = $node['notify'];
        if (! is_array($cfg) || ($cfg !== [] && array_is_list($cfg))) {
            return [...$errors, $prefix.'的确认设置格式不对'];
        }
        if (array_key_exists('deadlineHours', $cfg)) {
            $h = $cfg['deadlineHours'];
            $isInt = is_int($h) || (is_float($h) && floor($h) === $h);
            if (! $isInt || $h < 0 || $h > self::MAX_DEADLINE_HOURS) {
                $errors[] = $prefix.'的限时要填 1 到 '.self::MAX_DEADLINE_HOURS.' 之间的整数小时（0 表示不限时）';
            }
        }
        if (array_key_exists('onTimeout', $cfg)
            && ! in_array($cfg['onTimeout'], [self::TIMEOUT_REMIND, self::TIMEOUT_AUTO_PASS, self::TIMEOUT_ESCALATE], true)) {
            $errors[] = $prefix.'的超时处理只能是提醒、自动确认或升级';
        }
        if (array_key_exists('commentRequired', $cfg) && ! is_bool($cfg['commentRequired'])) {
            $errors[] = $prefix.'的「意见必填」只能是开或关';
        }
        if (array_key_exists('escalateMembers', $cfg) && ! is_array($cfg['escalateMembers'])) {
            $errors[] = $prefix.'的升级人格式不对';
        }

        return $errors;
    }

    /**
     * 整条流程（含条件分支）的格式问题。
     *
     * @param  array<int, mixed>  $nodes
     * @return list<string>
     */
    public static function treeConfigErrors(array $nodes): array
    {
        $errors = [];
        foreach ($nodes as $node) {
            if (! is_array($node)) {
                continue;
            }
            if (($node['type'] ?? '') === 'approval') {
                array_push($errors, ...self::configErrors($node));
            }
            foreach ((array) ($node['branches'] ?? []) as $branch) {
                if (is_array($branch) && is_array($branch['children'] ?? null)) {
                    array_push($errors, ...self::treeConfigErrors($branch['children']));
                }
            }
        }

        return $errors;
    }

    /**
     * 启用前检查：节点类型相关的配置问题。
     *
     * @return list<string>
     */
    public static function enableErrors(array $node): array
    {
        $kind = self::kindOf($node);
        if ($kind === self::APPROVE) {
            return self::configErrors($node);
        }
        $name = trim((string) ($node['name'] ?? ''));
        $prefix = '节点「'.($name !== '' ? $name : self::label($kind)).'」';
        $errors = self::configErrors($node);

        $deadline = self::deadlineOf($node);
        if ($deadline !== null && $deadline['on_timeout'] === self::TIMEOUT_ESCALATE && $deadline['escalate_members'] === []) {
            $errors[] = $prefix.'超时升级还没有选升级给谁';
        }
        if ($kind === self::NOTIFY && self::buttonEnabled($node, 'approve') === false) {
            $errors[] = $prefix.'关掉了「确认」按钮，确认人没法确认';
        }

        return $errors;
    }

    private static function buttonEnabled(array $node, string $key): ?bool
    {
        foreach ((array) ($node['buttons'] ?? []) as $btn) {
            if (is_array($btn) && ($btn['key'] ?? null) === $key) {
                return array_key_exists('enabled', $btn) ? (bool) $btn['enabled'] : true;
            }
        }

        return null;
    }
}
