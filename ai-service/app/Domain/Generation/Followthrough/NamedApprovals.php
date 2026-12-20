<?php

namespace App\Domain\Generation\Followthrough;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\DocRules\DocRules;
use App\Domain\Generation\Modify\BlueprintPatcher;
use Throwable;

/**
 * 复测 F11 · 阻塞②（生成侧）：建系统时客户第一句点了「服务费超过3000元的订单要门店店长审批」，
 * 生成出来却是 5000 / 1000 分级、部门负责人和总经理审，能力匹配还判了「满足」。
 *
 * 审批骨架是固定的几套（amount_threshold 只有两档、步骤固定是部门负责人 / 总经理），模型选骨架表达不了「超过 3000 走门店店长」。
 * 所以第一次展开产物之后，由程序把客户点名的要求补进审批流（只补蓝本里确定没有的）：
 *  - 认出是哪张单据（话里点了单据名，或按「服务费」对上单据上的数字项），不是流程单据的不动；
 *  - 角色：单据上有这个名字的人员项就用它；没有就加一个人员项（「门店店长」，填单时选），审批按这一项找人——
 *    平台审批人只能是主管层级、单据上的人员项或发起人，没有按职务名找人的办法；
 *  - 档位：在第一步后面加一个条件分支「服务费金额 > 3000」，满足时多走「门店店长审批」；没有档位的，在最后加一步。
 * 做不了的（认不出单据、没有能比较的数字项）不硬做，由 Followthrough 在回复里照实说还没做到。
 */
final class NamedApprovals
{
    /** 给产物阶段提示词的一段：客户点名的审批要求（照原话，不要自己编别的档） */
    public static function promptText(string $intent): string
    {
        $lines = [];
        foreach (ApprovalWish::wishes($intent) as $w) {
            $lines[] = '- 「'.ApprovalWish::describe($w).'」'
                .($w['roles'] !== [] ? '：要「'.implode('」「', $w['roles']).'」审' : '')
                .(($w['number'] ?? null) !== null ? '；档位是 '.(in_array($w['op'], ['lt', 'lte'], true) ? '不超过 ' : '超过 ').ApprovalWish::fmt((float) $w['number']).(string) $w['unit'] : '');
        }
        if ($lines === []) {
            return '';
        }

        return "客户点名的审批要求（照原话落，不许改数、不许换人）：\n".implode("\n", $lines)
            ."\n这几张单据：客户只说了一个档位的，选 single_approver，不要选 amount_threshold 自己再编 1000 / 5000 之类的档；"
            .'单据上有这个角色的人员项就用 owner_then_leader / memberField 指向它。客户点的档位和角色，程序会在展开后按原话补成条件分支。'
            .'客户没点名的步骤（直属上级、部门负责人）不要加；同一个人不要审两次；两档的边界不要重叠（不超过 2000 和超过 2000，不是 ≤2000 和 ≥2000）。';
    }

    /**
     * @return array{blueprint: Blueprint, notes: list<string>}
     */
    public static function enforce(Blueprint $bp, string $intent, BlueprintPatcher $patcher): array
    {
        $notes = [];
        foreach (ApprovalWish::wishes($intent) as $wish) {
            try {
                $c = ApprovalWish::check($bp, $wish);
                if ($c['status'] !== 'unmet') {
                    continue;
                }
                $form = $c['form'] ?? ApprovalWish::formFor($bp, array_values($bp->approvalFlows()), $wish);
                if ($form === null || ! self::isFlowForm($bp, $form) || $wish['roles'] === []) {
                    continue;
                }
                // 复测 F20（HK20 · B-S1）：模型按别的数分了档（8000），这个人已经在那一档里——改原分支的门槛，不再叠一个条件节点
                // （叠出来的：两万的单子老板审两次，九千的单子只有老板审）。改完逐档核（TierPaths），对不上就不改
                $moved = self::retarget($bp, $form, $wish);
                if ($moved !== null && ApprovalWish::check($moved[0], $wish, [$form])['status'] !== 'unmet'
                    && count(TierPaths::problems($moved[0], $form, [$intent])) <= count(TierPaths::problems($bp, $form, [$intent]))) {
                    $bp = $moved[0];
                    $notes[] = $moved[1];

                    continue;
                }
                [$ops, $note] = self::opsFor($bp, $form, $wish);
                if ($ops === []) {
                    continue;
                }
                $result = $patcher->apply($bp, $ops);
                if (! $result['validation']->passed()) {
                    continue;
                }
                $after = $result['blueprint'];
                // 补完再核一遍：还是对不上就不留（不制造半截的流程）
                if (ApprovalWish::check($after, $wish, [$form])['status'] === 'unmet') {
                    continue;
                }
                // 复测 F20（HK20 · B-S1）：叠上去以后逐档核——多出重复审批人、哪一档少了点名的人，就不叠（由 Followthrough 照实说没做到）
                // （按问题本身比，不看括号里「现在是 …」的路径；后面 trimTiered 还会去掉骨架自带的步骤，中间态多出来的「还要直属上级」不算新问题）
                $kinds = static fn (array $lines): array => array_map(static fn (string $l): string => (string) preg_replace('/（现在是[^）]*）/u', '', $l), $lines);
                if (array_diff($kinds(TierPaths::problems($after, $form, [$intent])), $kinds(TierPaths::problems($bp, $form, [$intent]))) !== []) {
                    continue;
                }
                $bp = $after;
                $notes[] = $note;
            } catch (Throwable) {
                continue;
            }
        }

        // 复测 F23（HK23 · G-3）：同一张单的几档（「不够两万业务经理批，够两万总经理批」）一档一档单独叠都会和骨架步骤重复
        // （骨架顶层已有一步按业务经理审），逐个都被上面拒了。按单据合起来叠一次，再去掉骨架多出的步骤 / 重复的人，
        // 每档都对上（TierPaths 没有问题、每条要求都 ok）才留，否则不动，由 Followthrough 照实说没做到
        try {
            [$bp, $more] = self::enforceTogether($bp, $intent, $patcher);
            array_push($notes, ...$more);
        } catch (Throwable) {
        }

        // 复测 F18（HK18 · G-A3，原则 P1）：门槛没认准时，生成侧不能自己定阈值——模型按自定的数做的「需店长审批 = IF(总金额 >= 5000…)」去掉
        try {
            [$bp, $more] = self::dropGuessedThresholds($bp, ApprovalWish::wishes($intent), $patcher);
            array_push($notes, ...$more);
        } catch (Throwable) {
        }

        // 复测 F12（HK12 轻微）：「盘点差异单要部门经理和财务主管确认」——客户把这张单的审批人说全了，
        // 骨架却在前面多塞了「直属上级」「部门负责人」两步。点名的人都在（按人员项审）时，没点名的按主管层级审的顶层步骤去掉
        foreach (ApprovalWish::wishes($intent) as $wish) {
            try {
                [$bp, $note] = self::trimExtra($bp, $wish, $patcher);
                if ($note !== '') {
                    $notes[] = $note;
                }
            } catch (Throwable) {
                continue;
            }
        }
        // 复测 F13（HK13 阻塞①）：带档位的，按单据合起来看（「≤2000 组长，超过的院长」是一张单的两档）
        try {
            [$bp, $more] = self::trimTiered($bp, ApprovalWish::wishes($intent), $patcher);
            array_push($notes, ...$more);
        } catch (Throwable) {
        }
        // 复测 F16（HK16 · G-A1）：同一个人在同一条审批路径上只审一次（「负责人确认」按店长审，≤3000 分支里又是「店长审批」）
        try {
            [$bp, $more] = self::dedupeRoles($bp, ApprovalWish::wishes($intent));
            array_push($notes, ...$more);
        } catch (Throwable) {
        }
        // 复测 F20（HK20 · G-4）：正好落在门槛上的那一张——「及以上 / 起」是 ≥，「过 / 超过 / 上了」是 >：流程按客户的说法，表单上判档的公式跟着流程
        try {
            $bp = self::alignEquality($bp, ApprovalWish::wishes($intent), $intent);
            $bp = self::alignFormulas($bp);
        } catch (Throwable) {
        }
        // 复测 F24（HK24 · H24-S1）：追问卡里采纳的「超过合同金额一半时加签校长」——单上有按它算的是否项（「是否需校长加签」）时，
        // 落成条件分支「是否需校长加签 = 是 → 校长」；落不了的不硬做，由 ApprovalGuard 照实报
        try {
            [$bp, $more] = self::enforceAdopted($bp, $patcher);
            array_push($notes, ...$more);
        } catch (Throwable) {
        }
        // 复测 F24（平台风险 P4）：分档字段没值（公式项走接口不传、必填服务端不拦）时所有档都不中，单子会不经任何人审批直接通过——
        // 补一条「X 没填 → 最高档的人审批」兜底
        try {
            [$bp, $more] = self::guardEmptyTier($bp, $patcher);
            array_push($notes, ...$more);
        } catch (Throwable) {
        }

        return ['blueprint' => $bp, 'notes' => $notes];
    }

    /**
     * 复测 F24（HK24 · H24-S1）：采纳答案里点名角色 + 条件的审批（「退费金额超过合同金额一半时，无论金额大小都加签校长」）。
     * 平台条件不能拿两个字段比，借单上按它算好的是否项（单选 / 下拉，有「是」这个选项，名字里有这个人或「加签 / 特批 / 审批」，
     * 公式引用了条件里说到的项）：加一个条件分支「X = 是 → 这个人审批」。这个人已经在某一档里时，只放进没有他的那几档（不让同一个人审两次）。
     * 加完再核：这条采纳答案不再报、TierPaths 没有变差、结构不变量不变差，才留。
     *
     * @return array{0: Blueprint, 1: list<string>}
     */
    public static function enforceAdopted(Blueprint $bp, BlueprintPatcher $patcher): array
    {
        $notes = [];
        foreach (ApprovalGuard::adopted($bp) as $p) {
            $role = (string) ($p['role'] ?? '');
            $cond = (string) ($p['cond'] ?? '');
            if ($role === '' || $cond === '') {
                continue;
            }
            foreach ($bp->approvalFlows() as $flow) {
                $form = (string) ($flow['__columnKey'] ?? '');
                if ($form === '' || ($p['form'] !== '' && $p['form'] !== $form)) {
                    continue;
                }
                $fields = $bp->fields($form);
                $flag = self::flagField($fields, $role, $cond);
                if ($flag === null) {
                    continue;
                }
                $member = self::memberField($fields, $role);
                $ops = [];
                if ($member === null) {
                    $code = 'appr_role_'.substr(md5($form.$role), 0, 6);
                    $ops[] = ['op' => 'add_field', 'formKey' => $form, 'field' => ['key' => $code, 'label' => $role, 'type' => 'member_picker', 'required' => true]];
                } else {
                    $code = (string) ($member['code'] ?? $member['key'] ?? $member['id'] ?? '');
                }
                $label = (string) ($flag['label'] ?? '');
                $ops[] = ['op' => 'add_condition_branch', 'formKey' => $form, 'fieldId' => (string) $flag['id'], 'operator' => 'eq', 'value' => '是',
                    'name' => mb_substr($label.'为是', 0, 30), 'steps' => [['name' => $role.'审批', 'approver' => ['mode' => 'memberField', 'memberFieldCode' => $code, 'strategy' => 'all']]]];
                $result = $patcher->apply($bp, $ops);
                if (! $result['validation']->passed()) {
                    continue;
                }
                $after = self::nestBesideRole($result['blueprint'], $form, $role, $bp);
                $still = array_filter(ApprovalGuard::adopted($after), static fn (array $q): bool => ($q['role'] ?? '') === $role && ($q['cond'] ?? '') === $cond);
                if ($still !== [] || count(TierPaths::problems($after, $form, [])) > count(TierPaths::problems($bp, $form, []))
                    || count(ApprovalGuard::structural($after)) > count(ApprovalGuard::structural($bp))) {
                    continue;
                }
                $bp = $after;
                $notes[] = '按您在追问里选的「'.$cond.'时加'.$role.'」：「'.DocRules::formName($bp, $form).'」的审批里加了「'.$label.'」为「是」时走「'.$role.'审批」'
                    .'（平台的审批条件不能拿两项直接比，按单上算好的「'.$label.'」来判断）。';
                break;
            }
        }

        return [$bp, $notes];
    }

    /** 单上按条件算好的是否项：单选 / 下拉、有「是」选项、名字里有这个人或「加签 / 特批 / 审批」，有公式的话公式要引用条件里说到的项 */
    private static function flagField(array $fields, string $role, string $cond): ?array
    {
        foreach ($fields as $f) {
            if (! is_array($f) || ! in_array((string) ($f['type'] ?? ''), ['radio', 'select'], true) || ($f['parentId'] ?? null) !== null) {
                continue;
            }
            $label = (string) ($f['label'] ?? '');
            $opts = array_map(static fn ($o): string => trim((string) (is_array($o) ? ($o['label'] ?? '') : $o)), (array) ($f['specialSettings']['options'] ?? []));
            if (! in_array('是', $opts, true) || (! str_contains($label, $role) && preg_match('/加签|特批|审批|加审|会签/u', $label) !== 1)) {
                continue;
            }
            $formula = \App\Domain\Generation\Modify\FormulaChain::formulaOf($f);
            if ($formula !== '') {
                $refs = preg_match_all('/\[([^\]]+)\]/u', $formula, $m) > 0 ? $m[1] : [];
                $hit = 0;
                foreach ($refs as $r) {
                    $r = trim((string) preg_replace('/[（(][^）)]*[）)]/u', '', (string) preg_replace('/^.*-/u', '', (string) $r)));
                    if (mb_strlen($r) >= 2 && str_contains($cond, $r)) {
                        $hit++;
                    }
                }
                if ($hit === 0) {
                    continue;
                }
            }

            return $f;
        }

        return null;
    }

    /**
     * 刚加在最后的那个条件节点：这个人已经在某些档的分支里审了（「> 3000 校长」），就把它挪进其余有审批步骤、却没有他的档里
     * （「≤ 3000 课程主管」之后），免得 > 3000 又要加签的单子校长审两次。没有分档的原样放在最后。
     */
    private static function nestBesideRole(Blueprint $bp, string $form, string $role, Blueprint $before): Blueprint
    {
        $flows = $bp->approvalFlows();
        foreach ($flows as $i => $flow) {
            if ((string) ($flow['__columnKey'] ?? '') !== $form) {
                continue;
            }
            $nodes = is_array($flow['flow']['nodes'] ?? null) ? $flow['flow']['nodes'] : [];
            $last = end($nodes);
            if (! is_array($last) || ($last['type'] ?? '') !== 'condition') {
                return $bp;
            }
            $rest = array_slice($nodes, 0, -1);
            $withRole = false;
            $targets = [];
            foreach ($rest as $ni => $n) {
                foreach (is_array($n) ? (array) ($n['branches'] ?? []) : [] as $bi => $b) {
                    if (! is_array($b) || ! empty($b['isDefault']) || ApprovalWish::approvalNodes((array) ($b['children'] ?? [])) === []) {
                        continue;
                    }
                    if (ApprovalAnswers::covered(['flow' => ['nodes' => (array) ($b['children'] ?? [])]], $role)) {
                        $withRole = true;
                    } else {
                        $targets[] = [$ni, $bi];
                    }
                }
            }
            if (! $withRole || $targets === []) {
                return $bp;
            }
            foreach ($targets as $k => [$ni, $bi]) {
                $copy = $last;
                if ($k > 0) {
                    // 每个分支里一份，节点编号不能撞
                    $copy = self::suffixIds($copy, '_'.$k);
                }
                $rest[$ni]['branches'][$bi]['children'][] = $copy;
            }
            $flows[$i]['flow']['nodes'] = array_values($rest);

            return $bp->with('approval_flows', $flows);
        }

        return $bp;
    }

    private static function suffixIds(array $node, string $suffix): array
    {
        if (isset($node['id'])) {
            $node['id'] = (string) $node['id'].$suffix;
        }
        foreach ((array) ($node['branches'] ?? []) as $bi => $b) {
            if (! is_array($b)) {
                continue;
            }
            $node['branches'][$bi]['id'] = (string) ($b['id'] ?? 'br').$suffix;
            foreach ((array) ($b['condition']['rules'] ?? []) as $ri => $r) {
                if (is_array($r) && isset($r['id'])) {
                    $node['branches'][$bi]['condition']['rules'][$ri]['id'] = (string) $r['id'].$suffix;
                }
            }
            foreach ((array) ($b['children'] ?? []) as $ci => $c) {
                if (is_array($c)) {
                    $node['branches'][$bi]['children'][$ci] = self::suffixIds($c, $suffix);
                }
            }
        }

        return $node;
    }

    /**
     * 复测 F24（平台风险 P4）：审批流的每一步都在按数字分档的条件分支里、主线上没有一步审批——分档那一项没值时（公式项走接口不传，
     * 必填平台服务端不拦）每个条件都不中，单子不经任何人审批就通过。补一个条件节点「X 没填 → 最高档的人审批」，其余情况照常往下走。
     * 只补这次建出来的分档（最高档按 > / ≥ 门槛最大的那一支），原来就有兜底、或主线上本来就有审批的不动。
     *
     * @return array{0: Blueprint, 1: list<string>}
     */
    public static function guardEmptyTier(Blueprint $bp, BlueprintPatcher $patcher, ?array $onlyForms = null): array
    {
        $notes = [];
        foreach ($bp->approvalFlows() as $flow) {
            $form = (string) ($flow['__columnKey'] ?? '');
            $nodes = is_array($flow['flow']['nodes'] ?? null) ? $flow['flow']['nodes'] : [];
            if ($form === '' || $nodes === []) {
                continue;
            }
            // 缺口 1（G1）：对话修改时只补这一轮改过审批的单据（$onlyForms），别的单据原样不动
            if ($onlyForms !== null && ! in_array($form, $onlyForms, true)) {
                continue;
            }
            $top = null;
            $field = null;
            $topValue = null;
            $mainline = false;
            $skip = false;
            foreach ($nodes as $n) {
                if (! is_array($n)) {
                    continue;
                }
                if (($n['type'] ?? '') === 'approval') {
                    $mainline = true;
                }
                if (($n['type'] ?? '') !== 'condition') {
                    continue;
                }
                foreach ((array) ($n['branches'] ?? []) as $b) {
                    if (! is_array($b)) {
                        continue;
                    }
                    if (! empty($b['isDefault']) && ApprovalWish::approvalNodes((array) ($b['children'] ?? [])) !== []) {
                        $mainline = true;
                    }
                    foreach ((array) ($b['condition']['rules'] ?? []) as $r) {
                        if (! is_array($r)) {
                            continue;
                        }
                        $op = (string) ($r['operator'] ?? '');
                        if ($op === 'empty') {
                            $skip = true;
                        }
                        if (! in_array($op, ['gt', 'gte'], true) || ! is_numeric($r['value'] ?? null)) {
                            continue;
                        }
                        $kids = ApprovalWish::approvalNodes((array) ($b['children'] ?? []));
                        if ($kids !== [] && ($topValue === null || (float) $r['value'] > $topValue)) {
                            [$top, $field, $topValue] = [$kids[count($kids) - 1], (string) ($r['fieldId'] ?? ''), (float) $r['value']];
                        }
                    }
                }
            }
            if ($mainline || $skip || $top === null || $field === '') {
                continue;
            }
            $approver = is_array($top['approver'] ?? null) ? $top['approver'] : [];
            $mode = (string) ($approver['mode'] ?? '');
            $step = ['name' => (string) ($top['name'] ?? '审批'), 'approver' => array_filter([
                'mode' => $mode,
                'memberFieldId' => (string) ($approver['memberFieldId'] ?? ''),
                'deptLeaderLevel' => $approver['deptLeaderLevel'] ?? null,
                'members' => $approver['members'] ?? null,
                'roles' => $approver['roles'] ?? null,
                'strategy' => (string) ($approver['strategy'] ?? 'all'),
            ], static fn ($v): bool => $v !== null && $v !== '' && $v !== [])];
            if ($mode === 'memberField') {
                foreach ($bp->fields($form) as $f) {
                    if (is_array($f) && (string) ($f['id'] ?? '') === (string) ($approver['memberFieldId'] ?? '')) {
                        $step['approver']['memberFieldCode'] = (string) ($f['code'] ?? $f['key'] ?? $f['id']);
                    }
                }
            }
            $label = '';
            foreach ($bp->fields($form) as $f) {
                if (is_array($f) && (string) ($f['id'] ?? '') === $field) {
                    $label = (string) ($f['label'] ?? '');
                }
            }
            if ($label === '') {
                continue;
            }
            $result = $patcher->apply($bp, [['op' => 'add_condition_branch', 'formKey' => $form, 'fieldId' => $field, 'operator' => 'empty', 'value' => '',
                'name' => mb_substr($label.'没填', 0, 30), 'steps' => [$step]]]);
            if (! $result['validation']->passed()) {
                continue;
            }
            $after = $result['blueprint'];
            if (count(ApprovalGuard::structural($after)) > count(ApprovalGuard::structural($bp))) {
                continue;
            }
            $bp = $after;
            $notes[] = '「'.DocRules::formName($bp, $form).'」按「'.$label.'」分档审批：'.$label.'没填的单子（比如走接口提交没带值）哪一档都不中，会不经人审批就通过，'
                .'所以加了一条兜底——没填时走「'.(string) ($top['name'] ?? '审批').'」。';
        }

        return [$bp, $notes];
    }

    /**
     * 复测 F23（HK23 · G-3）：一张单上还没对上的几档一起叠，叠完去骨架多余步骤、去重复的人；每档都对上才留。
     *
     * @return array{0: Blueprint, 1: list<string>}
     */
    private static function enforceTogether(Blueprint $bp, string $intent, BlueprintPatcher $patcher): array
    {
        $byForm = [];
        foreach (ApprovalWish::wishes($intent) as $wish) {
            if (($wish['number'] ?? null) === null || $wish['roles'] === []) {
                continue;
            }
            $c = ApprovalWish::check($bp, $wish);
            if ($c['status'] !== 'unmet') {
                continue;
            }
            $form = $c['form'] ?? ApprovalWish::formFor($bp, array_values($bp->approvalFlows()), $wish);
            if ($form !== null && self::isFlowForm($bp, $form)) {
                $byForm[$form][] = $wish;
            }
        }
        $notes = [];
        foreach ($byForm as $form => $wishes) {
            if (count($wishes) < 2) {
                continue;
            }
            $try = $bp;
            $added = [];
            foreach ($wishes as $wish) {
                [$ops, $note] = self::opsFor($try, $form, $wish);
                $result = $ops === [] ? null : $patcher->apply($try, $ops);
                if ($result === null || ! $result['validation']->passed()) {
                    continue 2;
                }
                $try = $result['blueprint'];
                $added[] = $note;
            }
            $all = ApprovalWish::wishes($intent);
            [$try, $trim] = self::trimTiered($try, $all, $patcher);
            [$try, $dedupe] = self::dedupeRoles($try, $all);
            foreach ($wishes as $wish) {
                if (ApprovalWish::check($try, $wish, [$form])['status'] !== 'ok') {
                    continue 2;
                }
            }
            if (TierPaths::problems($try, $form, [$intent]) !== [] || count(ApprovalGuard::structural($try)) > count(ApprovalGuard::structural($bp))) {
                continue;
            }
            $bp = $try;
            array_push($notes, ...$added, ...$trim, ...$dedupe);
        }

        return [$bp, $notes];
    }

    /**
     * 复测 F16（HK16 · G-A1）：同一个审批人（同一个人员项 / 同一级主管）在同一条路径上出现两次，去掉一次。
     *  - 客户给这个角色点了金额档（「不超过三千元由店长审批」）、顶层又有一步按它审：去掉顶层那步（超过的单子按原话只走区域经理）；
     *  - 其它情况：留前面那一步，去掉路径上后面重复的；分支去空了、整个条件里都没有步骤了，就把条件也去掉。
     * 去完再核一遍：原来核对是 ok 的要求，去完要还是 ok，否则这张单不动。
     *
     * 复测 F17（HK17 · G-A4）：对话修改审批后也去重，但只去「同一个人、同一件事」（两步都是「站长审批」）；
     * 同一个人干两件事（「区域经理分派」→ … →「区域经理审核」）是客户要的，不去（$sameTaskOnly）。
     *
     * @param  list<array>  $wishes
     * @return array{0: Blueprint, 1: list<string>}
     */
    public static function dedupeRoles(Blueprint $bp, array $wishes = [], bool $sameTaskOnly = false): array
    {
        $flows = $bp->approvalFlows();
        $notes = [];
        $changed = false;
        foreach ($flows as $i => $f) {
            if (! is_array($f) || ! is_array($f['flow']['nodes'] ?? null)) {
                continue;
            }
            $form = (string) ($f['__columnKey'] ?? '');
            $nodes = (array) $f['flow']['nodes'];
            $okBefore = [];
            foreach ($wishes as $w) {
                if (ApprovalWish::check($bp, $w, [$form])['status'] === 'ok') {
                    $okBefore[] = $w;
                }
            }
            $tieredRoles = [];
            foreach ($wishes as $w) {
                if (($w['number'] ?? null) !== null) {
                    foreach ((array) $w['roles'] as $r) {
                        $tieredRoles[] = (string) $r;
                    }
                }
            }
            $tries = [];
            // A：顶层那步按的人，在后面的分支里又出现，且客户给这个角色点过金额档 → 去掉顶层那步
            $top = [];
            foreach ($nodes as $n) {
                if (is_array($n) && ($n['type'] ?? '') === 'approval' && ($sig = self::approverSig($n, $sameTaskOnly)) !== null) {
                    $top[$sig][] = $n;
                }
            }
            $dropTop = [];
            foreach ($nodes as $n) {
                if (! is_array($n) || ($n['type'] ?? '') !== 'condition') {
                    continue;
                }
                foreach (ApprovalWish::approvalNodes([$n]) as $inner) {
                    $sig = self::approverSig($inner, $sameTaskOnly);
                    if ($sig !== null && isset($top[$sig]) && self::namedIn($inner, $f, $tieredRoles)) {
                        foreach ($top[$sig] as $t) {
                            $dropTop[(string) $t['id']] = (string) ($t['name'] ?? '');
                        }
                    }
                }
            }
            if ($dropTop !== []) {
                $kept = array_values(array_filter($nodes, static fn ($n): bool => ! (is_array($n) && isset($dropTop[(string) ($n['id'] ?? '')]))));
                $tries[] = [$kept, array_values($dropTop)];
            }
            // B：路径上后面重复的去掉
            $removed = [];
            $b = self::dropRepeats($nodes, [], $removed, $sameTaskOnly);
            if ($removed !== []) {
                $tries[] = [$b, $removed];
            }
            foreach ($tries as [$newNodes, $gone]) {
                $newNodes = self::dropEmptyConditions($newNodes);
                if (ApprovalWish::approvalNodes($newNodes) === []) {
                    continue;
                }
                $g = $f;
                $g['flow']['nodes'] = $newNodes;
                $g['__frozen'] = true;
                $trial = $flows;
                $trial[$i] = $g;
                $after = $bp->with('approval_flows', $trial);
                foreach ($okBefore as $w) {
                    if (ApprovalWish::check($after, $w, [$form])['status'] !== 'ok') {
                        continue 2;
                    }
                }
                $flows = $trial;
                $bp = $after;
                $changed = true;
                $formName = (string) ($bp->findColumn($form)['name'] ?? $form);
                $notes[] = '「'.$formName.'」的审批里同一个人要审两次，去掉了重复的「'.implode('」「', array_unique($gone)).'」，每条路径上每人只审一次。';
                break;
            }
        }

        return [$bp, $notes];
    }

    /** 审批人「是谁」：人员项按项、主管层级按级别；按指定成员 / 角色的不比（认不准） */
    private static function approverSig(array $node, bool $withTask = false): ?string
    {
        $a = is_array($node['approver'] ?? null) ? $node['approver'] : [];
        $mode = (string) ($a['mode'] ?? '');
        $sig = null;
        if ($mode === 'memberField') {
            $id = (string) ($a['memberFieldId'] ?? $a['memberFieldCode'] ?? '');
            $sig = $id !== '' ? 'f:'.$id : (($l = (string) ($a['memberFieldLabel'] ?? '')) !== '' ? 'l:'.$l : null);
        } elseif (in_array($mode, ['deptLeader', 'leader'], true)) {
            $sig = $mode.':'.(int) ($a['deptLeaderLevel'] ?? 1);
        }
        if ($sig === null || ! $withTask) {
            return $sig;
        }
        // 这一步干的是什么事：步骤名去掉人名、去掉审批类的词后剩下的（「区域经理分派」→「分派」；「站长审批」→「」）
        $task = str_replace([(string) ($a['memberFieldLabel'] ?? ''), ' '], '', (string) ($node['name'] ?? ''));
        $task = (string) preg_replace('/审批|审核|审签|签批|批准|核准|签字|签个字|点头|过目|把关|拍板|同意|审|批|签/u', '', $task);

        return $sig.'|'.(string) ($node['kind'] ?? '').'|'.$task;
    }

    private static function namedIn(array $node, array $flow, array $roles): bool
    {
        $who = (string) ($node['name'] ?? '').'|'.(string) ($node['approver']['memberFieldLabel'] ?? '');
        foreach ($roles as $r) {
            if ($r !== '' && str_contains($who, $r)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, true>  $seen
     * @param  list<string>  $removed
     */
    private static function dropRepeats(array $nodes, array $seen, array &$removed, bool $withTask = false): array
    {
        $out = [];
        foreach ($nodes as $n) {
            if (! is_array($n)) {
                $out[] = $n;

                continue;
            }
            if (($n['type'] ?? '') === 'approval' && ($sig = self::approverSig($n, $withTask)) !== null) {
                if (isset($seen[$sig])) {
                    $removed[] = (string) ($n['name'] ?? '');

                    continue;
                }
                $seen[$sig] = true;
            }
            if (is_array($n['branches'] ?? null)) {
                foreach ($n['branches'] as $bi => $br) {
                    if (is_array($br)) {
                        $n['branches'][$bi]['children'] = self::dropRepeats((array) ($br['children'] ?? []), $seen, $removed, $withTask);
                    }
                }
            }
            $out[] = $n;
        }

        return $out;
    }

    private static function dropEmptyConditions(array $nodes): array
    {
        $out = [];
        foreach ($nodes as $n) {
            if (is_array($n) && is_array($n['branches'] ?? null)) {
                foreach ($n['branches'] as $bi => $br) {
                    if (is_array($br)) {
                        $n['branches'][$bi]['children'] = self::dropEmptyConditions((array) ($br['children'] ?? []));
                    }
                }
                if (($n['type'] ?? '') === 'condition' && array_filter($n['branches'], static fn ($br): bool => is_array($br) && (array) ($br['children'] ?? []) !== []) === []) {
                    continue;
                }
            }
            $out[] = $n;
        }

        return $out;
    }

    /**
     * 一张单据的档位都是客户说的（每一档都点了人、都按人员项审、核对都 ok）时：
     *  - 去掉骨架自带的、没点名的「直属上级 / 部门负责人」顶层步骤；
     *  - 去掉骨架自带的、同一金额上只有没点名的主管层级审批的分档（客户那一档已经有人审了）；
     *  - 同一个数上「≤」和「≥」都有时，按客户的说法把一边改成不含等号（正好 2000 只走一边）。
     * 去完再核一遍，有一条不是 ok 就整张不动。
     *
     * @param  list<array>  $wishes
     * @return array{0: Blueprint, 1: list<string>}
     */
    private static function trimTiered(Blueprint $bp, array $wishes, BlueprintPatcher $patcher): array
    {
        $byForm = [];
        foreach ($wishes as $w) {
            $c = ApprovalWish::check($bp, $w);
            $form = (string) ($c['form'] ?? '');
            if ($form === '') {
                continue;
            }
            $byForm[$form][] = [$w, $c['status']];
        }
        $notes = [];
        foreach ($byForm as $form => $list) {
            $tiered = array_values(array_filter($list, static fn (array $x): bool => ($x[0]['number'] ?? null) !== null));
            if ($tiered === [] || ! self::isFlowForm($bp, $form)) {
                continue;
            }
            $formWishes = array_map(static fn (array $x): array => $x[0], $list);
            $roles = array_values(array_unique(array_merge(...array_map(static fn (array $w): array => (array) $w['roles'], $formWishes))));
            if ($roles === [] || preg_match('/上级|领导|部门负责人/u', implode('', $roles)) === 1) {
                continue;
            }
            $bp = self::fixBoundary($bp, $form, $tiered);
            // 档位重叠修完之后，这张单所有要求都要是 ok
            foreach ($formWishes as $w) {
                if (ApprovalWish::check($bp, $w, [$form])['status'] !== 'ok') {
                    continue 2;
                }
            }
            $numbers = array_map(static fn (array $x): float => (float) $x[0]['number'], $tiered);
            $nodes = (array) (self::flowOf($bp, $form)['flow']['nodes'] ?? []);
            $extra = [];
            foreach ($nodes as $n) {
                if (! is_array($n)) {
                    continue;
                }
                if (($n['type'] ?? '') === 'approval' && self::unnamedLeader($n, $roles)) {
                    $extra[] = $n;
                } elseif (($n['type'] ?? '') === 'condition' && self::skeletonTier($n, $roles, $numbers)) {
                    $extra[] = $n;
                }
            }
            if ($extra === [] || count($extra) >= count($nodes)) {
                continue;
            }
            $ops = array_map(static fn (array $n): array => ['op' => 'remove_node', 'formKey' => $form, 'nodeId' => (string) $n['id']], $extra);
            $result = $patcher->apply($bp, $ops);
            if (! $result['validation']->passed()) {
                continue;
            }
            $after = $result['blueprint'];
            foreach ($formWishes as $w) {
                if (ApprovalWish::check($after, $w, [$form])['status'] !== 'ok') {
                    continue 2;
                }
            }
            if (ApprovalWish::approvalNodes((array) (self::flowOf($after, $form)['flow']['nodes'] ?? [])) === []) {
                continue;
            }
            $bp = $after;
            $formName = (string) ($bp->findColumn($form)['name'] ?? $form);
            $notes[] = '按您说的审批档位：「'.$formName.'」只留'.implode('、', array_map(static fn (string $r): string => '「'.$r.'」', $roles))
                .'审批，去掉了没要的「'.implode('」「', array_map(static fn (array $n): string => (string) ($n['name'] ?? ''), $extra)).'」。';
        }

        return [$bp, $notes];
    }

    /** 按主管层级审、名字里没有客户点的任何一个角色的步骤（骨架自带的「直属上级 / 部门负责人审批」） */
    private static function unnamedLeader(array $node, array $roles): bool
    {
        $name = (string) ($node['name'] ?? '');
        foreach ($roles as $r) {
            if (str_contains($name, $r)) {
                return false;
            }
        }

        return in_array((string) ($node['approver']['mode'] ?? ''), ['deptLeader', 'leader', 'multiLeader'], true);
    }

    /** 骨架自带的分档：按客户说的那个数分，里面只有没点名的主管层级审批 */
    private static function skeletonTier(array $cond, array $roles, array $numbers): bool
    {
        $onNumber = false;
        foreach (ApprovalWish::rules([$cond]) as $r) {
            foreach ($numbers as $n) {
                if (is_numeric($r['value'] ?? null) && abs((float) $r['value'] - $n) < 0.0001) {
                    $onNumber = true;
                }
            }
        }
        if (! $onNumber) {
            return false;
        }
        $inside = ApprovalWish::approvalNodes([$cond]);
        if ($inside === []) {
            return false;
        }
        foreach ($inside as $n) {
            if (! self::unnamedLeader($n, $roles)) {
                return false;
            }
        }

        return true;
    }

    /**
     * 同一个数上「≤ N」和「≥ N」都有：客户说「超过 / 以上（承接不超过）」→ 把 ≥ 改成 >；说「低于」→ 把 ≤ 改成 <。
     *
     * @param  list<array{0: array, 1: string}>  $tiered
     */
    private static function fixBoundary(Blueprint $bp, string $form, array $tiered): Blueprint
    {
        $flows = $bp->approvalFlows();
        $changed = false;
        foreach ($flows as $i => $f) {
            if (! is_array($f) || (string) ($f['__columnKey'] ?? '') !== $form) {
                continue;
            }
            foreach ($tiered as [$w]) {
                $n = (float) $w['number'];
                $ops = [];
                foreach (ApprovalWish::rules((array) ($f['flow']['nodes'] ?? [])) as $r) {
                    if (is_numeric($r['value'] ?? null) && abs((float) $r['value'] - $n) < 0.0001) {
                        $ops[(string) ($r['operator'] ?? '')] = true;
                    }
                }
                if (! isset($ops['lte'], $ops['gte'])) {
                    continue;
                }
                $from = in_array($w['op'], ['gt', 'lte'], true) ? 'gte' : 'lte';
                $to = $from === 'gte' ? 'gt' : 'lt';
                $f['flow']['nodes'] = self::rewriteOp((array) $f['flow']['nodes'], $n, $from, $to);
                $changed = true;
            }
            $f['__frozen'] = true;
            $flows[$i] = $f;
        }

        return $changed ? $bp->with('approval_flows', $flows) : $bp;
    }

    private static function rewriteOp(array $nodes, float $n, string $from, string $to): array
    {
        foreach ($nodes as $k => $node) {
            if (! is_array($node) || ! is_array($node['branches'] ?? null)) {
                continue;
            }
            foreach ($node['branches'] as $bi => $b) {
                if (! is_array($b)) {
                    continue;
                }
                $hit = false;
                foreach ((array) ($b['condition']['rules'] ?? []) as $ri => $r) {
                    if (is_array($r) && ($r['operator'] ?? '') === $from && is_numeric($r['value'] ?? null) && abs((float) $r['value'] - $n) < 0.0001) {
                        $node['branches'][$bi]['condition']['rules'][$ri]['operator'] = $to;
                        $hit = true;
                    }
                }
                if ($hit) {
                    $sym = ['gte' => ['≥', '>'], 'lte' => ['≤', '<']][$from];
                    $node['branches'][$bi]['name'] = str_replace($sym[0], $sym[1], (string) ($b['name'] ?? ''));
                }
                $node['branches'][$bi]['children'] = self::rewriteOp((array) ($b['children'] ?? []), $n, $from, $to);
            }
            $nodes[$k] = $node;
        }

        return $nodes;
    }

    /**
     * 复测 F18（HK18 · G-A3，原则 P1）：门槛没认准的那张单上，模型自己定了个数做的「需店长审批 = IF([总金额] >= 5000, "是", "否")」——
     * 和「门槛没认准、请说清楚边界」自相矛盾，审批也不看它。去掉（有别的项 / 审批条件用到它的不动）。
     *
     * @param  list<array>  $wishes
     * @return array{0: Blueprint, 1: list<string>}
     */
    public static function dropGuessedThresholds(Blueprint $bp, array $wishes, BlueprintPatcher $patcher): array
    {
        $notes = [];
        foreach ($wishes as $w) {
            if (($w['tier_unsure'] ?? false) !== true || (array) $w['roles'] === []) {
                continue;
            }
            $form = ApprovalWish::check($bp, $w)['form'] ?? null;
            if ($form === null) {
                continue;
            }
            $fields = $bp->fields((string) $form);
            $flowText = json_encode(self::flowOf($bp, (string) $form) ?? [], JSON_UNESCAPED_UNICODE) ?: '';
            foreach ($fields as $f) {
                $label = (string) ($f['label'] ?? '');
                $ss = is_array($f['specialSettings'] ?? null) ? $f['specialSettings'] : [];
                $formula = trim((string) ($ss['defaultFormulaText'] ?? '')).' '.trim((string) ($ss['formulaText'] ?? ''));
                if (preg_match('/[<>]=?\s*[0-9]+/u', $formula) !== 1) {
                    continue;
                }
                $named = false;
                foreach ((array) $w['roles'] as $r) {
                    $named = $named || ((string) $r !== '' && str_contains($label, (string) $r));
                }
                if (! $named && preg_match('/审批|审核|把关|过目|签批/u', $label) !== 1) {
                    continue;
                }
                // 别的项的公式、审批条件用到了它：不动
                $used = str_contains($flowText, '"'.(string) ($f['id'] ?? '\0').'"');
                foreach ($fields as $g) {
                    $gs = is_array($g['specialSettings'] ?? null) ? $g['specialSettings'] : [];
                    $used = $used || ($g !== $f && str_contains((string) ($gs['defaultFormulaText'] ?? '').(string) ($gs['formulaText'] ?? ''), '['.$label.']'));
                }
                if ($used) {
                    continue;
                }
                $result = $patcher->apply($bp, [['op' => 'remove_field', 'formKey' => (string) $form, 'fieldId' => (string) $f['id']]]);
                if (! $result['validation']->passed()) {
                    continue;
                }
                $bp = $result['blueprint'];
                $notes[] = '「'.(string) ($bp->findColumn((string) $form)['name'] ?? $form).'」上的「'.$label.'」是按我自己定的数算的（您说的「'.mb_substr((string) $w['said'], 0, 24).'」边界我没认准），先去掉了；您说清楚是多少钱以上要'.(string) ((array) $w['roles'])[0].'审，我再按您说的配。';
            }
        }

        return [$bp, $notes];
    }

    /** @return array{0: Blueprint, 1: string} */
    private static function trimExtra(Blueprint $bp, array $wish, BlueprintPatcher $patcher): array
    {
        $roles = array_values(array_filter((array) ($wish['roles'] ?? []), 'is_string'));
        if ($roles === [] || ($wish['number'] ?? null) !== null || preg_match('/上级|领导|部门负责人/u', implode('', $roles)) === 1) {
            return [$bp, ''];
        }
        $c = ApprovalWish::check($bp, $wish);
        $form = $c['form'] ?? null;
        // 复测 F18（HK18 · G-A3）：门槛没认准（「五千左右的要店长看看」）也是客户点名了审批人——没点名的「直属上级」照样不加
        $unsureTier = ($wish['tier_unsure'] ?? false) === true;
        if (($c['status'] !== 'ok' && ! $unsureTier) || $form === null || ! self::isFlowForm($bp, $form)) {
            return [$bp, ''];
        }
        $nodes = array_values(array_filter((array) (self::flowOf($bp, $form)['flow']['nodes'] ?? []), static fn ($n): bool => is_array($n) && ($n['type'] ?? '') === 'approval'));
        $named = [];
        $extra = [];
        foreach ($nodes as $n) {
            $name = (string) ($n['name'] ?? '');
            // 节点名没写角色、审批人是这个角色的人员项（「负责人确认」按「药剂科主任」审）也算点名的那一步
            $who = $name.'|'.(string) ($n['approver']['memberFieldLabel'] ?? '');
            $hit = array_filter($roles, static fn (string $r): bool => str_contains($who, $r));
            if ($hit !== [] && (string) ($n['approver']['mode'] ?? '') === 'memberField') {
                array_push($named, ...$hit);
            } elseif ($hit === [] && in_array((string) ($n['approver']['mode'] ?? ''), ['deptLeader', 'leader'], true)) {
                $extra[] = $n;
            }
        }
        if ($extra === [] || count(array_unique($named)) !== count($roles) || count($extra) >= count($nodes)) {
            return [$bp, ''];
        }
        $ops = array_map(static fn (array $n): array => ['op' => 'remove_node', 'formKey' => $form, 'nodeId' => (string) $n['id']], $extra);
        $result = $patcher->apply($bp, $ops);
        $afterStatus = ApprovalWish::check($result['blueprint'], $wish, [$form])['status'];
        if (! $result['validation']->passed() || ($unsureTier ? $afterStatus === 'unmet' : $afterStatus !== 'ok')) {
            return [$bp, ''];
        }
        $formName = (string) ($bp->findColumn($form)['name'] ?? $form);

        return [$result['blueprint'], '按您说的「'.ApprovalWish::describe($wish).'」：「'.$formName.'」只留'.implode('、', array_map(static fn (string $r): string => '「'.$r.'」', $roles)).'审批，去掉了没要的「'.implode('」「', array_map(static fn (array $n): string => (string) ($n['name'] ?? ''), $extra)).'」。'];
    }

    /** @return array{0: list<array<string, mixed>>, 1: string} */
    private static function opsFor(Blueprint $bp, string $form, array $wish): array
    {
        $fields = $bp->fields($form);
        $formName = (string) ($bp->findColumn($form)['name'] ?? $form);
        $ops = [];
        $steps = [];
        $added = [];
        $tier = ($wish['number'] ?? null) !== null;

        foreach ($wish['roles'] as $i => $role) {
            // 复测 F13（HK13 一般）：采购计划第一步「负责人确认」已经按「药剂科主任」人员项审，又补了一步「药剂科主任审批」，主任审两次。
            // 不分档的要求：这张单已经有一步按这个角色的人员项审了，就不再加
            if (! $tier && self::coveredByField($bp, $form, $role)) {
                continue;
            }
            $field = self::memberField($fields, $role);
            if ($field === null) {
                $code = 'appr_role_'.substr(md5($form.$role), 0, 6);
                $ops[] = ['op' => 'add_field', 'formKey' => $form, 'field' => ['key' => $code, 'label' => $role, 'type' => 'member_picker', 'required' => ! $tier]];
                $added[] = $role;
            } else {
                $code = (string) ($field['code'] ?? $field['key'] ?? $field['id'] ?? '');
            }
            $steps[] = ['name' => $role.'审批', 'approver' => ['mode' => 'memberField', 'memberFieldCode' => $code, 'strategy' => 'all']];
        }

        if ($steps === []) {
            return [[], ''];
        }
        $flow = self::flowOf($bp, $form);
        // 复测 F16（HK16 · S-B1）：分支只能接在顶层步骤后面；第一步在别的分支里（「≤ 2000 护士长」）时不写，放在最后
        $first = null;
        foreach (is_array($flow['flow']['nodes'] ?? null) ? $flow['flow']['nodes'] : [] as $n) {
            if (is_array($n) && ($n['type'] ?? '') === 'approval') {
                $first = (string) ($n['id'] ?? '') ?: null;
                break;
            }
        }

        if ($tier) {
            $amount = self::amountField($fields, (string) $wish['subject'])
                ?? self::tierField($bp, $form, $fields, (float) $wish['number'])
                ?? self::requestedAmount($fields);
            if ($amount === null) {
                return [[], ''];
            }
            $op = (string) $wish['op'];
            $n = ApprovalWish::fmt((float) $wish['number']);
            $ops[] = array_filter([
                'op' => 'add_condition_branch', 'formKey' => $form, 'afterNodeId' => $first, 'fieldId' => (string) $amount['id'],
                'operator' => $op, 'value' => $n,
                'name' => mb_substr($amount['label'].ApprovalWish::opWord($op).$n.(string) $wish['unit'], 0, 30),
                'steps' => $steps,
            ], static fn ($v): bool => $v !== null);
            $what = '「'.$amount['label'].'」'.ApprovalWish::opWord($op).' '.$n.(string) $wish['unit'].'的单子多走一步'.implode('、', $wish['roles']).'审批';
        } else {
            foreach ($steps as $s) {
                $ops[] = ['op' => 'insert_node', 'formKey' => $form, 'name' => $s['name'], 'approver' => $s['approver']];
            }
            $what = '审批里加了'.implode('、', array_map(static fn (array $s): string => '「'.$s['name'].'」', $steps)).'这一步';
        }

        $note = '按您说的「'.ApprovalWish::describe($wish).'」：「'.$formName.'」'
            .($added !== [] ? '加了人员项「'.implode('」「', $added).'」（填单时选是谁），' : '')
            .$what.'。';

        return [$ops, $note];
    }

    /** 这张单的审批里已经有一步按这个角色的人员项审（节点名叫什么不管） */
    private static function coveredByField(Blueprint $bp, string $form, string $role): bool
    {
        $labels = [];
        foreach ($bp->fields($form) as $f) {
            $labels[(string) ($f['id'] ?? '')] = (string) ($f['label'] ?? '');
            $labels[(string) ($f['code'] ?? $f['key'] ?? '')] = (string) ($f['label'] ?? '');
        }
        foreach (ApprovalWish::approvalNodes((array) (self::flowOf($bp, $form)['flow']['nodes'] ?? [])) as $n) {
            $a = is_array($n['approver'] ?? null) ? $n['approver'] : [];
            if ((string) ($a['mode'] ?? '') !== 'memberField') {
                continue;
            }
            $id = (string) ($a['memberFieldId'] ?? $a['memberFieldCode'] ?? '');
            $label = (string) ($a['memberFieldLabel'] ?? '') ?: (string) ($labels[$id] ?? '');
            if ($label === $role) {
                return true;
            }
        }

        return false;
    }

    private static function memberField(array $fields, string $role): ?array
    {
        $loose = null;
        foreach ($fields as $f) {
            if (! in_array((string) ($f['type'] ?? ''), ['member_picker', 'member_multi'], true)) {
                continue;
            }
            $label = (string) ($f['label'] ?? '');
            if ($label === $role) {
                return $f;
            }
            if ($loose === null && mb_strlen($label) >= 2 && (str_contains($label, $role) || str_contains($role, $label))) {
                $loose = $f;
            }
        }

        return $loose;
    }

    /** 按「服务费」认金额项：整词对上的优先，其次前两个字对上的里挑像金额的；认不出就只有一个金额类数字项时用它 */
    private static function amountField(array $fields, string $subject): ?array
    {
        $numbers = array_values(array_filter($fields, static fn (array $f): bool => ($f['type'] ?? '') === 'number' && ($f['parentId'] ?? null) === null));
        $money = static fn (array $f): bool => preg_match('/金额|费|价|额|款|元/u', (string) ($f['label'] ?? '')) === 1;
        if (mb_strlen($subject) >= 2) {
            foreach ([$subject, mb_substr($subject, -2), mb_substr($subject, 0, 2)] as $i => $needle) {
                $hits = array_values(array_filter($numbers, static fn (array $f): bool => str_contains((string) ($f['label'] ?? ''), $needle)));
                $moneyHits = array_values(array_filter($hits, $money));
                if (count($moneyHits) === 1 || ($i === 0 && count($hits) === 1)) {
                    return $moneyHits[0] ?? $hits[0];
                }
            }
        }
        $all = array_values(array_filter($numbers, $money));
        if (count($all) > 1) {
            // 好几个金额项：「工单总费用」「费用合计」这种总数（只有一个时）
            $total = array_values(array_filter($all, static fn (array $f): bool => preg_match('/总|合计总|总计|应收|应付/u', (string) ($f['label'] ?? '')) === 1));
            $all = count($total) === 1 ? $total : $all;
        }

        return count($all) === 1 ? $all[0] : null;
    }

    /**
     * 复测 F15（HK15 · G-A2）：「维修费用不超过五千」——单子上有「预估费用」「实际结算费用」两个金额项，按「维修」认不出是哪个，
     * 整条点名审批就没补（车队长、运营总监都没进审批）。审批里已经按同一个数分了档的那一项就是它。
     */
    private static function tierField(Blueprint $bp, string $form, array $fields, float $number): ?array
    {
        $ids = [];
        foreach (ApprovalWish::rules((array) (self::flowOf($bp, $form)['flow']['nodes'] ?? [])) as $r) {
            if (is_numeric($r['value'] ?? null) && abs((float) $r['value'] - $number) < 0.0001 && (string) ($r['fieldId'] ?? '') !== '') {
                $ids[(string) $r['fieldId']] = true;
            }
        }
        if (count($ids) !== 1) {
            return null;
        }
        $id = (string) array_key_first($ids);
        foreach ($fields as $f) {
            if (($f['type'] ?? '') === 'number' && in_array($id, [(string) ($f['id'] ?? ''), (string) ($f['code'] ?? ''), (string) ($f['key'] ?? '')], true)) {
                return $f;
            }
        }

        return null;
    }

    /** 审批时只知道申请 / 预估的数（实际结算是批完才有的）：金额项里只有一个「预估 / 预计 / 申请 / 估算 / 报价」的就用它 */
    private static function requestedAmount(array $fields): ?array
    {
        $hits = array_values(array_filter($fields, static fn (array $f): bool => ($f['type'] ?? '') === 'number' && ($f['parentId'] ?? null) === null
            && preg_match('/预估|预计|申请|估算|报价|预算/u', (string) ($f['label'] ?? '')) === 1
            && preg_match('/金额|费|价|额|款|元/u', (string) ($f['label'] ?? '')) === 1));

        return count($hits) === 1 ? $hits[0] : null;
    }

    /**
     * 复测 F20（HK20 · B-S1）：这个人已经在某个按金额分的分支里（「赔付金额 超过 8000 → 老板」），客户说的是另一个数（超过 10000）：
     * 把这个数在整条流程里（这一支和对面那一支）都改成客户的数，方向按客户的说法；改不了返回 null。
     *
     * @return array{0: Blueprint, 1: string}|null
     */
    private static function retarget(Blueprint $bp, string $form, array $wish): ?array
    {
        if (($wish['number'] ?? null) === null || ($wish['tier_unsure'] ?? false) === true || ! in_array((string) ($wish['op'] ?? ''), ['gt', 'gte', 'lt', 'lte'], true)) {
            return null;
        }
        $flows = $bp->approvalFlows();
        foreach ($flows as $i => $f) {
            if (! is_array($f) || (string) ($f['__columnKey'] ?? '') !== $form) {
                continue;
            }
            $nodes = is_array($f['flow']['nodes'] ?? null) ? $f['flow']['nodes'] : [];
            $hit = self::roleBranchRule($nodes, (array) $wish['roles']);
            if ($hit === null) {
                return null;
            }
            [$fieldId, $old, $oldOp] = $hit;
            $n = (float) $wish['number'];
            $op = (string) $wish['op'];
            $up = in_array($op, ['gt', 'gte'], true);
            if (abs($old - $n) < 0.0001 || in_array($oldOp, ['gt', 'gte'], true) !== $up) {
                return null;
            }
            // 客户说的是别的项（「数量超过 50」而分支比的是金额）就不动
            $said = self::amountField($bp->fields($form), (string) ($wish['subject'] ?? ''));
            if ($said !== null && (string) ($said['id'] ?? '') !== $fieldId) {
                return null;
            }
            $f['flow']['nodes'] = self::moveThreshold($nodes, $fieldId, $old, $n, $op);
            $flows[$i] = $f;
            $formName = (string) ($bp->findColumn($form)['name'] ?? $form);

            return [$bp->with('approval_flows', $flows), '按您说的「'.ApprovalWish::describe($wish).'」：「'.$formName.'」的审批原来按 '.ApprovalWish::fmt($old).' 分档，改成了按 '.ApprovalWish::fmt($n).(string) ($wish['unit'] ?? '').' 分档（'.ApprovalWish::opWord($op).' '.ApprovalWish::fmt($n).' 的走「'.implode('」「', (array) $wish['roles']).'」）。'];
        }

        return null;
    }

    /** @return array{0: string, 1: float, 2: string}|null 点名的人所在的、只按一个数值比较的分支：[比较的项, 数, 比较符] */
    private static function roleBranchRule(array $nodes, array $roles): ?array
    {
        foreach ($nodes as $n) {
            if (! is_array($n) || ($n['type'] ?? '') !== 'condition') {
                continue;
            }
            foreach ((array) ($n['branches'] ?? []) as $b) {
                if (! is_array($b)) {
                    continue;
                }
                $rules = array_values(array_filter((array) ($b['condition']['rules'] ?? []), 'is_array'));
                if (count($rules) === 1 && is_numeric($rules[0]['value'] ?? null) && in_array((string) ($rules[0]['operator'] ?? ''), ['gt', 'gte', 'lt', 'lte'], true)
                    && (string) ($rules[0]['fieldId'] ?? '') !== '') {
                    foreach ((array) ($b['children'] ?? []) as $c) {
                        if (! is_array($c) || ($c['type'] ?? '') !== 'approval') {
                            continue;
                        }
                        $who = trim((string) ($c['approver']['memberFieldLabel'] ?? '')).'|'.trim((string) ($c['name'] ?? ''));
                        foreach ($roles as $r) {
                            if (mb_strlen((string) $r) >= 2 && str_contains($who, (string) $r)) {
                                return [(string) $rules[0]['fieldId'], (float) $rules[0]['value'], (string) $rules[0]['operator']];
                            }
                        }
                    }
                }
                $deeper = self::roleBranchRule((array) ($b['children'] ?? []), $roles);
                if ($deeper !== null) {
                    return $deeper;
                }
            }
        }

        return null;
    }

    /** 这一项上等于 old 的比较都换成 new：和客户同方向的用客户的比较符，反方向的用它的对面（超过 ↔ 不超过） */
    private static function moveThreshold(array $nodes, string $fieldId, float $old, float $new, string $op): array
    {
        $up = in_array($op, ['gt', 'gte'], true);
        $other = ['gt' => 'lte', 'gte' => 'lt', 'lt' => 'gte', 'lte' => 'gt'][$op];
        foreach ($nodes as $k => $node) {
            if (! is_array($node) || ! is_array($node['branches'] ?? null)) {
                continue;
            }
            $renamed = null;
            foreach ($node['branches'] as $bi => $b) {
                if (! is_array($b)) {
                    continue;
                }
                foreach ((array) ($b['condition']['rules'] ?? []) as $ri => $r) {
                    if (is_array($r) && (string) ($r['fieldId'] ?? '') === $fieldId && is_numeric($r['value'] ?? null) && abs((float) $r['value'] - $old) < 0.0001
                        && in_array((string) ($r['operator'] ?? ''), ['gt', 'gte', 'lt', 'lte'], true)) {
                        $to = in_array((string) $r['operator'], ['gt', 'gte'], true) === $up ? $op : $other;
                        $node['branches'][$bi]['condition']['rules'][$ri]['operator'] = $to;
                        $node['branches'][$bi]['condition']['rules'][$ri]['value'] = ApprovalWish::fmt($new);
                        $name = trim((string) ($r['fieldLabel'] ?? '')).ApprovalWish::opWord($to).ApprovalWish::fmt($new);
                        $node['branches'][$bi]['name'] = mb_substr($name, 0, 30);
                        $renamed ??= mb_substr($name, 0, 30);
                    }
                }
                $node['branches'][$bi]['children'] = self::moveThreshold((array) ($b['children'] ?? []), $fieldId, $old, $new, $op);
            }
            if ($renamed !== null && preg_match('/[0-9]/u', (string) ($node['name'] ?? '')) === 1) {
                $node['name'] = $renamed;
            }
            $nodes[$k] = $node;
        }

        return $nodes;
    }

    /**
     * 复测 F20（HK20 · G-4）：客户说的门槛和流程只差等号（说「五位数及以上」，流程是「超过 10000」）：这个数上的比较都按客户的改，对面那一支取反。
     * 「以上」这种说不准含不含的（loose）不动。改完核：要求还是做到、逐档核不多出问题，否则不改。
     *
     * @param  list<array>  $wishes
     */
    private static function alignEquality(Blueprint $bp, array $wishes, string $intent): Blueprint
    {
        foreach ($wishes as $w) {
            if (($w['number'] ?? null) === null || ($w['tier_unsure'] ?? false) === true || ($w['loose'] ?? false) === true
                || ! in_array((string) ($w['op'] ?? ''), ['gt', 'gte', 'lt', 'lte'], true)) {
                continue;
            }
            $c = ApprovalWish::check($bp, $w);
            $form = (string) ($c['form'] ?? '');
            if ($c['status'] !== 'ok' || $form === '') {
                continue;
            }
            $n = (float) $w['number'];
            $up = in_array((string) $w['op'], ['gt', 'gte'], true);
            $flows = $bp->approvalFlows();
            foreach ($flows as $i => $f) {
                if (! is_array($f) || (string) ($f['__columnKey'] ?? '') !== $form) {
                    continue;
                }
                $nodes = is_array($f['flow']['nodes'] ?? null) ? $f['flow']['nodes'] : [];
                $hit = self::roleBranchRule($nodes, (array) $w['roles']);
                if ($hit === null || abs($hit[1] - $n) >= 0.0001 || in_array($hit[2], ['gt', 'gte'], true) !== $up || $hit[2] === (string) $w['op']) {
                    continue;
                }
                $f['flow']['nodes'] = self::moveThreshold($nodes, $hit[0], $n, $n, (string) $w['op']);
                $flows[$i] = $f;
                $after = $bp->with('approval_flows', $flows);
                if (ApprovalWish::check($after, $w, [$form])['status'] === 'ok'
                    && count(TierPaths::problems($after, $form, [$intent])) <= count(TierPaths::problems($bp, $form, [$intent]))) {
                    $bp = $after;
                }
            }
        }

        return $bp;
    }

    /**
     * 复测 F20（HK20 · G-4）：表单上按金额判档的公式（「IF([变更总金额（元）] >= 10000, "老板审批", …)」）和审批流程在正好那个数上不一致时，按流程改公式的比较符。
     */
    private static function alignFormulas(Blueprint $bp): Blueprint
    {
        $forms = $bp->forms();
        $changed = false;
        $sym = ['gt' => '>', 'gte' => '>=', 'lt' => '<', 'lte' => '<='];
        $flip = ['gt' => 'lte', 'gte' => 'lt', 'lt' => 'gte', 'lte' => 'gt'];
        foreach ($bp->approvalFlows() as $f) {
            $form = (string) ($f['__columnKey'] ?? '');
            if (! is_array($f) || ! isset($forms[$form]['fieldSchema']) || ! is_array($forms[$form]['fieldSchema'])) {
                continue;
            }
            // 每个（项, 数）在流程里「往上那一支」的比较符；同一个数上说法不一的不动
            $upOps = [];
            foreach (ApprovalWish::rules(is_array($f['flow']['nodes'] ?? null) ? $f['flow']['nodes'] : []) as $r) {
                $op = (string) ($r['operator'] ?? '');
                $label = trim((string) ($r['fieldLabel'] ?? ''));
                if ($label === '' || ! is_numeric($r['value'] ?? null) || ! isset($sym[$op])) {
                    continue;
                }
                $upOps[$label."\0".ApprovalWish::fmt((float) $r['value'])][] = in_array($op, ['gt', 'gte'], true) ? $op : $flip[$op];
            }
            foreach ($forms[$form]['fieldSchema'] as $i => $fd) {
                $text = (string) ($fd['specialSettings']['defaultFormulaText'] ?? '');
                if ($text === '' || ! str_contains($text, '[')) {
                    continue;
                }
                $new = $text;
                foreach ($upOps as $k => $ops) {
                    $ops = array_values(array_unique($ops));
                    if (count($ops) !== 1) {
                        continue;
                    }
                    [$label, $num] = explode("\0", $k);
                    $new = (string) preg_replace_callback('/(\['.preg_quote($label, '/').'\]\s*)(>=|<=|>|<)(\s*)'.preg_quote($num, '/').'(?![0-9.])/u', static function (array $m) use ($ops, $sym, $flip, $num): string {
                        $up = in_array($m[2], ['>', '>='], true);

                        return $m[1].$sym[$up ? $ops[0] : $flip[$ops[0]]].$m[3].$num;
                    }, $new);
                }
                if ($new !== $text) {
                    $forms[$form]['fieldSchema'][$i]['specialSettings']['defaultFormulaText'] = $new;
                    $changed = true;
                }
            }
        }

        return $changed ? $bp->with('forms', $forms) : $bp;
    }

    private static function flowOf(Blueprint $bp, string $form): ?array
    {
        foreach ($bp->approvalFlows() as $f) {
            if (is_array($f) && (string) ($f['__columnKey'] ?? '') === $form) {
                return $f;
            }
        }

        return null;
    }

    private static function isFlowForm(Blueprint $bp, string $form): bool
    {
        return ($bp->findColumn($form)['node_type'] ?? '') === 'flow_form' && self::flowOf($bp, $form) !== null;
    }
}
