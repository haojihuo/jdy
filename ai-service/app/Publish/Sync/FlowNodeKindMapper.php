<?php

namespace App\Publish\Sync;

/**
 * 需求 4（product/47、studio-handoff/R4-流转设置.md）：蓝图里的流转节点类型 → 平台流程 JSON。
 *
 * 平台上「告知确认」「下发办理」仍是 type=approval 的节点，靠 kind 区分（老引擎不认识的 type 会被跳过，
 * 所以不加新 type）。AI 蓝图里可以只写意图：
 *   {"type":"notify", "name":"店长确认", "approver":{"mode":"deptMembers","deptNames":["门店"],"deptPick":"leaders"}}
 *   {"type":"approval","kind":"handle", "approver":{"mode":"subordinates"}}
 * 这里补齐按钮、确认设置、空处理人规则，以及下发办理后面的「发起人验收」，结果与 PC 设计器
 * （overlay/vueweb/.../approval-flow-designer/utils/node-kind.ts）插入的节点一致，后端校验同一份
 * （overlay/newcube/services/workflow-service/app/Jdy2/FlowNodeKinds.php）。
 *
 * 纯函数、不连库：部门名换成部门 id 由调用方传 $deptByName（找不到的写进 notes，节点照样保留，
 * 启用流程时平台会拦下「还没有选择部门」）。现在还没有接到同步流程里，接法见交接文档。
 */
final class FlowNodeKindMapper
{
    public const KINDS = ['approve', 'notify', 'handle'];

    public const TIMEOUTS = ['remind', 'autoPass', 'escalate'];

    /** 限时最多一年（和平台 FlowNodeKinds 一致） */
    public const MAX_HOURS = 8760;

    /**
     * @param  array  $flow  {nodes: [...]} 或整条 {flow: {nodes: [...]}}
     * @param  (callable(string): ?array{id: string|int, name: string})|null  $deptByName
     * @return array{flow: array, notes: list<array{code: string, message: string}>}
     */
    public static function normalize(array $flow, ?callable $deptByName = null): array
    {
        $notes = [];
        $wrapped = isset($flow['flow']) && is_array($flow['flow']);
        $inner = $wrapped ? $flow['flow'] : $flow;
        $inner['nodes'] = self::chain(is_array($inner['nodes'] ?? null) ? $inner['nodes'] : [], $deptByName, $notes);
        if ($wrapped) {
            $flow['flow'] = $inner;
        } else {
            $flow = $inner;
        }

        return ['flow' => $flow, 'notes' => $notes];
    }

    /** 一条流程里有没有用到新节点类型 / 向下来源（发布前提示用） */
    public static function usesKinds(array $flow): bool
    {
        $nodes = $flow['flow']['nodes'] ?? $flow['nodes'] ?? [];
        $found = false;
        $walk = static function (array $nodes) use (&$walk, &$found): void {
            foreach ($nodes as $n) {
                if (! is_array($n)) {
                    continue;
                }
                $kind = (string) ($n['kind'] ?? '');
                $mode = (string) ($n['approver']['mode'] ?? '');
                if (in_array($kind, ['notify', 'handle'], true) || in_array((string) ($n['type'] ?? ''), ['notify', 'handle'], true)
                    || in_array($mode, ['subordinates', 'deptMembers'], true)) {
                    $found = true;
                }
                foreach ($n['branches'] ?? [] as $b) {
                    $walk(is_array($b['children'] ?? null) ? $b['children'] : []);
                }
            }
        };
        $walk(is_array($nodes) ? $nodes : []);

        return $found;
    }

    private static function chain(array $nodes, ?callable $deptByName, array &$notes): array
    {
        $out = [];
        $nodes = array_values($nodes);
        foreach ($nodes as $i => $node) {
            if (! is_array($node)) {
                continue;
            }
            $type = (string) ($node['type'] ?? '');
            if ($type === 'condition') {
                foreach ($node['branches'] ?? [] as $bi => $branch) {
                    if (is_array($branch)) {
                        $node['branches'][$bi]['children'] = self::chain(
                            is_array($branch['children'] ?? null) ? $branch['children'] : [],
                            $deptByName,
                            $notes,
                        );
                    }
                }
                $out[] = $node;

                continue;
            }
            if (in_array($type, ['notify', 'handle'], true)) {
                $node['kind'] = $node['kind'] ?? $type;
                $node['type'] = 'approval';
            }
            if (($node['type'] ?? '') !== 'approval') {
                $out[] = $node;

                continue;
            }
            // 下发办理默认办完回到发起人；蓝图写 backToInitiator:false 或后面已经是发起人节点就不加
            $back = ($node['backToInitiator'] ?? true) !== false;
            unset($node['backToInitiator']);
            $node = self::approvalNode($node, $deptByName, $notes);
            $out[] = $node;

            if (($node['kind'] ?? 'approve') === 'handle' && $back && ! self::isInitiatorNode($nodes[$i + 1] ?? null)) {
                $out[] = self::backToInitiator((string) $node['id']);
            }
        }

        return $out;
    }

    private static function approvalNode(array $node, ?callable $deptByName, array &$notes): array
    {
        $kind = in_array($node['kind'] ?? null, self::KINDS, true) ? (string) $node['kind'] : 'approve';
        $name = (string) ($node['name'] ?? '');
        $node['id'] = (string) ($node['id'] ?? ('appr_'.substr(md5(json_encode($node, JSON_UNESCAPED_UNICODE) ?: ''), 0, 8)));
        $node['approver'] = self::approver(is_array($node['approver'] ?? null) ? $node['approver'] : [], $name, $deptByName, $notes);
        $node['cc'] = is_array($node['cc'] ?? null) ? $node['cc'] : self::emptySource();
        $node['fields'] = is_array($node['fields'] ?? null) ? $node['fields'] : [];
        $node['advanced'] = array_replace(
            ['autoApprove' => [], 'emptyPolicy' => 'skip', 'emptyPolicyMembers' => []],
            is_array($node['advanced'] ?? null) ? $node['advanced'] : [],
        );
        $node['signature'] = array_replace(
            ['enabled' => false, 'required' => false],
            is_array($node['signature'] ?? null) ? $node['signature'] : [],
        );

        if ($kind === 'approve') {
            unset($node['notify']);
            if (array_key_exists('kind', $node)) {
                $node['kind'] = 'approve';
            }
            if (! is_array($node['buttons'] ?? null) || $node['buttons'] === []) {
                $node['buttons'] = [
                    self::button('approve', '同意', '同意', true),
                    self::button('reject', '拒绝', '拒绝', true),
                    self::button('transfer', '转交', '转交', true) + ['candidates' => []],
                ];
            }

            return $node;
        }

        $node['kind'] = $kind;
        $node['name'] = $name !== '' ? $name : ($kind === 'notify' ? '告知确认' : '下发办理');
        $node['notify'] = self::notifyConfig(is_array($node['notify'] ?? null) ? $node['notify'] : [], $node['name'], $notes);
        // 告知 / 下发找不到人时停住等管理员处理，不能像审批那样悄悄跳过
        $node['advanced']['emptyPolicy'] = in_array($node['advanced']['emptyPolicy'], ['pause', 'transfer'], true)
            ? $node['advanced']['emptyPolicy'] : 'pause';
        $node['advanced']['autoApprove'] = [];
        // 按钮由类型决定：告知确认不出拒绝 / 转交；下发办理可退回给发起人
        $node['buttons'] = $kind === 'notify'
            ? [
                self::button('approve', '确认', '确认收到', true),
                self::button('reject', '拒绝', '拒绝', false),
                self::button('transfer', '转交', '转交', false) + ['candidates' => []],
            ]
            : [
                self::button('approve', '办完提交', '办完提交', true),
                self::button('reject', '拒绝', '拒绝', false),
                self::button('transfer', '转交', '转交', false) + ['candidates' => []],
                self::button('rollback', '退回', '退回给发起人', true) + [
                    'scope' => 'all_before',
                    'resumeMode' => 'current',
                    'commentRequired' => true,
                ],
            ];

        return $node;
    }

    private static function notifyConfig(array $raw, string $nodeName, array &$notes): array
    {
        $hours = (int) ($raw['deadlineHours'] ?? 0);
        $hours = max(0, min(self::MAX_HOURS, $hours));
        $onTimeout = in_array($raw['onTimeout'] ?? null, self::TIMEOUTS, true) ? (string) $raw['onTimeout'] : 'remind';
        $members = array_values(array_filter(
            is_array($raw['escalateMembers'] ?? null) ? $raw['escalateMembers'] : [],
            static fn ($m) => is_array($m) && ($m['id'] ?? '') !== '',
        ));
        if ($onTimeout === 'escalate' && $members === []) {
            $notes[] = [
                'code' => 'flow.escalate_without_members',
                'message' => "节点「{$nodeName}」超时升级没有指定升级给谁，先改成超时提醒；要升级请在流转设置里选人。",
            ];
            $onTimeout = 'remind';
        }

        return [
            'commentRequired' => (bool) ($raw['commentRequired'] ?? false),
            'deadlineHours' => $hours,
            'onTimeout' => $onTimeout,
            'escalateMembers' => $members,
        ];
    }

    private static function approver(array $raw, string $nodeName, ?callable $deptByName, array &$notes): array
    {
        $cfg = array_replace(self::emptySource(), $raw);
        $cfg['strategy'] = in_array($raw['strategy'] ?? null, ['all', 'any', 'order'], true) ? $raw['strategy'] : 'all';
        $mode = (string) ($cfg['mode'] ?? 'member');

        if ($mode === 'subordinates') {
            $cfg['subordinateScope'] = in_array($raw['subordinateScope'] ?? null, ['members', 'childLeaders'], true)
                ? $raw['subordinateScope'] : 'childLeaders';
            $cfg['includeChildDepts'] = (bool) ($raw['includeChildDepts'] ?? false);
        }

        if ($mode === 'deptMembers') {
            $cfg['deptPick'] = in_array($raw['deptPick'] ?? null, ['members', 'leaders'], true) ? $raw['deptPick'] : 'members';
            $cfg['includeChildDepts'] = (bool) ($raw['includeChildDepts'] ?? false);
            $depts = [];
            foreach (is_array($raw['depts'] ?? null) ? $raw['depts'] : [] as $d) {
                if (is_array($d) && ($d['id'] ?? '') !== '') {
                    $depts[(string) $d['id']] = ['id' => (string) $d['id'], 'name' => (string) ($d['name'] ?? '')];
                }
            }
            $missing = [];
            foreach (is_array($raw['deptNames'] ?? null) ? $raw['deptNames'] : [] as $deptName) {
                $deptName = trim((string) $deptName);
                if ($deptName === '') {
                    continue;
                }
                $hit = $deptByName ? $deptByName($deptName) : null;
                if (is_array($hit) && ($hit['id'] ?? '') !== '') {
                    $depts[(string) $hit['id']] = ['id' => (string) $hit['id'], 'name' => (string) ($hit['name'] ?? $deptName)];
                } else {
                    $missing[] = $deptName;
                }
            }
            unset($cfg['deptNames']);
            $cfg['depts'] = array_values($depts);
            if ($missing !== []) {
                $notes[] = [
                    'code' => 'flow.dept_not_found',
                    'message' => "节点「{$nodeName}」要发给的部门「".implode('、', $missing).'」在组织架构里没找到，请在流转设置里重新选部门。',
                ];
            }
        }

        return $cfg;
    }

    private static function isInitiatorNode(mixed $node): bool
    {
        return is_array($node) && ($node['type'] ?? '') === 'approval'
            && (string) ($node['approver']['mode'] ?? '') === 'initiator';
    }

    private static function backToInitiator(string $afterId): array
    {
        return [
            'id' => $afterId.'_back',
            'type' => 'approval',
            'name' => '发起人验收',
            'approver' => array_replace(self::emptySource(), ['mode' => 'initiator', 'strategy' => 'all']),
            'cc' => self::emptySource(),
            'fields' => [],
            'buttons' => [
                self::button('approve', '同意', '同意', true),
                self::button('reject', '拒绝', '拒绝', true),
                self::button('transfer', '转交', '转交', true) + ['candidates' => []],
            ],
            'advanced' => ['autoApprove' => [], 'emptyPolicy' => 'pause', 'emptyPolicyMembers' => []],
            'signature' => ['enabled' => false, 'required' => false],
        ];
    }

    private static function emptySource(): array
    {
        return [
            'mode' => 'member',
            'members' => [],
            'memberFieldId' => '',
            'memberFieldLabel' => '',
            'memberFieldMulti' => false,
            'deptLeaderLevel' => 1,
        ];
    }

    private static function button(string $key, string $name, string $label, bool $enabled): array
    {
        return ['key' => $key, 'name' => $name, 'label' => $label, 'enabled' => $enabled];
    }
}
