<?php

namespace App\Domain\Generation\Followthrough;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\DocRules\DocRules;

/**
 * 复测 F22（HK22 · S1 / S2）：「审批不可绕过」不变量。生成或修改后的蓝本都要过一遍：
 *
 *  1. 客户点名的审批要求（「采购申请金额不足五千店长批」），在点名的那张表上要有对应节点——
 *     落到别的表上（分档做在「采购订单」上）不算，认不准是哪张表的照实问；
 *  2. 生成规则不往审批用的人员项里带值（带了来源的申请人 → 审批人就是提交人，提交即通过）；
 *  3. 审批用的人员项必填（空着平台会跳过这一步），不默认「当前登录人」、不让填单人选自己；
 *  4. 选数据的「关联带出」不往审批人员项里填值。
 *
 * 只看蓝本，不调模型。完成回复（Followthrough::unmet）、修改回复（ModifyHonesty::review）、回放测试都接这一道。
 */
final class ApprovalGuard
{
    /**
     * 全部问题（给测试和核对用）。
     *
     * @return list<array{code: string, form: string, text: string}>
     */
    public static function problems(Blueprint $bp, string $intent = ''): array
    {
        return [...self::named($bp, $intent), ...self::structural($bp), ...self::adopted($bp), ...self::display($bp)];
    }

    /** 复测 F23（HK23 · H23-S1）：采纳答案里改审批结构的说法（转特批 / 加一档 / 加一步 / 上报…） */
    private const STRUCT = '/特批|特殊审批|特别审批|升级审批|越级审批|逐级上报|上报(?:给)?[^，,。；;]{0,6}?(?:审批|审核|批准|批)|转(?:到|给|交|由)?[^，,。；;]{0,6}?(?:总经理|总监|老板|领导|上级|经理|主管|厂长|院长|董事长|特批)(?:审批|审核|批准|拍板|批)?|(?:加|多|再加|另加|增加)(?:一|1)?(?:档|级|步|道)(?:审批|审核|确认)?|加签|会签|加审|复核|报备|抄送[^，,。；;]{0,8}?并(?:审批|审核|批)|再过一道|再过一遍|(?:也要|还要|还得|也得)[^，,。；;]{0,6}?(?:审批|审核|批准|签批|签字|批)/u';

    /** 复测 F24（HK24 · H24-S1）：采纳答案里点名的审批角色（「加签校长」「转财务总监特批」） */
    private const ROLE_TAIL = '/(?:董事长|总经理|副总经理|总监|主管|经理|主任|校长|院长|厂长|店长|部长|组长|科长|处长|站长|所长|队长|行长|局长|老板|副总|总裁|负责人|财务|会计|出纳)$/u';

    /** 角色名里不会有的字（审批动词、虚词、条件词） */
    private const NOT_IN_ROLE = '/加签|会签|加审|复核|报备|抄送|特批|审|批|签|转|给|由|都|再|一步|一道|道|遍|无论|金额|大小|并|时|的|要|需|加|报|超|过|低|高|满|半|比例/u';

    /**
     * 复测 F23（HK23 · H23-S1）：追问卡里采纳的答案涉及审批结构（「超额时提示并转特批」「加一档总经理」「再加一步财务确认」），
     * 要么在点名的那张单的审批流里落地（有按那个条件走的分支 / 有特批那一步 / 多了一步），要么报出来——绝不能悄悄丢掉。
     * 点名的人（「需要设备主管确认」）由 ApprovalAnswers / Followthrough 原有的角色核对管，这里只管结构。
     *
     * @return list<array{code: string, form: string, text: string}>
     */
    public static function adopted(Blueprint $bp): array
    {
        $out = [];
        $answers = $bp->answers();
        foreach ($bp->questions() as $q) {
            $title = trim((string) ($q['title'] ?? $q['question'] ?? $q['text'] ?? ''));
            $picked = array_map('strval', (array) ($answers[(string) ($q['key'] ?? '')] ?? []));
            $labels = [];
            foreach (is_array($q['options'] ?? null) ? $q['options'] : [] as $o) {
                if (in_array((string) ($o['key'] ?? ''), $picked, true) && trim((string) ($o['label'] ?? '')) !== '') {
                    $labels[] = trim((string) $o['label']);
                }
            }
            foreach ($picked as $v) {
                if (str_starts_with($v, 'custom:')) {
                    $labels[] = trim(mb_substr($v, 7));
                }
            }
            foreach ($labels as $answer) {
                $p = self::adoptedProblem($bp, $title, $answer);
                if ($p !== null) {
                    $out[] = $p;
                }
            }
        }

        return $out;
    }

    /** @return array{code: string, form: string, text: string}|null */
    public static function adoptedProblem(Blueprint $bp, string $title, string $answer): ?array
    {
        $clause = null;
        foreach (preg_split('/[，,。；;！!]+/u', $answer) ?: [] as $c) {
            if (preg_match(self::STRUCT, $c, $m) === 1) {
                $clause = [trim($c), (string) $m[0]];
                break;
            }
        }
        if ($clause === null || preg_match('/不需要|不用|无需|不要|不设|不走|不审批|不做|免审|不加/u', $clause[0]) === 1) {
            return null;
        }
        [$c, $hit] = $clause;
        // 条件：「超额时 / 超额的话 / 金额超了就」前面那几个字
        $cond = '';
        if (preg_match('/^(.{1,10}?)(?:时|的时候|的话|的|就|则|后)/u', $c, $cm) === 1) {
            $cond = trim((string) preg_replace('/^(?:如果|若|要是|一旦|当|凡是)/u', '', $cm[1]));
        }
        // 复测 F24（HK24 · H24-S1）：条件常在前一小句（「退费金额超过合同金额一半时，无论金额大小都加签校长」），也可能超过 10 个字。
        // 取答案里动作前面那一段；明显在说条件（时 / 的话 / 超过 / 一半…）却取不准的，记下「有条件」——核对绝不拿别的分支顶上
        $at = mb_strpos($answer, $c);
        $before = $at === false ? '' : (string) preg_replace('/[，,。；;！!\s]+$/u', '', mb_substr($answer, 0, $at));
        if ($before !== '' && preg_match('/^(.{2,30}?)(?:的时候|时|的话)$/u', $before, $bm) === 1) {
            $cond = trim((string) preg_replace('/^(?:如果|若|要是|一旦|当|凡是)/u', '', $bm[1]));
        }
        $hasCond = $cond !== '' || preg_match('/时$|的话$|超过|超出|高于|低于|大于|小于|达到|不足|一半|比例|以上|以下|以内/u', $before.$c) === 1;
        $special = preg_match('/特批|特殊审批|特别审批|升级审批|越级审批|上报|转/u', $hit) === 1;
        $form = self::adoptedForm($bp, $title.'|'.$answer);
        $flows = [];
        foreach ($bp->approvalFlows() as $f) {
            if (is_array($f) && ($form === null || (string) ($f['__columnKey'] ?? '') === $form)) {
                $flows[] = $f;
            }
        }
        $role = self::adoptedRole($c);
        $condField = $form !== null && $cond !== '' ? self::relatedField($bp, $form, $cond) : null;
        $roleSeen = false;
        foreach ($flows as $f) {
            $nodes = is_array($f['flow']['nodes'] ?? null) ? $f['flow']['nodes'] : [];
            $approvals = ApprovalWish::approvalNodes($nodes);
            $key = (string) ($f['__columnKey'] ?? '');
            // 复测 F24（HK24 · H24-S1）：点了名的人（「加签校长」）必须在这张单的审批流上，有了才可能算做到；
            // 有条件的，还要有按那个条件（条件里说到的每一项都参与判断）走到这个人的分支
            if ($role !== null) {
                if (! ApprovalAnswers::covered($f, $role)) {
                    continue;
                }
                $roleSeen = true;
                if (! $hasCond) {
                    return null;
                }
                if (self::condBranch($bp, $key, $nodes, $before.$c, $cond, $role)) {
                    return null;
                }

                continue;
            }
            if ($special) {
                foreach ($approvals as $n) {
                    if (preg_match('/特批|特殊审批|特别审批/u', (string) ($n['name'] ?? '')) === 1) {
                        return null;
                    }
                }
            }
            if (preg_match('/[档级]/u', $hit) === 1 || $special) {
                // 有按这个条件走、里面有审批步骤的分支才算（条件说不出时，任何有审批步骤的条件分支都算——但明显说了条件、只是取不准的不算）
                if (($cond !== '' || ! $hasCond) && self::branchOn($bp, $key, $nodes, $cond)) {
                    return null;
                }
                if ($cond === '' && $hasCond && self::condBranch($bp, $key, $nodes, $before.$c, '', null)) {
                    return null;
                }
            } elseif (count($approvals) >= 2 && ! $hasCond) {
                return null;
            } elseif ($hasCond && self::condBranch($bp, $key, $nodes, $before.$c, $cond, null)) {
                return null;
            }
        }
        $formName = $form !== null ? DocRules::formName($bp, $form) : '';
        if ($formName === '' && $role !== null && $roleSeen) {
            foreach ($flows as $f) {
                if (ApprovalAnswers::covered($f, $role)) {
                    $formName = DocRules::formName($bp, (string) ($f['__columnKey'] ?? ''));
                    break;
                }
            }
        }
        $steps = [];
        foreach ($flows as $f) {
            if ($formName !== '' && $form === null && DocRules::formName($bp, (string) ($f['__columnKey'] ?? '')) !== $formName) {
                continue;
            }
            foreach (ApprovalWish::approvalNodes(is_array($f['flow']['nodes'] ?? null) ? $f['flow']['nodes'] : []) as $n) {
                $steps[] = (string) ($n['name'] ?? '');
            }
        }
        $condSaid = $cond !== '' ? $cond : ($hasCond ? mb_substr($before !== '' ? $before : $c, 0, 24) : '');
        if ($role !== null && $roleSeen) {
            // 人在审批流上，但没有按客户说的条件走到他的分支：条件对不上，认不准，照实报
            return ['code' => 'adopted_unsure', 'form' => (string) $form, 'role' => $role, 'cond' => $condSaid, 'text' => '「'.mb_substr($answer, 0, 40).'」：这是您在追问里选的。'
                .($formName !== '' ? '「'.$formName.'」的' : '').'审批里有「'.$role.'」，但没找到按「'.$condSaid.'」走到「'.$role.'」的那一支'
                .($steps !== [] ? '（现在是 '.implode(' → ', array_unique($steps)).'）' : '').'，我认不准这条做没做到，先不算做到；要的话跟我说「'
                .($formName !== '' ? $formName : 'X单').$condSaid.'时，加一步'.$role.'审批」，我来配。'];
        }
        $what = $role !== null ? ($condSaid !== '' ? '按「'.$condSaid.'」走到「'.$role.'」的那一步' : '「'.$role.'」这一步')
            : ($special ? ($cond !== '' ? '按「'.$cond.'」转特批的那一支' : '特批那一步') : ($cond !== '' ? '按「'.$cond.'」多出来的那一档 / 那一步' : '多出来的那一档 / 那一步'));
        $where = $formName !== '' ? '「'.$formName.'」的审批里' : '审批里';
        $who = $role ?? '总经理';
        $how = $formName !== '' ? '「'.$formName.($condField !== null ? '的'.$condField.'的' : ($condSaid !== '' ? $condSaid.'的' : '')).'，加一步'.$who.'审批」' : '「X单在什么情况下，加一步谁审批」';

        return ['code' => 'adopted_missing', 'form' => (string) $form, 'role' => (string) $role, 'cond' => $condSaid, 'text' => '「'.mb_substr($answer, 0, 40).'」：这是您在追问里选的，但'.$where.'没有'.$what
            .($flows === [] && $formName !== '' ? '（这张单现在不走审批）' : ($steps !== [] ? '（现在是 '.implode(' → ', array_unique($steps)).'）' : '')).'，'
            .($condSaid !== '' ? $condSaid.'的单子不会'.($role !== null ? '走到'.$role : ($special ? '转特批' : '多走这一步')) : '这一条没落到审批里').'。这条先不算做到；要的话跟我说'.$how.'，我来配。'];
    }

    /** 复测 F24（HK24 · H24-S1）：答案里点名的审批角色（「加签校长」→ 校长；「转财务总监特批」→ 财务总监）；没有返回 null */
    public static function adoptedRole(string $clause): ?string
    {
        $chars = mb_str_split($clause);
        $n = count($chars);
        $best = null;
        for ($e = $n; $e >= 2; $e--) {
            for ($len = min(6, $e); $len >= 2; $len--) {
                $w = implode('', array_slice($chars, $e - $len, $len));
                if (preg_match(self::ROLE_TAIL, $w) === 1 && preg_match(self::NOT_IN_ROLE, $w) !== 1 && ApprovalWish::isRole($w)) {
                    if ($best === null || mb_strlen($w) > mb_strlen($best)) {
                        $best = $w;
                    }
                    break;
                }
            }
            if ($best !== null) {
                break;
            }
        }

        return $best;
    }

    /**
     * 复测 F24（HK24 · H24-S1）：有没有按客户说的条件走的分支（里面有这个人 / 有审批步骤）。
     * 条件里点到了单上的项（「退费金额」「合同金额」）：分支要按这几项全部判断——直接按它们，或按引用了它们的公式项 / 是否项；
     * 只按其中一项分的档（「退费金额 > 3000」）不算。条件里一项也点不到时，退回按字核（relatedField 那一套）；字也核不上就不算。
     */
    private static function condBranch(Blueprint $bp, string $form, array $nodes, string $text, string $cond, ?string $role): bool
    {
        $fields = [];
        $mentioned = [];
        foreach ($bp->fields($form) as $f) {
            if (! is_array($f)) {
                continue;
            }
            $id = (string) ($f['id'] ?? '');
            $fields[$id] = $f;
            $label = trim((string) preg_replace('/[（(][^）)]*[）)]/u', '', (string) ($f['label'] ?? '')));
            if (mb_strlen($label) >= 2 && str_contains($text, $label) && in_array((string) ($f['type'] ?? ''), ['number', 'formula', 'radio', 'select', 'switch'], true)) {
                $mentioned[$id] = $label;
            }
        }
        foreach ($mentioned as $id => $label) {
            // 「退费金额」被「实退金额」这类更长的名字包住时，以长的为准（两个都点到的情况不去重，按全部要求）
            foreach ($mentioned as $id2 => $label2) {
                if ($id2 !== $id && mb_strlen($label2) > mb_strlen($label) && str_contains($label2, $label)) {
                    unset($mentioned[$id]);
                }
            }
        }
        if ($mentioned === []) {
            return $cond !== '' && self::branchOn($bp, $form, $nodes, $cond);
        }
        $walk = function (array $nodes) use (&$walk, $fields, $mentioned, $role): bool {
            foreach ($nodes as $n) {
                if (! is_array($n)) {
                    continue;
                }
                foreach ((array) ($n['branches'] ?? []) as $b) {
                    if (! is_array($b)) {
                        continue;
                    }
                    $children = (array) ($b['children'] ?? []);
                    $has = $role !== null ? ApprovalAnswers::covered(['flow' => ['nodes' => $children]], $role) : ApprovalWish::approvalNodes($children) !== [];
                    if ($has && empty($b['isDefault'])) {
                        $covered = [];
                        foreach ((array) ($b['condition']['rules'] ?? []) as $r) {
                            $rid = is_array($r) ? (string) ($r['fieldId'] ?? '') : '';
                            if (isset($mentioned[$rid])) {
                                // 直接按条件里的某一项分（「退费金额 > 3000」）只算这一项——它自己的公式（退费金额 = 合同金额 − …）不算按合同金额判断
                                $covered[$rid] = true;

                                continue;
                            }
                            $formula = isset($fields[$rid]) ? \App\Domain\Generation\Modify\FormulaChain::formulaOf($fields[$rid]) : '';
                            foreach ($mentioned as $mid => $ml) {
                                if ($formula !== '' && preg_match('/\[[^\]]*'.preg_quote($ml, '/').'[^\]]*\]/u', $formula) === 1) {
                                    $covered[$mid] = true;
                                }
                            }
                        }
                        if (count($covered) === count($mentioned)) {
                            return true;
                        }
                    }
                    if ($walk($children)) {
                        return true;
                    }
                }
            }

            return false;
        };

        return $walk($nodes);
    }

    /** 题目 / 答案里点到的那张单（名字或去掉「单」的叫法只对上一张） */
    private static function adoptedForm(Blueprint $bp, string $text): ?string
    {
        $hits = [];
        foreach ($bp->formColumns() as $c) {
            $name = trim((string) ($c['name'] ?? ''));
            $stem = (string) preg_replace('/(单据|单|表|记录)$/u', '', $name);
            foreach (array_unique([$name, $stem]) as $v) {
                if (mb_strlen($v) >= 3 && str_contains($text, $v)) {
                    $hits[(string) $c['key']] = mb_strlen($v);
                    break;
                }
            }
        }
        if (count($hits) > 1) {
            arsort($hits);
            $top = array_values($hits);
            if ($top[0] === $top[1]) {
                return null;
            }
        }

        return $hits === [] ? null : (string) array_key_first($hits);
    }

    /** 单上和条件说法相关的那一项（「超额」→「是否超信用额度」）：条件里的每个字都在项名里 */
    private static function relatedField(Blueprint $bp, string $form, string $cond): ?string
    {
        $chars = array_values(array_filter(mb_str_split($cond), static fn (string $ch): bool => preg_match('/[\x{4e00}-\x{9fa5}]/u', $ch) === 1 && ! str_contains('的了是时就则', $ch)));
        if ($chars === []) {
            return null;
        }
        foreach ($bp->fields($form) as $f) {
            $label = is_array($f) ? (string) ($f['label'] ?? '') : '';
            if ($label === '' || ! in_array((string) ($f['type'] ?? ''), ['radio', 'select', 'checkbox', 'number', 'switch'], true)) {
                continue;
            }
            $all = true;
            foreach ($chars as $ch) {
                $all = $all && str_contains($label, $ch);
            }
            if ($all) {
                return $label.(in_array((string) ($f['type'] ?? ''), ['radio', 'select'], true) ? '为是' : '');
            }
        }

        return null;
    }

    /** 审批流里有没有按这个条件分的、里面有审批步骤的分支（条件为空 = 任何有审批步骤的条件分支） */
    private static function branchOn(Blueprint $bp, string $form, array $nodes, string $cond): bool
    {
        $labels = [];
        foreach ($bp->fields($form) as $f) {
            if (is_array($f)) {
                $labels[(string) ($f['id'] ?? '')] = (string) ($f['label'] ?? '');
            }
        }
        $chars = array_values(array_filter(mb_str_split($cond), static fn (string $ch): bool => preg_match('/[\x{4e00}-\x{9fa5}]/u', $ch) === 1 && ! str_contains('的了是时就则', $ch)));
        foreach ($nodes as $n) {
            if (! is_array($n)) {
                continue;
            }
            foreach ((array) ($n['branches'] ?? []) as $b) {
                if (! is_array($b)) {
                    continue;
                }
                $children = (array) ($b['children'] ?? []);
                $has = ApprovalWish::approvalNodes($children) !== [];
                foreach ((array) ($b['condition']['rules'] ?? []) as $r) {
                    if (! is_array($r) || ! $has) {
                        continue;
                    }
                    $label = (string) ($r['fieldLabel'] ?? ($labels[(string) ($r['fieldId'] ?? '')] ?? ''));
                    $all = $chars !== [];
                    foreach ($chars as $ch) {
                        $all = $all && str_contains($label, $ch);
                    }
                    if ($chars === [] || $all) {
                        return true;
                    }
                }
                if (self::branchOn($bp, $form, $children, $cond)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * 复测 F23（HK23 · H23-S1）：单上显示「XX审批」的公式项（「审批层级」= IF(…,"总经理审批","业务经理审批")）要和审批流一致：
     * 写到的审批人在这张单的审批里要有；公式按哪几项判断，审批流里也要有按这几项分的分支。对不上的报出来（客户看单子以为会走总经理）。
     *
     * @return list<array{code: string, form: string, text: string}>
     */
    public static function display(Blueprint $bp): array
    {
        $out = [];
        $flows = [];
        foreach ($bp->approvalFlows() as $f) {
            if (is_array($f)) {
                $flows[(string) ($f['__columnKey'] ?? '')] = $f;
            }
        }
        foreach ($bp->formColumns() as $c) {
            $key = (string) ($c['key'] ?? '');
            $fields = $bp->fields($key);
            $byLabel = [];
            foreach ($fields as $f) {
                if (is_array($f)) {
                    $byLabel[(string) ($f['label'] ?? '')] = $f;
                }
            }
            foreach ($fields as $f) {
                if (! is_array($f)) {
                    continue;
                }
                $ss = is_array($f['specialSettings'] ?? null) ? $f['specialSettings'] : [];
                $formula = trim((string) ($ss['formulaText'] ?? '')) !== '' ? (string) $ss['formulaText'] : (string) ($ss['defaultFormulaText'] ?? '');
                if ($formula === '' || preg_match_all('/"([^"]{2,12}?)(?:审批|审核|批准|签批)"/u', $formula, $m) === 0) {
                    continue;
                }
                $roles = array_values(array_unique(array_filter($m[1], static fn (string $r): bool => ApprovalWish::isRole($r))));
                if ($roles === []) {
                    continue;
                }
                $label = (string) ($f['label'] ?? '');
                $name = DocRules::formName($bp, $key);
                $flow = $flows[$key] ?? null;
                $nodes = is_array($flow['flow']['nodes'] ?? null) ? $flow['flow']['nodes'] : [];
                if ($flow === null || ApprovalWish::approvalNodes($nodes) === []) {
                    $out[] = ['code' => 'display_mismatch', 'form' => $key, 'text' => '「'.$name.'」上的「'.$label.'」会显示「'.implode('」「', array_map(static fn (string $r): string => $r.'审批', $roles)).'」，但这张单没有审批流程，单子上写的和实际不一样'];

                    continue;
                }
                $missing = array_values(array_filter($roles, static fn (string $r): bool => ! ApprovalAnswers::covered($flow, $r)));
                // 公式按哪几项判断：审批流的分支里也要按这几项分
                $by = [];
                foreach (ApprovalWish::rules($nodes) as $r) {
                    $by[(string) ($r['fieldLabel'] ?? '')] = true;
                    $id = (string) ($r['fieldId'] ?? '');
                    foreach ($fields as $g) {
                        if (is_array($g) && (string) ($g['id'] ?? '') === $id) {
                            $by[(string) ($g['label'] ?? '')] = true;
                        }
                    }
                }
                $unrouted = [];
                if (preg_match_all('/\[([^\]]+)\]/u', $formula, $refs) > 0) {
                    foreach (array_unique($refs[1]) as $ref) {
                        $ref = (string) preg_replace('/^.*-/u', '', $ref);
                        if ($ref === $label || ! isset($byLabel[$ref]) || isset($by[$ref])) {
                            continue;
                        }
                        // 只认会拿来分审批的项（数字、单选、下拉、开关）；文字、日期这类不算
                        if (in_array((string) ($byLabel[$ref]['type'] ?? ''), ['number', 'radio', 'select', 'switch', 'formula'], true)) {
                            $unrouted[] = $ref;
                        }
                    }
                }
                if ($missing !== []) {
                    $out[] = ['code' => 'display_mismatch', 'form' => $key, 'text' => '「'.$name.'」上的「'.$label.'」会显示「'.implode('」「', array_map(static fn (string $r): string => $r.'审批', $missing)).'」，但审批里没有「'.implode('」「', $missing).'」这一步，单子上写的和实际审批不一样'];
                } elseif ($unrouted !== []) {
                    $out[] = ['code' => 'display_mismatch', 'form' => $key, 'text' => '「'.$name.'」上的「'.$label.'」按「'.implode('」「', $unrouted).'」显示「'.implode('」「', array_map(static fn (string $r): string => $r.'审批', $roles)).'」，审批流里却没有按「'.implode('」「', $unrouted).'」分的分支，单子上写的和实际审批不一样'];
                }
            }
        }

        return $out;
    }

    /**
     * 1. 主语点了单据的审批要求：在那张单上核（ApprovalWish::check 已按主语锚定），没有就是没做到；认不准是哪张就问。
     *
     * @return list<array{code: string, form: string, text: string}>
     */
    public static function named(Blueprint $bp, string $intent): array
    {
        if (trim($intent) === '' || $bp->formColumns() === []) {
            return [];
        }
        $out = [];
        foreach (ApprovalWish::wishes($intent) as $wish) {
            $sf = ApprovalWish::subjectForm($bp, (string) ($wish['subject'] ?? ''));
            if ($sf['key'] === null && ! $sf['ambiguous']) {
                continue;
            }
            $c = ApprovalWish::check($bp, $wish, [], false, true);
            $said = mb_substr((string) $wish['said'], 0, 40);
            if ($c['status'] === 'unsure' && ($c['ask_form'] ?? []) !== []) {
                $out[] = ['code' => 'named_form_unsure', 'form' => '', 'text' => '「'.$said.'」：'.$c['why'].'，这条审批要求先不算做到，请说一下是哪张单'];
            } elseif ($c['status'] === 'unmet') {
                $out[] = ['code' => 'named_form_missing', 'form' => (string) ($c['form'] ?? ''), 'text' => '「'.$said.'」：'.$c['why']];
            } elseif ($sf['key'] !== null && ($c['form'] ?? null) !== null && $c['form'] !== $sf['key']) {
                $out[] = ['code' => 'named_form_elsewhere', 'form' => (string) $c['form'], 'text' => '「'.$said.'」：审批要求说的是「'.$sf['names'][0].'」，却核到了别的单上'];
            }
        }

        return $out;
    }

    /**
     * 2–4. 结构上的绕过：生成规则带值、审批人必填、默认本人。
     *
     * @return list<array{code: string, form: string, text: string}>
     */
    public static function structural(Blueprint $bp): array
    {
        $out = [];
        $byForm = [];
        foreach ($bp->formColumns() as $c) {
            $key = (string) ($c['key'] ?? '');
            if ($key !== '') {
                $byForm[$key] = ApproverFields::ids($bp, $key);
            }
        }
        foreach (DocRules::all($bp) as $rule) {
            $target = (string) ($rule['target'] ?? '');
            $ids = $byForm[$target] ?? [];
            foreach ((array) ($rule['mappings'] ?? []) as $m) {
                $t = is_array($m) ? (string) ($m['target'] ?? '') : '';
                if ($t !== '' && isset($ids[$t])) {
                    $out[] = ['code' => 'rule_fills_approver', 'form' => $target, 'text' => '生成规则「'.DocRules::formName($bp, (string) ($rule['source'] ?? '')).' → '.DocRules::formName($bp, $target).'」给审批人「'.$ids[$t].'」带了值'];
                }
            }
        }
        foreach ($byForm as $key => $ids) {
            if ($ids === []) {
                continue;
            }
            $name = DocRules::formName($bp, (string) $key);
            foreach ($bp->fields((string) $key) as $f) {
                if (! is_array($f)) {
                    continue;
                }
                $id = (string) ($f['id'] ?? '');
                $ss = is_array($f['specialSettings'] ?? null) ? $f['specialSettings'] : [];
                if (isset($ids[$id])) {
                    if (($f['required'] ?? false) !== true && ($f['readonly'] ?? false) !== true) {
                        $out[] = ['code' => 'approver_optional', 'form' => (string) $key, 'text' => '「'.$name.'」的审批人「'.$ids[$id].'」不是必填，空着这一步会被跳过'];
                    }
                    if (($ss['defaultCurrentAccount'] ?? false) === true) {
                        $out[] = ['code' => 'approver_defaults_self', 'form' => (string) $key, 'text' => '「'.$name.'」的审批人「'.$ids[$id].'」默认填当前登录人，提交人就是审批人'];
                    }
                }
            }
        }

        return $out;
    }

    /**
     * 关联带出审批人（选「关联巡检记录」时带出「项目经理」）：带的是被选那张记录上的人，不是提交人自己，
     * 提交时还能改——不算绕过，不进不变量，只列出来供人工看（交接里报）。
     *
     * @return list<array{code: string, form: string, text: string}>
     */
    public static function linkFills(Blueprint $bp): array
    {
        $out = [];
        foreach ($bp->formColumns() as $c) {
            $key = (string) ($c['key'] ?? '');
            $ids = $key !== '' ? ApproverFields::ids($bp, $key) : [];
            if ($ids === []) {
                continue;
            }
            foreach ($bp->fields($key) as $f) {
                if (! is_array($f) || ($f['type'] ?? '') !== 'select_data') {
                    continue;
                }
                foreach ((array) ($f['specialSettings']['mappingRules'] ?? []) as $r) {
                    $t = is_array($r) ? (string) ($r['targetFieldId'] ?? '') : '';
                    if ($t !== '' && isset($ids[$t])) {
                        $out[] = ['code' => 'link_fills_approver', 'form' => $key, 'text' => '「'.DocRules::formName($bp, $key).'」选「'.(string) ($f['label'] ?? '').'」时会把审批人「'.$ids[$t].'」带出来'];
                    }
                }
            }
        }

        return $out;
    }

    /**
     * 给回复用的句子（只要新出现的：修改时传 $before，老系统原来就有的不算这次的）。
     *
     * @return list<string>
     */
    public static function lines(Blueprint $after, string $intent = '', ?Blueprint $before = null, bool $generatedOnly = false): array
    {
        $now = self::problems($after, $intent);
        // 完成回复（建系统那一轮）：流水线已经把审批人收口过（必填、不默认本人），这里只盯生成规则相关的口子——
        // 规则给审批人带值、规则生成的那几张单上的审批人；老系统别处的不在这句话里翻旧账
        if ($generatedOnly) {
            $targets = array_flip(array_map(static fn (array $r): string => (string) ($r['target'] ?? ''), DocRules::all($after)));
            // 复测 F23（HK23 · H23-S1）：采纳答案的审批结构没落地、单上显示的审批和实际不一致，建系统时也要说
            $now = array_values(array_filter($now, static fn (array $p): bool => $p['code'] === 'rule_fills_approver' || str_starts_with($p['code'], 'named_') || str_starts_with($p['code'], 'adopted_') || str_starts_with($p['code'], 'display_') || isset($targets[$p['form']])));
        }
        if ($before !== null) {
            $old = array_flip(array_map(static fn (array $p): string => $p['code'].'|'.$p['text'], [...self::structural($before), ...self::adopted($before), ...self::display($before)]));
            $now = array_values(array_filter($now, static fn (array $p): bool => ! isset($old[$p['code'].'|'.$p['text']])));
        }

        return array_values(array_unique(array_map(static fn (array $p): string => match (true) {
            str_starts_with($p['code'], 'adopted_') => $p['text'],
            str_starts_with($p['code'], 'display_') => '单上显示的审批和实际不一致：'.$p['text'].'。这条先不算做到，请跟我说是按审批流改单子上的显示，还是按单子上写的补审批，我来改。',
            default => '审批可能被绕过：'.$p['text'].'。这条先不算做到，请跟我说一声，我来改。',
        }, $now)));
    }
}
