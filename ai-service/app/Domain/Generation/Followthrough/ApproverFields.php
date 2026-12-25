<?php

namespace App\Domain\Generation\Followthrough;

use App\Domain\Generation\Blueprint\Blueprint;

/**
 * 复测 F12（会话 82 / 系统 19）：方案写「审批通过后生成整改通知单」，实际一提交就生成了。
 *
 * 原因在平台：审批人解析不出来（按单据上的人员项审，而那一项没填）时，节点按 emptyPolicy 处理；
 * 我们生成的节点一律是 skip（自动跳过），唯一的一步被跳过，流程当场结束、算审批通过，生成规则跟着触发。
 * 客户看不到任何痕迹，等于「没人审就过了」。
 *
 * 生成侧的办法：按人员项找审批人的那一步，那个人员项设成必填——提交时必须选人，这一步就一定有人审。
 * 复测 F14（HK14 · 一般）：以前只管主流程、分支里的不管——会话 85「超过三千要厂长」在分支里，空着就跳过、立刻通过；
 * 会话 86 的「教研组长」在主流程上却是必填，两边不一致。现在审批用的人员项一律必填（分支里的也是）。
 * 纯规则、不调模型。
 */
final class ApproverFields
{
    /**
     * @param  Blueprint|null  $before  给了就只管这次新加 / 改过审批人的步骤（修改时用，不顺手改老系统别处）
     * @return array{blueprint: Blueprint, labels: list<string>, amounts: list<string>, self_defaults: list<string>}  labels：「单据名 · 项名」
     */
    public static function requireTopLevel(Blueprint $bp, ?Blueprint $before = null): array
    {
        $old = [];
        foreach ($before !== null ? $before->approvalFlows() : [] as $flow) {
            foreach (ApprovalWish::approvalNodes(is_array($flow['flow']['nodes'] ?? null) ? $flow['flow']['nodes'] : []) as $node) {
                if (is_array($node)) {
                    $old[(string) ($flow['__columnKey'] ?? '').'|'.(string) ($node['id'] ?? '').'|'.self::fieldRef($node)] = true;
                }
            }
        }
        $labels = [];
        $selfDefaults = [];
        $forms = $bp->forms();
        $changed = false;
        foreach ($bp->approvalFlows() as $flow) {
            $key = (string) ($flow['__columnKey'] ?? '');
            if (! isset($forms[$key]['fieldSchema']) || ! is_array($forms[$key]['fieldSchema'])) {
                continue;
            }
            foreach (ApprovalWish::approvalNodes(is_array($flow['flow']['nodes'] ?? null) ? $flow['flow']['nodes'] : []) as $node) {
                if (! is_array($node) || ($node['type'] ?? '') !== 'approval' || (string) ($node['approver']['mode'] ?? '') !== 'memberField') {
                    continue;
                }
                $ref = self::fieldRef($node);
                if ($ref === '') {
                    continue;
                }
                $isOld = $before !== null && isset($old[$key.'|'.(string) ($node['id'] ?? '').'|'.$ref]);
                foreach ($forms[$key]['fieldSchema'] as $i => $f) {
                    if (! is_array($f) || ! in_array($ref, [(string) ($f['id'] ?? ''), (string) ($f['code'] ?? ''), (string) ($f['key'] ?? '')], true)) {
                        continue;
                    }
                    // 复测 F22（HK22 · S2）：老步骤也不能「默认填当前登录人」（提交人就是审批人 = 一提交就通过）——这一处老系统也改，并照实说
                    if ($isOld) {
                        if (($f['specialSettings']['defaultCurrentAccount'] ?? false) === true) {
                            $forms[$key]['fieldSchema'][$i]['specialSettings']['defaultCurrentAccount'] = false;
                            $selfDefaults[] = (string) ($flow['form_name'] ?? $key).' · '.(string) ($f['label'] ?? $ref);
                            $changed = true;
                        }
                        break;
                    }
                    if (($f['specialSettings']['defaultCurrentAccount'] ?? false) === true) {
                        $selfDefaults[] = (string) ($flow['form_name'] ?? $key).' · '.(string) ($f['label'] ?? $ref);
                    }
                    if (($f['parentId'] ?? null) === null && ($f['required'] ?? false) !== true && ($f['readonly'] ?? false) !== true) {
                        $forms[$key]['fieldSchema'][$i]['required'] = true;
                        $labels[] = (string) ($flow['form_name'] ?? $key).' · '.(string) ($f['label'] ?? $ref);
                        $changed = true;
                    }
                    // 复测 F22（HK22 · S2，审批不可绕过）：审批人员项不能默认填「当前登录人」、也不能让填单人选自己——
                    // 不然提交人就是审批人，平台按 autoApprove = initiator 当场通过（等于没人审）
                    $ss = is_array($f['specialSettings'] ?? null) ? $f['specialSettings'] : [];
                    if (($ss['defaultCurrentAccount'] ?? false) === true || ($ss['allowSelf'] ?? true) !== false) {
                        $ss['defaultCurrentAccount'] = false;
                        $ss['allowSelf'] = false;
                        $forms[$key]['fieldSchema'][$i]['specialSettings'] = $ss;
                        $changed = true;
                    }
                    break;
                }
            }
        }

        // 复测 F22（HK22 · 审批不可绕过）：按金额分档的那一项空着时，两个分支都不满足，单子落进空的「其它情况」直接通过。
        // 分档用的数字项（不是公式算的）设成必填；修改时只管这次新加的分档
        $oldTier = [];
        foreach ($before !== null ? $before->approvalFlows() : [] as $flow) {
            foreach (ApprovalWish::rules(is_array($flow['flow']['nodes'] ?? null) ? $flow['flow']['nodes'] : []) as $r) {
                $oldTier[(string) ($flow['__columnKey'] ?? '').'|'.(string) ($r['fieldId'] ?? '')] = true;
            }
        }
        $amounts = [];
        foreach ($bp->approvalFlows() as $flow) {
            $key = (string) ($flow['__columnKey'] ?? '');
            if (! isset($forms[$key]['fieldSchema']) || ! is_array($forms[$key]['fieldSchema'])) {
                continue;
            }
            foreach (ApprovalWish::rules(is_array($flow['flow']['nodes'] ?? null) ? $flow['flow']['nodes'] : []) as $r) {
                $fid = (string) ($r['fieldId'] ?? '');
                if ($fid === '' || ! is_numeric($r['value'] ?? null) || isset($oldTier[$key.'|'.$fid])) {
                    continue;
                }
                foreach ($forms[$key]['fieldSchema'] as $i => $f) {
                    if (! is_array($f) || ! in_array($fid, [(string) ($f['id'] ?? ''), (string) ($f['code'] ?? ''), (string) ($f['key'] ?? '')], true)) {
                        continue;
                    }
                    if (($f['parentId'] ?? null) === null && ($f['required'] ?? false) !== true && ($f['readonly'] ?? false) !== true
                        && ! \App\Domain\Generation\DocRules\DocRuleFields::formula($f)) {
                        $forms[$key]['fieldSchema'][$i]['required'] = true;
                        $amounts[] = (string) ($flow['form_name'] ?? $key).' · '.(string) ($f['label'] ?? $fid);
                        $changed = true;
                    }
                    break;
                }
            }
        }

        $out = $changed ? $bp->with('forms', $forms) : $bp;
        // 复测 F23（HK23 · G-9）：审批人解析不出来（人员项空着、指定的人 / 角色没人）时，节点按 emptyPolicy 处理。
        // 以前一律 skip（自动跳过）：平台不在服务端校验必填时，走接口不填审批人的单子就零人审批通过。
        // 现在按单上人员项 / 指定成员 / 角色审的节点默认 pause（流程暂停，等人处理），绝不自动通过；
        // 按上级找人的节点（直属上级、第 N 级上级）这里仍给 skip，由 StepDefaults 统一改成 pause（2026-12-25，只改那以后首次生成的系统）。
        // 以前写「暂停会把老板自己的单子永远卡住」不成立：层级不够时平台停在最顶层部门，老板找到的就是自己，按 autoApprove 自动通过；
        // 真会停住的是部门没设负责人、提交人没分部门，设好以后可以退回重交。
        // 修改时只管这次新加 / 改过审批人的步骤，老系统原样不动。
        $oldSig = [];
        foreach ($before !== null ? $before->approvalFlows() : [] as $flow) {
            foreach (ApprovalWish::approvalNodes(is_array($flow['flow']['nodes'] ?? null) ? $flow['flow']['nodes'] : []) as $node) {
                if (is_array($node)) {
                    $oldSig[(string) ($flow['__columnKey'] ?? '').'|'.(string) ($node['id'] ?? '')] = json_encode($node['approver'] ?? null);
                }
            }
        }
        $flows = $out->approvalFlows();
        $paused = [];
        foreach ($flows as $i => $flow) {
            if (! is_array($flow) || ! is_array($flow['flow']['nodes'] ?? null)) {
                continue;
            }
            $key = (string) ($flow['__columnKey'] ?? '');
            $flows[$i]['flow']['nodes'] = self::pauseEmpty($flow['flow']['nodes'], $key, $before !== null ? $oldSig : null, $paused);
        }
        if ($paused !== [] || $flows !== $out->approvalFlows()) { // 缺口 1（G1）：只去掉了自动同意也要落下
            $out = $out->with('approval_flows', $flows);
        }

        return ['blueprint' => $out, 'labels' => array_values(array_unique($labels)), 'amounts' => array_values(array_unique($amounts)), 'self_defaults' => array_values(array_unique($selfDefaults)), 'paused' => $paused];
    }

    /** 复测 F23（HK23 · G-9）：哪些审批人来源在找不到人时要暂停（不自动跳过） */
    public const PAUSE_MODES = ['memberField', 'member', 'role'];

    /** 复测 F23（HK23 · G-9）：新建审批节点时「审批人为空」的默认处理 */
    public static function emptyPolicyFor(string $mode): string
    {
        return in_array($mode, self::PAUSE_MODES, true) ? 'pause' : 'skip';
    }

    /**
     * 缺口 1（G1）：新建审批节点的「自动同意」。按单上人员项 / 指定成员 / 角色审的不自动同意——
     * 写了「发起人本人自动同意」，提交人把自己选成审批人（或自己就在那个角色里）就当场通过，等于没人审。
     * 按上级找人的（直属上级、第 N 级上级）照旧：发起人是自己上级时省掉一次无意义的点击。
     *
     * @return list<string>
     */
    public static function autoApproveFor(string $mode): array
    {
        return in_array($mode, self::PAUSE_MODES, true) ? [] : ['initiator'];
    }

    /**
     * @param  array<string, string>|null  $oldSig  修改时：老蓝本里每一步的审批人配置（没变的步骤不动）；null = 新建的系统，全部按默认
     * @param  list<string>  $paused
     */
    private static function pauseEmpty(array $nodes, string $key, ?array $oldSig, array &$paused): array
    {
        foreach ($nodes as $i => $node) {
            if (! is_array($node)) {
                continue;
            }
            if ((($node['type'] ?? '') === 'approval' || isset($node['approver'])) && in_array((string) ($node['approver']['mode'] ?? ''), self::PAUSE_MODES, true)) {
                $sig = $key.'|'.(string) ($node['id'] ?? '');
                $old = $oldSig !== null && isset($oldSig[$sig]) && $oldSig[$sig] === json_encode($node['approver'] ?? null);
                $policy = (string) ($node['advanced']['emptyPolicy'] ?? 'skip');
                if (! $old && ($policy === 'skip' || $policy === '')) {
                    $adv = is_array($node['advanced'] ?? null) ? $node['advanced'] : ['autoApprove' => self::autoApproveFor((string) ($node['approver']['mode'] ?? '')), 'emptyPolicyMembers' => []];
                    $adv['emptyPolicy'] = 'pause';
                    $nodes[$i]['advanced'] = $adv;
                    $paused[] = $key.' · '.(string) ($node['name'] ?? '');
                }
                // 缺口 1（G1）：这次新建 / 改过审批人的人员项、指定成员、角色步骤，不再「发起人本人自动同意」；老系统没动的步骤原样不动
                $auto = $nodes[$i]['advanced']['autoApprove'] ?? null;
                if (! $old && is_array($auto) && in_array('initiator', $auto, true)) {
                    $nodes[$i]['advanced']['autoApprove'] = array_values(array_filter($auto, static fn ($r): bool => $r !== 'initiator'));
                }
            }
            foreach ((array) ($node['branches'] ?? []) as $b => $branch) {
                if (is_array($branch) && is_array($branch['children'] ?? null)) {
                    $nodes[$i]['branches'][$b]['children'] = self::pauseEmpty($branch['children'], $key, $oldSig, $paused);
                }
            }
        }

        return $nodes;
    }

    /**
     * 复测 F22（HK22 · S2）：这张单的审批里当审批人用的人员项（按人员项找审批人的步骤，分支里的也算）。
     *
     * @return array<string, string>  字段 id => 名字
     */
    public static function ids(Blueprint $bp, string $formKey): array
    {
        $refs = [];
        foreach ($bp->approvalFlows() as $flow) {
            if (! is_array($flow) || (string) ($flow['__columnKey'] ?? '') !== $formKey) {
                continue;
            }
            foreach (ApprovalWish::approvalNodes(is_array($flow['flow']['nodes'] ?? null) ? $flow['flow']['nodes'] : []) as $node) {
                if (is_array($node) && (string) ($node['approver']['mode'] ?? '') === 'memberField' && ($ref = self::fieldRef($node)) !== '') {
                    $refs[$ref] = true;
                }
            }
        }
        if ($refs === []) {
            return [];
        }
        $out = [];
        foreach ($bp->fields($formKey) as $f) {
            if (! is_array($f)) {
                continue;
            }
            foreach (['id', 'code', 'key'] as $k) {
                if ((string) ($f[$k] ?? '') !== '' && isset($refs[(string) $f[$k]])) {
                    $out[(string) ($f['id'] ?? $f[$k])] = (string) ($f['label'] ?? '');
                    break;
                }
            }
        }

        return $out;
    }

    private static function fieldRef(array $node): string
    {
        $a = is_array($node['approver'] ?? null) ? $node['approver'] : [];

        return (string) (($a['memberFieldId'] ?? '') !== '' ? $a['memberFieldId'] : ($a['memberFieldCode'] ?? ''));
    }
}
