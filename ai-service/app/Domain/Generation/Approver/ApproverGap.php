<?php

namespace App\Domain\Generation\Approver;

use App\Domain\Generation\Artifacts\ApprovalFlowBuilder;
use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Modify\ChangeDiff;

/**
 * 没有审批人的步骤：找出来，以及三种补法（指定几个人 / 去掉这一步；管理员也是「指定几个人」）。
 *
 * 只看蓝图，不查库、不调模型。这种步骤发布出去单子会停在没人处理的地方，所以不能放行，但一定要给得出改法。
 */
final class ApproverGap
{
    /**
     * @param  list<int>  $gone  已离职 / 停用的人：一步里只剩他们，也算没有审批人
     * @return list<array{form: string, form_name: string, node: string, node_name: string, only: bool}>
     */
    public static function of(Blueprint $bp, array $gone = []): array
    {
        $out = [];
        foreach ($bp->approvalFlows() as $flow) {
            $form = (string) ($flow['__columnKey'] ?? '');
            $column = $bp->findColumn($form);
            if ($column === null || ($column['node_type'] ?? '') !== 'flow_form') {
                continue;
            }
            $steps = self::steps($flow);
            foreach ($steps as $id => $node) {
                $src = is_array($node['approver'] ?? null) ? $node['approver'] : [];
                $mode = (string) ($src['mode'] ?? '');
                $left = array_filter((array) ($src['members'] ?? []), static fn ($m): bool => is_array($m) && ! in_array((int) ($m['user_id'] ?? 0), $gone, true));
                if ($mode === '' || ($mode === 'member' && $left === [])) {
                    $out[] = [
                        'form' => $form, 'form_name' => (string) ($column['name'] ?? '审批'),
                        'node' => (string) $id, 'node_name' => (string) ($node['name'] ?? '') ?: '审批',
                        'only' => count($steps) === 1,
                    ];
                }
            }
        }

        return $out;
    }

    /**
     * 给页面画三个按钮。
     *
     * @return list<array{form: string, node: string, where: string, options: list<array{key: string, title: string, enabled: bool, reason: ?string}>}>
     */
    public static function choices(Blueprint $bp, array $gaps): array
    {
        return array_map(static function (array $g) use ($bp): array {
            $keep = self::remove($bp, $g['form'], $g['node']) === null ? '去掉以后就没人审批了' : null;

            return ['form' => $g['form'], 'node' => $g['node'], 'where' => self::label($g), 'options' => [
                ['key' => 'person', 'title' => '选一个人', 'enabled' => true, 'reason' => null],
                ['key' => 'admin', 'title' => '改成企业管理员审批', 'enabled' => true, 'reason' => null],
                ['key' => 'remove', 'title' => '去掉这一步', 'enabled' => $keep === null, 'reason' => $keep],
            ]];
        }, $gaps);
    }

    /** @param array{form_name: string, node_name: string} $gap */
    public static function label(array $gap): string
    {
        return '「'.$gap['form_name'].'」的「'.$gap['node_name'].'」';
    }

    /**
     * @param  list<array<string, mixed>>  $members  审批流设计器认的成员格式
     * @param  string  $strategy  all = 都要批，any = 有一个人批就行
     */
    public static function assign(Blueprint $bp, string $form, string $node, array $members, string $strategy): Blueprint
    {
        return self::edit($bp, $form, static fn (array $nodes): array => self::walk($nodes, static function (array $n) use ($node, $members, $strategy): array {
            if ((string) ($n['id'] ?? '') === $node) {
                $n['approver'] = [
                    'mode' => 'member', 'members' => $members, 'roles' => [], 'memberFieldId' => '', 'memberFieldLabel' => '',
                    'memberFieldMulti' => false, 'deptLeaderLevel' => 1, 'strategy' => $strategy,
                ];
            }

            return $n;
        }));
    }

    /** 去掉这一步。只剩它一步、或者去掉以后流程就不完整了（比如分支空了），返回 null */
    public static function remove(Blueprint $bp, string $form, string $node): ?Blueprint
    {
        $next = self::edit($bp, $form, static fn (array $nodes): array => self::walk($nodes, static fn (array $n): ?array => (string) ($n['id'] ?? '') === $node ? null : $n));
        [$before, $after] = [self::flow($bp, $form), self::flow($next, $form)];
        if ($after === null || self::steps($after) === []) {
            return null;
        }
        $codes = static fn (array $f): array => array_count_values(array_map(static fn ($i): string => $i->code, ApprovalFlowBuilder::validate($f['flow'] ?? [], '')->errors()));
        $was = $codes($before);
        foreach ($codes($after) as $code => $n) {
            if ($n > ($was[$code] ?? 0)) {
                return null;
            }
        }

        return $next;
    }

    /** @return array<string, array<string, mixed>> */
    private static function steps(array $flow): array
    {
        return array_filter(ChangeDiff::flat((array) ($flow['flow']['nodes'] ?? [])), static fn (array $n): bool => ($n['type'] ?? '') === 'approval');
    }

    private static function flow(Blueprint $bp, string $form): ?array
    {
        foreach ($bp->approvalFlows() as $flow) {
            if (($flow['__columnKey'] ?? '') === $form) {
                return $flow;
            }
        }

        return null;
    }

    private static function edit(Blueprint $bp, string $form, callable $change): Blueprint
    {
        $flows = $bp->approvalFlows();
        foreach ($flows as $i => $flow) {
            if (($flow['__columnKey'] ?? '') === $form) {
                $flows[$i]['flow']['nodes'] = $change((array) ($flow['flow']['nodes'] ?? []));
                $flows[$i]['__frozen'] = true; // 人定过的，重新生成时别冲掉
                break;
            }
        }

        return $bp->with('approval_flows', $flows);
    }

    /** @param callable(array): ?array $change 返回 null 就是去掉 */
    private static function walk(array $nodes, callable $change): array
    {
        $out = [];
        foreach ($nodes as $n) {
            if (! is_array($n) || ($n = $change($n)) === null) {
                continue;
            }
            foreach (is_array($n['branches'] ?? null) ? $n['branches'] : [] as $i => $b) {
                $n['branches'][$i]['children'] = self::walk((array) ($b['children'] ?? []), $change);
            }
            $out[] = $n;
        }

        return $out;
    }
}
