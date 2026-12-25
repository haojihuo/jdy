<?php

namespace App\Domain\Generation\DocRules;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Modify\PatchRejectedException;
use App\Domain\Generation\Plan\PlanDiff;
use App\Domain\Generation\Plan\ReferenceIndex;

/**
 * 蓝图里的「单据生成规则」（平台 cube 基础设置 → 系统 → 表单 → 生成规则，由 docgen-service 执行）：
 * 一张单据满足条件时自动（或在列表上点一下）生成另一张单据，并把对应的项带过去。
 *
 * 蓝图节 doc_rules（一条来源 → 目标一条规则）：
 *   key          dr_ + 来源 key + 目标 key 的摘要，同一对单据永远是同一个 key（同步、地址簿按它认）
 *   name         「整改单 → 复查单」，平台列表上显示
 *   source       来源单据的栏目 key；target 目标单据的栏目 key
 *   trigger      approved（来源审批通过后自动）| rejected（被拒绝后自动）| manual（来源列表上勾选后点「生成」）
 *                平台只在审批流程结束时自动触发：来源是普通单据（不走审批）时只能 manual，wanted_auto 记下客户要的是自动
 *   split        record 一条来源生成一张 | row 来源明细的每一行生成一张（row_subform = 那张明细的字段 id）
 *   conditions   [{field: 来源主表项 id, op: eq|ne|empty|not_empty|gt|gte|lt|lte, value}] 全部满足才生成
 *   mappings     [{target: 目标主表项 id, source: {kind: root|row|const|now, field?, value?}, by: auto|chat}]
 *   subforms     [{target: 目标明细 id, source: 来源明细 id, columns: [{target, source}]}] 明细整表带过去
 *   writebacks   [{key, on: generated|approved|rejected, sets: [{field: 来源主表只读项 id, value: {kind: const|now|target, value?, field?}}]}]
 *   submit_mode  submit（生成后直接提交；目标要审批就直接进流程）| draft（生成草稿，由人补填后提交）
 *                草稿模式下目标主表的必填项可以空着（docgen 存草稿放宽了必填；页面 / 手机「提交」草稿时会查必填，
 *                空着的一定要收到草稿的人补齐才提交得了）；直接提交模式仍要求每个必填项都有来源
 *   actor        自动生成时以谁的名义建（生成的单据 created_by = 他，草稿就在他的草稿箱里）：来源主表里必填的
 *                单选「××负责人 / ××责任人」项的 id；没有就是 null = 来源单据的创建人（normalize 按字段算出来，不存客户的话）
 *   auto_map     true：其余同名 / 同义的项自动带过去（字段变了重新对一遍）；客户亲口说的对应（by = chat）不动
 *   left_blank   客户亲口说了「可以先空着」的必填项（名字）：那几项改成了选填（只按客户的话改，不自己放宽必填）
 *   missing      目标里生成时还填不了的必填项（名字，settle 算出来的）：不为空时这条规则「还没配上」，不写进平台，
 *                说明和原型里列出来，等客户说从哪带、填什么（或者说这几项可以先空着）
 *   origin       inferred（建系统时按业务推断的）| chat（对话里加 / 改的）
 *   reason       为什么有这条（给人看的一句话）
 *
 * 平台的硬约束（docgen-service RuleValidator，本地照抄一遍，见 DocRuleCheck）：直接提交时目标的必填项都要有来源（草稿不要求）；
 * 类型要对得上；自动生成只能挂在要审批的单据上；回写只能写来源主表的只读项。
 */
final class DocRules
{
    public const SECTION = 'doc_rules';

    public const TRIGGERS = ['approved', 'rejected', 'manual'];

    /** 一个系统里最多推断出几条（多了反而没人看得过来） */
    public const MAX_INFERRED = 12;

    /** @return list<array<string, mixed>> */
    public static function all(Blueprint $bp): array
    {
        $rules = $bp->get(self::SECTION);

        return is_array($rules) ? array_values(array_filter($rules, 'is_array')) : [];
    }

    /** 配全了、能写进平台的规则（missing 为空） @return list<array<string, mixed>> */
    public static function ready(Blueprint $bp): array
    {
        return array_values(array_filter(self::all($bp), static fn (array $r): bool => ! is_array($r['missing'] ?? null) || $r['missing'] === []));
    }

    public static function keyFor(string $source, string $target): string
    {
        return 'dr_'.substr(sha1($source.'|'.$target), 0, 10);
    }

    /** @return array<string, mixed>|null */
    public static function between(Blueprint $bp, string $source, string $target): ?array
    {
        foreach (self::all($bp) as $rule) {
            if (($rule['source'] ?? '') === $source && ($rule['target'] ?? '') === $target) {
                return $rule;
            }
        }

        return null;
    }

    /** @param list<array<string, mixed>> $rules */
    public static function put(Blueprint $bp, array $rules): Blueprint
    {
        return $bp->with(self::SECTION, array_values($rules));
    }

    /** 来源单据要不要审批（只有要审批的单据平台才能自动生成） */
    public static function isFlow(Blueprint $bp, string $key): bool
    {
        return ($bp->findColumn($key)['node_type'] ?? '') === 'flow_form';
    }

    public static function formName(Blueprint $bp, string $key): string
    {
        return (string) ($bp->findColumn($key)['name'] ?? $key);
    }

    /**
     * 一条规则的标准形状（缺的补默认、认不得的去掉）。不看字段在不在，那是 settle 的事。
     *
     * @param  array<string, mixed>  $rule
     * @return array<string, mixed>
     */
    public static function normalize(Blueprint $bp, array $rule): array
    {
        $source = (string) ($rule['source'] ?? '');
        $target = (string) ($rule['target'] ?? '');
        $trigger = in_array($rule['trigger'] ?? null, self::TRIGGERS, true) ? (string) $rule['trigger'] : 'manual';
        $split = ($rule['split'] ?? '') === 'row' ? 'row' : 'record';

        return [
            'key' => self::keyFor($source, $target),
            'name' => mb_substr(trim((string) ($rule['name'] ?? '')) !== '' ? trim((string) $rule['name']) : self::formName($bp, $source).' → '.self::formName($bp, $target), 0, 60),
            'source' => $source,
            'target' => $target,
            'trigger' => $trigger,
            'wanted_auto' => (bool) ($rule['wanted_auto'] ?? false),
            'split' => $split,
            'row_subform' => $split === 'row' ? (string) ($rule['row_subform'] ?? '') : null,
            'conditions' => array_values(array_filter(is_array($rule['conditions'] ?? null) ? $rule['conditions'] : [], 'is_array')),
            'mappings' => array_values(array_filter(is_array($rule['mappings'] ?? null) ? $rule['mappings'] : [], 'is_array')),
            'subforms' => array_values(array_filter(is_array($rule['subforms'] ?? null) ? $rule['subforms'] : [], 'is_array')),
            'writebacks' => array_values(array_filter(is_array($rule['writebacks'] ?? null) ? $rule['writebacks'] : [], 'is_array')),
            'submit_mode' => ($rule['submit_mode'] ?? '') === 'draft' ? 'draft' : 'submit',
            'auto_map' => (bool) ($rule['auto_map'] ?? true),
            // 客户说了「不用带」的目标项 id：自动对应时跳过
            'no_carry' => array_values(array_unique(array_map('strval', is_array($rule['no_carry'] ?? null) ? $rule['no_carry'] : []))),
            'left_blank' => array_values(array_map('strval', is_array($rule['left_blank'] ?? null) ? $rule['left_blank'] : [])),
            'missing' => array_values(array_map('strval', is_array($rule['missing'] ?? null) ? $rule['missing'] : [])),
            'actor' => DocRuleMapper::actorField($bp, $source),
            'origin' => ($rule['origin'] ?? '') === 'inferred' ? 'inferred' : 'chat',
            'reason' => mb_substr(trim((string) ($rule['reason'] ?? '')), 0, 120),
        ] + (isset($rule['__touched']) ? ['__touched' => true] : [])
          + (is_array($rule['pending'] ?? null) && $rule['pending'] !== [] ? ['pending' => $rule['pending']] : []);
    }

    /**
     * 让每条规则和现在的蓝图对上（补丁器每次改完、建系统产物阶段都调，可重复调）：
     *  - 来源 / 目标单据没了 → 整条去掉；
     *  - 用到的项没了、类型对不上了 → 去掉那一处（条件、对应、明细、回写）；
     *  - auto_map：同名 / 同义的项重新对一遍；状态类的项填「待…」起始值；
     *  - 目标里还没有来源的必填项先试着给默认值（DocRuleMapper::fillRequired）；还是填不了的记进 missing，
     *    这条规则「还没配上」、不写进平台（不替客户把必填改成选填）；这一轮新加或改过的（__touched）说一句缺哪几项；
     *  - 来源不走审批却要自动：改成手工生成，记下 wanted_auto。
     *
     * @return array{0: Blueprint, 1: list<string>}  [对上以后的蓝图, 给人看的说明]
     */
    public static function settle(Blueprint $bp): array
    {
        if (self::all($bp) === []) {
            return [$bp, [], ['unmet' => [], 'info' => []]];
        }
        $notes = [];
        $pendingNotes = [];
        $pendingInfo = [];
        $out = [];
        $seen = [];

        foreach (self::all($bp) as $raw) {
            $rule = self::normalize($bp, $raw);
            $source = $rule['source'];
            $target = $rule['target'];
            $label = self::formName($bp, $source).' → '.self::formName($bp, $target);

            if ($source === '' || $target === '' || $source === $target || ! $bp->isFormColumn($source) || ! $bp->isFormColumn($target)) {
                if ($source !== '' && $target !== '') {
                    $notes[] = '「'.($raw['name'] ?? $label).'」这条自动生成用到的单据不在了，一起去掉了。';
                }

                continue;
            }
            if (isset($seen[$rule['key']])) {
                continue; // 同一对单据只留一条
            }
            $seen[$rule['key']] = true;

            if ($rule['trigger'] !== 'manual' && ! self::isFlow($bp, $source)) {
                $rule['trigger'] = 'manual';
                $rule['wanted_auto'] = true;
            }

            $src = $bp->fields($source);
            $dst = $bp->fields($target);

            // 目标单据还没生成字段（同一批刚建的新单据）：先记着，等字段生成后（产物阶段）再对
            if ($dst === [] || $src === []) {
                $out[] = $rule;

                continue;
            }

            // 对话里说的、当时单据还没有填写项的那几句：现在字段有了，落上
            // 复测 F13（HK13 阻塞②）：逐项落（lenient）——某一项配不上只跳过这一项；条件配不上就整条不建（不能建出没有条件、
            // 勾哪张都生成的规则）。补配的结果单独记一份（$pendingNotes），流水线做完那句话里给客户看
            if (isset($rule['pending'])) {
                $wish = $rule['pending'];
                unset($rule['pending']);
                $wantsIf = is_array($wish['only_if'] ?? null) && $wish['only_if'] !== [];
                $failed = null;
                try {
                    [$bp, $rule, $more, $skipped] = DocRuleWish::apply($bp, $rule, $wish, null, true);
                    $notes = [...$notes, ...$more, ...$skipped];
                    $pendingNotes = [...$pendingNotes, ...$skipped];
                } catch (PatchRejectedException $e) {
                    $failed = \App\Support\Text::rtrim($e->getMessage(), '。');
                }
                if ($wantsIf && $rule['conditions'] === []) {
                    $line = '「'.$rule['name'].'」这条自动生成没建：您要的生成条件没配上'.($failed !== null ? '（'.$failed.'）' : '')
                        .'，没有条件的话勾哪张都会生成，所以先没建；可以再说一次条件。';
                    $notes[] = $line;
                    $pendingNotes[] = $line;

                    continue;
                }
                if ($failed !== null) {
                    $line = '「'.$rule['name'].'」：'.$failed.'，这一句先没配上，可以再说一次。';
                    $notes[] = $line;
                    $pendingNotes[] = $line;
                } elseif ($wantsIf) {
                    $pendingInfo[] = '「'.$rule['name'].'」的生成条件配上了：'.implode('、', array_map(static fn (array $c): string => self::conditionText($bp, $source, $c), $rule['conditions'])).'。';
                }
                $rule['__touched'] = true;
                $src = $bp->fields($source);
            }

            [$rule, $dropped, $changed] = self::prune($rule, $src, $dst);
            foreach ($dropped as $what) {
                $notes[] = '「'.$rule['name'].'」里'.$what.'，已从自动生成里去掉。';
            }
            foreach ($changed as $what) {
                $notes[] = '「'.$rule['name'].'」：'.$what.'。';
            }
            // 复测 F6 · S2：「是 A 或 B」写成了同一项两个 eq（永远不触发）→ 改写成平台能执行的写法；老蓝本再对一遍时也修好
            [$rule['conditions'], $more] = DocRuleConditions::anyOf($rule['conditions'], DocRuleFields::byId(DocRuleFields::root($src)));
            foreach ($more as $what) {
                $notes[] = '「'.$rule['name'].'」：'.$what.'。';
            }

            if ($rule['auto_map']) {
                $rule = DocRuleMapper::autoMap($bp, $rule);
            }

            $rule = DocRuleMapper::fillRequired($bp, $rule);
            // 复测 F22（HK22 · S2，审批不可绕过）：目标单上当审批人用的人员项，一律不带值——程序自动补的去掉；
            // 模型 / 话里映射的拦下并说明（带了来源的申请人，生成的单子提交即自审自过）
            [$rule, $blocked] = self::dropApproverMappings($bp, $rule);
            if ($blocked !== []) {
                $notes[] = '「'.$rule['name'].'」：「'.implode('」「', $blocked).'」是'.self::formName($bp, $target).'的审批人，生成规则不给它带值（带了会变成申请人自己审自己、提交就通过），由提交的人自己选。';
            }
            $rule['missing'] = self::missing($bp, $rule);
            if (($rule['__touched'] ?? false) === true && $rule['missing'] !== []) {
                $notes[] = self::missingText($bp, $rule).'。';
            }
            unset($rule['__touched']);

            $out[] = $rule;
        }

        return [self::put($bp, $out), array_values(array_unique($notes)), ['unmet' => array_values(array_unique($pendingNotes)), 'info' => array_values(array_unique($pendingInfo))]];
    }

    /**
     * 复测 F22（HK22 · S2）：去掉往目标单审批人员项里带值的对应。返回 [规则, 被拦下的非自动对应的项名]。
     *
     * 靠审批人推出来的项（「受领部门」= 整改责任人的部门）一起去掉：那个人由收到草稿的人选，生成时还不知道是谁；
     * 只去掉前一条、留着后一条，平台查不到部门，这一项又必填，整张单就生成不出来。推出来的再往下推的也一样，一层层去掉。
     *
     * @param  array<string, mixed>  $rule
     * @return array{0: array<string, mixed>, 1: list<string>}
     */
    public static function dropApproverMappings(Blueprint $bp, array $rule): array
    {
        $approvers = \App\Domain\Generation\Followthrough\ApproverFields::ids($bp, (string) ($rule['target'] ?? ''));
        if ($approvers === []) {
            return [$rule, []];
        }
        $blocked = [];
        $kept = [];
        foreach ((array) ($rule['mappings'] ?? []) as $m) {
            $t = is_array($m) ? (string) ($m['target'] ?? '') : '';
            if ($t !== '' && isset($approvers[$t])) {
                if (($m['by'] ?? '') !== 'auto') {
                    $blocked[] = $approvers[$t];
                }

                continue;
            }
            $kept[] = $m;
        }
        $gone = $approvers;
        do {
            $before = count($kept);
            foreach ($kept as $i => $m) {
                if (is_array($m) && isset($gone[(string) ($m['source']['of'] ?? '')])) {
                    $gone[(string) ($m['target'] ?? '')] = true;
                    unset($kept[$i]);
                }
            }
        } while (count($kept) < $before);
        $rule['mappings'] = array_values($kept);

        return [$rule, array_values(array_unique($blocked))];
    }

    /**
     * 照着另一栏推、而那一栏生成时没人填的项（「受领部门」照「整改责任人」的部门填，责任人却没有来源）：一定推不出来。
     *
     * @param  array<string, mixed>  $rule
     * @return list<array{id: string, label: string, of: string, required: bool}>
     */
    public static function orphans(Blueprint $bp, array $rule): array
    {
        $rule = self::dropApproverMappings($bp, $rule)[0];
        $filled = array_flip(array_map(static fn (array $m): string => (string) ($m['target'] ?? ''), $rule['mappings']));
        $byId = DocRuleFields::byId($bp->fields((string) $rule['target']));
        $out = [];
        foreach ($rule['mappings'] as $m) {
            $of = (string) ($m['source']['of'] ?? '');
            $to = $byId[(string) ($m['target'] ?? '')] ?? null;
            if ($of !== '' && $to !== null && ! isset($filled[$of])) {
                $out[] = ['id' => (string) $to['id'], 'label' => (string) ($to['label'] ?? ''), 'of' => (string) ($byId[$of]['label'] ?? ''), 'required' => ($to['required'] ?? false) === true];
            }
        }

        return $out;
    }

    /** 一条生成条件的白话（「过期报损项数 大于 0」） */
    private static function conditionText(Blueprint $bp, string $source, array $c): string
    {
        $label = (string) (DocRuleFields::byId($bp->fields($source))[(string) ($c['field'] ?? '')]['label'] ?? ($c['field'] ?? ''));
        $op = ['eq' => '是', 'ne' => '不是', 'gt' => '大于', 'gte' => '不少于', 'lt' => '小于', 'lte' => '不超过', 'empty' => '没填', 'not_empty' => '填了'][(string) ($c['op'] ?? '')] ?? (string) ($c['op'] ?? '');

        return '「'.$label.'」'.$op.(in_array($c['op'] ?? '', ['empty', 'not_empty'], true) ? '' : ' '.(string) ($c['value'] ?? ''));
    }

    /**
     * 去掉对不上的引用。
     *
     * @param  array<string, mixed>  $rule
     * @param  list<array<string, mixed>>  $src
     * @param  list<array<string, mixed>>  $dst
     * @return array{0: array<string, mixed>, 1: list<string>, 2: list<string>}
     */
    private static function prune(array $rule, array $src, array $dst): array
    {
        $dropped = [];
        $srcRoot = DocRuleFields::byId(DocRuleFields::root($src));
        $dstRoot = DocRuleFields::byId(DocRuleFields::root($dst));
        $srcAll = DocRuleFields::byId($src);
        $dstAll = DocRuleFields::byId($dst);

        if ($rule['split'] === 'row') {
            $sub = (string) $rule['row_subform'];
            if ($sub === '' || ($srcAll[$sub]['type'] ?? '') !== 'subform') {
                $rule['split'] = 'record';
                $rule['row_subform'] = null;
                $dropped[] = '按明细一行一张用到的明细不在了，改成一张来源生成一张';
            }
        }
        $rowCols = $rule['split'] === 'row' ? DocRuleFields::byId(DocRuleFields::columnsOf($src, (string) $rule['row_subform'])) : [];

        $conditions = [];
        foreach ($rule['conditions'] as $c) {
            $f = $srcRoot[(string) ($c['field'] ?? '')] ?? null;
            $op = (string) ($c['op'] ?? '');
            if ($f === null || ! in_array($op, DocRuleFields::OPS, true)) {
                $dropped[] = '生成条件用到的一项不在了';

                continue;
            }
            $conditions[] = ['field' => (string) $f['id'], 'op' => $op, 'value' => in_array($op, ['empty', 'not_empty'], true) ? '' : (string) ($c['value'] ?? '')];
        }
        $rule['conditions'] = $conditions;

        $mappings = [];
        $taken = [];
        $changed = [];
        $usedPeople = [];
        foreach ($rule['mappings'] as $m) {
            $to = $dstRoot[(string) ($m['target'] ?? '')] ?? null;
            $source = is_array($m['source'] ?? null) ? $m['source'] : [];
            $kind = (string) ($source['kind'] ?? '');
            if ($to === null || ! DocRuleFields::writable($to) || isset($taken[$to['id']])) {
                if (($m['by'] ?? '') === 'chat') {
                    $dropped[] = '带过去的一项在目标单据里不在了';
                }

                continue;
            }
            // 复测 F11：映射不论是程序配的还是模型 / 对话里写的，入库前一样要过两道检查（F10 只管了程序自动配的）：
            //  ① 两边都是选项、来源的选项目标里没有（维修类型「小修/保养」对「一般维修」）——不带，说明里写清楚；
            //  ② 人员项按角色对：目标「返工技师」取了「申请人」，来源里有同一类人（施工技师）就改取他
            if (in_array($kind, ['root', 'row'], true)) {
                $from = ($kind === 'root' ? $srcRoot : $rowCols)[(string) ($source['field'] ?? '')] ?? null;
                if ($from !== null && ! DocRuleMapper::optionsCarry($from, $to)) {
                    $only = array_values(array_diff(DocRuleFields::options($from), DocRuleFields::options($to)));
                    $changed[] = '「'.($to['label'] ?? '').'」两边的选项不一样（来源的「'.implode('」「', array_slice($only, 0, 4)).'」这边没有），平台不能按选项对应着带，这一项没带，生成后请手选';

                    continue;
                }
                if ($kind === 'root' && $from !== null && in_array((string) ($to['type'] ?? ''), DocRuleFields::MEMBER, true)) {
                    $peer = DocRuleMapper::sameRole(array_values($srcRoot), $to, $usedPeople);
                    if ($peer !== null && (string) $peer['id'] !== (string) $from['id'] && DocRuleMapper::sameRole([$from], $to) === null) {
                        $changed[] = '「'.($to['label'] ?? '').'」改取同一类人「'.($peer['label'] ?? '').'」（原来取的是「'.($from['label'] ?? '').'」）';
                        $source = ['kind' => 'root', 'field' => (string) $peer['id']];
                    }
                    $usedPeople[(string) ($source['field'] ?? '')] = true;
                }
            }
            $ok = match ($kind) {
                'root' => isset($srcRoot[(string) ($source['field'] ?? '')]) && DocRuleFields::fits($srcRoot[(string) $source['field']], $to),
                'row' => isset($rowCols[(string) ($source['field'] ?? '')]) && DocRuleFields::fits($rowCols[(string) $source['field']], $to),
                'const' => in_array((string) ($to['type'] ?? ''), DocRuleFields::CONST_TARGETS, true) && trim((string) ($source['value'] ?? '')) !== '',
                'now' => ($to['type'] ?? '') === 'date_time',
                'member_dept' => in_array((string) ($to['type'] ?? ''), ['department_picker', 'department_multi'], true)
                    && in_array((string) ($dstRoot[(string) ($source['of'] ?? '')]['type'] ?? ''), DocRuleFields::MEMBER, true),
                default => false,
            };
            if (! $ok) {
                if (($m['by'] ?? '') === 'chat') {
                    $dropped[] = '「'.($to['label'] ?? '').'」的来源不在了或类型对不上';
                }

                continue;
            }
            $taken[$to['id']] = true;
            $mappings[] = ['target' => (string) $to['id'], 'source' => array_filter([
                'kind' => $kind,
                'field' => in_array($kind, ['root', 'row'], true) ? (string) $source['field'] : null,
                'value' => $kind === 'const' ? (string) $source['value'] : null,
                'of' => $kind === 'member_dept' ? (string) $source['of'] : null,
            ], static fn ($v): bool => $v !== null), 'by' => ($m['by'] ?? '') === 'chat' ? 'chat' : 'auto'];
        }
        $rule['mappings'] = $mappings;

        $subforms = [];
        foreach ($rule['subforms'] as $s) {
            $t = (string) ($s['target'] ?? '');
            $f = (string) ($s['source'] ?? '');
            if (($dstAll[$t]['type'] ?? '') !== 'subform' || ($srcAll[$f]['type'] ?? '') !== 'subform') {
                $dropped[] = '整张明细带过去用到的明细不在了';

                continue;
            }
            $tc = DocRuleFields::byId(DocRuleFields::columnsOf($dst, $t));
            $sc = DocRuleFields::byId(DocRuleFields::columnsOf($src, $f));
            $columns = [];
            foreach (is_array($s['columns'] ?? null) ? $s['columns'] : [] as $c) {
                $to = $tc[(string) ($c['target'] ?? '')] ?? null;
                $from = $sc[(string) ($c['source'] ?? '')] ?? null;
                if ($to !== null && $from !== null && DocRuleFields::writable($to) && DocRuleFields::fits($from, $to)) {
                    $columns[] = ['target' => (string) $to['id'], 'source' => (string) $from['id']];
                }
            }
            if ($columns !== []) {
                $subforms[] = ['target' => $t, 'source' => $f, 'columns' => $columns, 'by' => ($s['by'] ?? '') === 'chat' ? 'chat' : 'auto'];
            }
        }
        $rule['subforms'] = $subforms;

        $writebacks = [];
        foreach ($rule['writebacks'] as $i => $w) {
            $sets = [];
            foreach (is_array($w['sets'] ?? null) ? $w['sets'] : [] as $s) {
                $f = $srcRoot[(string) ($s['field'] ?? '')] ?? null;
                $value = is_array($s['value'] ?? null) ? $s['value'] : [];
                if ($f === null || (($value['kind'] ?? '') === 'target' && ! isset($dstRoot[(string) ($value['field'] ?? '')]))) {
                    $dropped[] = '回写用到的一项不在了';

                    continue;
                }
                $sets[] = ['field' => (string) $f['id'], 'value' => $value];
            }
            if ($sets !== []) {
                $writebacks[] = [
                    'key' => preg_match('/^[a-z0-9_]{1,16}$/', (string) ($w['key'] ?? '')) === 1 ? (string) $w['key'] : 'w'.($i + 1),
                    'on' => in_array($w['on'] ?? null, ['generated', 'approved', 'rejected'], true) ? (string) $w['on'] : 'generated',
                    'sets' => $sets,
                ];
            }
        }
        $rule['writebacks'] = $writebacks;

        return [$rule, array_values(array_unique($dropped)), array_values(array_unique($changed))];
    }

    /**
     * 平台要求目标的必填项都有来源：生成时还填不了的必填项（名字）。客户说了可以先空着的已经改成选填，不在这里。
     *
     * @param  array<string, mixed>  $rule
     * @return list<string>
     */
    public static function missing(Blueprint $bp, array $rule): array
    {
        $fields = $bp->fields((string) $rule['target']);
        if ($fields === []) {
            return [];
        }
        $mapped = array_flip(array_column($rule['mappings'], 'target'));
        $columnsFilled = [];
        foreach ($rule['subforms'] as $s) {
            $columnsFilled[(string) $s['target']] = array_flip(array_column($s['columns'], 'target'));
        }
        $byId = DocRuleFields::byId($fields);
        $out = [];

        foreach ($fields as $f) {
            if (($f['required'] ?? false) !== true || ! DocRuleFields::writable($f)) {
                continue;
            }
            $sub = DocRuleFields::parentSubform($f, $byId);
            // 生成草稿：主表的必填项可以空着，由收到草稿的人补齐再提交（明细整表带过去的必填列平台仍要求有来源）
            $missing = $sub === null
                ? $rule['submit_mode'] !== 'draft' && ! isset($mapped[(string) $f['id']])
                : isset($columnsFilled[$sub]) && ! isset($columnsFilled[$sub][(string) $f['id']]);
            if ($missing) {
                $out[] = (string) ($f['label'] ?? $f['id']);
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * 「还没配上：整改单的「整改情况」是必填，直接提交时没法填。最快的补法：回我一句「生成草稿」……」。
     * 平台（docgen）直接提交时要求目标的必填项都有来源（RuleValidator::mappings、ValueMapper）；生成草稿时主表必填项可以空着，
     * 所以最快的补法是改成生成草稿；明细整表带过去的必填列草稿也要有来源，只能说从哪一列带。
     *
     * @param  array<string, mixed>  $rule
     */
    public static function missingText(Blueprint $bp, array $rule): string
    {
        $source = (string) $rule['source'];
        $srcName = self::formName($bp, $source);
        $dst = self::formName($bp, (string) $rule['target']);
        $srcRoot = DocRuleFields::root($bp->fields($source));
        $used = [];
        foreach ($rule['mappings'] as $m) {
            if (in_array($m['source']['kind'] ?? '', ['root', 'row'], true)) {
                $used[(string) $m['source']['field']] = true;
            }
        }
        // 明细整表带过去的必填列（草稿也要有来源）；别的都是主表项（直接提交才要求）
        $dstFields = $bp->fields((string) $rule['target']);
        $columns = [];
        foreach ($rule['subforms'] as $sub) {
            foreach (DocRuleFields::columnsOf($dstFields, (string) $sub['target']) as $c) {
                $columns[] = (string) ($c['label'] ?? '');
            }
        }
        $rootMissing = array_diff($rule['missing'], $columns) !== [];
        $carry = [];
        $approvers = \App\Domain\Generation\Followthrough\ApproverFields::ids($bp, (string) $rule['target']);
        foreach (DocRuleFields::root($bp->fields((string) $rule['target'])) as $f) {
            $label = (string) ($f['label'] ?? '');
            // 复测 F22（HK22 · S2）：审批人员项不建议从来源带（带了就是自审自过）
            if (! in_array($label, $rule['missing'], true) || isset($approvers[(string) ($f['id'] ?? '')])) {
                continue;
            }
            if (($f['type'] ?? '') === 'select_data' || in_array((string) ($f['type'] ?? ''), DocRuleFields::TEXT, true)) {
                continue;
            }
            foreach ($srcRoot as $from) {
                if (! isset($used[(string) $from['id']]) && DocRuleFields::fits($from, $f) && ! in_array((string) ($from['type'] ?? ''), DocRuleFields::NON_DATA, true)) {
                    $used[(string) $from['id']] = true;
                    $carry[] = $label.'带'.$srcName.'的'.$from['label'];
                    break;
                }
            }
        }
        $names = array_slice($rule['missing'], 0, 6);
        $head = '「'.$rule['name'].'」还没配上：'.$dst.'的「'.implode('」「', $names).'」'.(count($rule['missing']) > 6 ? '等 '.count($rule['missing']).' 项' : '');

        if ($rootMissing) {
            return $head.'是必填，直接提交时没法填（平台不许直接提交的单子缺必填项）。最快的补法：回我一句「生成草稿」就配上'
                .'（草稿里这几项空着，由收到草稿的人补齐了才提交得了）'
                .($carry !== [] ? '；或者说「'.implode('，', $carry).'」' : '').'；也可以换成你要的来源或固定值';
        }

        return $head.'是明细里的必填列，生成时没有来源（明细整张带过去时平台要求必填列都有来源，草稿也一样）。说一下这几列从'.$srcName.'明细的哪一列带，就配上';
    }

    /**
     * 生成的单据以谁的名义建、草稿出现在谁那里（给人看的）。
     *
     * @param  array<string, mixed>  $rule
     */
    public static function actorText(Blueprint $bp, array $rule): string
    {
        $src = self::formName($bp, (string) $rule['source']);
        if ($rule['trigger'] === 'manual') {
            return '点「生成」的人';
        }
        $field = DocRuleFields::byId($bp->fields((string) $rule['source']))[(string) ($rule['actor'] ?? '')] ?? null;

        return $field !== null ? $src.'里填的「'.$field['label'].'」' : $src.'的创建人（提交'.$src.'的人）';
    }

    /**
     * 生成草稿时留给收到草稿的人补的主表必填项（名字）。
     *
     * @param  array<string, mixed>  $rule
     * @return list<string>
     */
    public static function fillLater(Blueprint $bp, array $rule): array
    {
        if ($rule['submit_mode'] !== 'draft') {
            return [];
        }
        $mapped = array_flip(array_column($rule['mappings'], 'target'));
        $out = [];
        foreach (DocRuleFields::root($bp->fields((string) $rule['target'])) as $f) {
            if (($f['required'] ?? false) === true && DocRuleFields::writable($f) && ! isset($mapped[(string) $f['id']])) {
                $out[] = (string) ($f['label'] ?? $f['id']);
            }
        }

        return $out;
    }

    // ---------- 给人看的话 ----------

    /**
     * 复测 F11（会话 77）：生成条件用到、却没有值来源的项（名字）。有值来源 = 自动计算（公式默认值 / 公式）、必填、有默认值、
     * 或者别的生成规则 / 回写会写它；只读又没有公式的一定没有。没有值来源的项平时是空的，「不合格项数 > 0」这种条件永远不满足。
     *
     * @param  array<string, mixed>  $rule
     * @return list<string>
     */
    /**
     * 复测 F12（HK12 阻塞①）：条件用到的项有公式，但公式往下引用的项没有值来源（「有差异项数」= SUM([盘点明细-差异计数])，
     * 差异计数没公式、只读）——平时永远是 0，条件同样永远不满足。
     *
     * @param  array<string, mixed>  $rule
     * @return list<array{label: string, leaves: list<string>}>
     */
    public static function brokenChains(Blueprint $bp, array $rule): array
    {
        $out = [];
        $source = (string) ($rule['source'] ?? '');
        $fields = DocRuleFields::byId($bp->fields($source));
        foreach (is_array($rule['conditions'] ?? null) ? $rule['conditions'] : [] as $c) {
            $f = $fields[(string) ($c['field'] ?? '')] ?? null;
            if ($f === null || in_array((string) ($c['op'] ?? ''), ['empty', 'not_empty'], true)) {
                continue;
            }
            $leaves = \App\Domain\Generation\Modify\FormulaChain::deadLeaves($bp, $source, (string) $f['id']);
            if ($leaves !== []) {
                $out[] = ['label' => (string) ($f['label'] ?? $f['id']), 'leaves' => $leaves];
            }
        }

        return $out;
    }

    public static function unsourcedConditions(Blueprint $bp, array $rule): array
    {
        $conditions = is_array($rule['conditions'] ?? null) ? $rule['conditions'] : [];
        if ($conditions === []) {
            return [];
        }
        $source = (string) ($rule['source'] ?? '');
        $fields = DocRuleFields::byId(DocRuleFields::root($bp->fields($source)));
        $written = [];
        foreach (is_array($bp->get('doc_rules')) ? $bp->get('doc_rules') : [] as $r) {
            if (! is_array($r)) {
                continue;
            }
            if ((string) ($r['target'] ?? '') === $source) {
                foreach ((array) ($r['mappings'] ?? []) as $m) {
                    $written[(string) ($m['target'] ?? '')] = true;
                }
            }
            if ((string) ($r['source'] ?? '') === $source) {
                foreach ((array) ($r['writebacks'] ?? []) as $w) {
                    foreach ((array) ($w['sets'] ?? []) as $set) {
                        $written[(string) ($set['field'] ?? '')] = true;
                    }
                }
            }
        }
        $out = [];
        foreach ($conditions as $c) {
            $op = (string) ($c['op'] ?? '');
            $f = $fields[(string) ($c['field'] ?? '')] ?? null;
            if ($f === null || in_array($op, ['empty', 'not_empty'], true) || isset($written[(string) $f['id']])) {
                continue;
            }
            $ss = is_array($f['specialSettings'] ?? null) ? $f['specialSettings'] : [];
            $formula = (($ss['defaultMode'] ?? '') === 'formula' && trim((string) ($ss['defaultFormulaText'] ?? '')) !== '')
                || trim((string) ($ss['formulaText'] ?? '')) !== '' || trim((string) ($f['formula'] ?? '')) !== '';
            $default = ! in_array($ss['defaultValue'] ?? '', ['', null, []], true) || ($ss['defaultCurrentTime'] ?? false) === true;
            $readonly = ($f['readonly'] ?? false) === true;
            $required = ($f['required'] ?? false) === true;
            // 系统项（创建人、提交时间、流水号…）平台自己填
            if (in_array((string) ($f['type'] ?? ''), ['creator', 'created_at', 'updated_at', 'serial_number', 'auto_number', 'flow_status'], true)) {
                continue;
            }
            // 复测 F19（HK19 · S-A5 / G-A2）：让人选的单选 / 下拉 / 勾选项（「提车满意度」选「不满意」）不必填也有值来源——
            // 填的人选了就有，条件能满足，不能说「平时是空的、条件永远不满足」
            if (! $readonly && in_array((string) ($f['type'] ?? ''), DocRuleFields::CHOICE, true)) {
                continue;
            }
            if (! $formula && ($readonly || (! $required && ! $default))) {
                $out[] = (string) ($f['label'] ?? $f['id']);
            }
        }

        return array_values(array_unique($out));
    }

    public static function triggerText(array $rule, Blueprint $bp): string
    {
        $src = self::formName($bp, (string) $rule['source']);

        return match ($rule['trigger']) {
            'approved' => $src.'审批通过后自动生成',
            'rejected' => $src.'审批被退回（不通过）后自动生成',
            default => '在'.$src.'列表上勾选后点「生成」',
        };
    }

    /**
     * 一条规则用业务话说清楚：什么时候、什么条件、带哪几项、哪几项留给人填、哪点平台做不到。
     *
     * @param  array<string, mixed>  $rule
     */
    public static function describe(Blueprint $bp, array $rule, bool $full = true): string
    {
        // 说的要和真正写进平台的一样：不带的审批人、靠他推的部门，算在「由他补齐」里
        $rule = self::dropApproverMappings($bp, $rule)[0];
        $src = self::formName($bp, (string) $rule['source']);
        $dst = self::formName($bp, (string) $rule['target']);
        $srcFields = DocRuleFields::byId($bp->fields((string) $rule['source']));
        $dstFields = DocRuleFields::byId($bp->fields((string) $rule['target']));
        $parts = [self::triggerText($rule, $bp).$dst];

        if ($rule['split'] === 'row') {
            $parts[] = '明细「'.($srcFields[(string) $rule['row_subform']]['label'] ?? '').'」每一行生成一张';
        }
        $conds = self::conditionsText($rule, $srcFields);
        if ($conds !== '') {
            $parts[] = '只在'.$conds.'时生成';
        }
        if ($full) {
            $carried = [];
            foreach ($rule['mappings'] as $m) {
                $to = (string) ($dstFields[(string) $m['target']]['label'] ?? '');
                $kind = (string) ($m['source']['kind'] ?? '');
                $carried[] = match ($kind) {
                    'const' => '「'.$to.'」填「'.($m['source']['value'] ?? '').'」',
                    'now' => '「'.$to.'」填生成时的时间',
                    'member_dept' => '「'.$to.'」填「'.($dstFields[(string) ($m['source']['of'] ?? '')]['label'] ?? '').'」的部门',
                    // 复测 F10：名字不一样的说清楚从哪一项取（「返工技师」取「施工技师」）
                    default => (static function () use ($to, $m, $srcFields): string {
                        $from = (string) ($srcFields[(string) ($m['source']['field'] ?? '')]['label'] ?? '');

                        return '「'.$to.'」'.($from !== '' && ! self::same($from, $to) ? '（取「'.$from.'」）' : '');
                    })(),
                };
            }
            foreach ($rule['subforms'] as $s) {
                $carried[] = '明细「'.($dstFields[(string) $s['target']]['label'] ?? '').'」整张带过去';
            }
            if ($carried !== []) {
                $parts[] = '带过去：'.implode('、', array_slice($carried, 0, 10)).(count($carried) > 10 ? ' 等 '.count($carried).' 项' : '');
            }
            // 复测 F16（HK16 · G-A3）：名字不一样、意思也不一样的对应（「补偿金额」取「退款金额」）醒目说出来，请客户核对
            foreach (self::clashes($rule, $srcFields, $dstFields) as [$from, $to]) {
                $parts[] = '⚠ 请核对：「'.$to.'」取的是「'.$from.'」，两项意思不一样（是按话里推测的对应），生成出来「'.$to.'」会显示成「'.$from.'」的值；不对的话说「'.$to.'不用带」';
            }
            if ($rule['left_blank'] !== []) {
                $parts[] = '「'.implode('」「', array_slice($rule['left_blank'], 0, 6)).'」按你说的先空着，生成后由后面的人补';
            }
            // 复测 F22（HK22 · S2）：审批人员项不带值，照实说
            $approvers = array_values(\App\Domain\Generation\Followthrough\ApproverFields::ids($bp, (string) $rule['target']));
            if ($approvers !== []) {
                $parts[] = '「'.implode('」「', array_slice($approvers, 0, 6)).'」是'.$dst.'的审批人，不从'.$src.'带值（带了会变成申请人自己审自己），由提交的人选';
            }
            foreach (DocRuleMapper::optionMismatches($bp, $rule) as $line) {
                $parts[] = $line;
            }
            if ($rule['submit_mode'] === 'draft') {
                $who = self::actorText($bp, $rule);
                $later = self::fillLater($bp, $rule);
                $parts[] = '生成的是草稿，以'.$who.'的名义建，草稿出现在他的「草稿箱」里'
                    .($later !== [] ? '；「'.implode('」「', array_slice($later, 0, 6)).'」'.(count($later) > 6 ? '等' : '').'由他补齐了才提交得了（提交时会查必填）' : '，他看过再提交');
            }
            foreach ($rule['writebacks'] as $w) {
                $sets = [];
                foreach ($w['sets'] as $s) {
                    $label = (string) ($srcFields[(string) $s['field']]['label'] ?? '');
                    $v = $s['value'];
                    $sets[] = '「'.$label.'」'.match ((string) ($v['kind'] ?? '')) {
                        'const' => '改成「'.($v['value'] ?? '').'」',
                        'now' => '填上时间',
                        'target' => '填'.$dst.'的「'.($dstFields[(string) ($v['field'] ?? '')]['label'] ?? '').'」',
                        default => '更新',
                    };
                }
                $when = ['generated' => $dst.'生成出来时', 'approved' => $dst.'审批通过时', 'rejected' => $dst.'审批被退回时'][$w['on']] ?? '';
                $parts[] = $when.'回写'.$src.'：'.implode('、', $sets);
            }
        }
        // 复测 F11（会话 77）：条件用到的项没有值来源（不合格项数不会算、也不必填）→ 规则永远不触发，如实说
        foreach (self::unsourcedConditions($bp, $rule) as $label) {
            $parts[] = '注意：生成条件用到的「'.$label.'」不会自动算、也不是必填，平时是空的，条件永远不满足——要让它生效，得把「'.$label.'」改成必填或改成自动计算';
        }
        foreach (self::brokenChains($bp, $rule) as $b) {
            $parts[] = '注意：生成条件用到的「'.$b['label'].'」是自动算的，但它引用的「'.implode('」「', $b['leaves']).'」没有公式、也没人填，「'.$b['label'].'」会一直是 0 或空，条件永远不满足——要让它生效，得给「'.implode('」「', $b['leaves']).'」配上公式';
        }
        if ($rule['wanted_auto'] && $rule['trigger'] === 'manual') {
            $parts[] = $src.'不走审批，平台只能在审批流程结束时自动生成，所以先做成列表上勾选（可以一次勾多张）后点「生成」；要全自动只能让'.$src.'走审批（系统还没发布时能改成要审批的单据，已经发布的改不了类型）';
        }

        if ($rule['missing'] !== []) {
            return self::missingText($bp, $rule).'（想要的是：'.implode('；', $parts).'）。';
        }

        return $src.' → '.$dst.'：'.implode('；', $parts).'。';
    }

    /** @param array<string, array<string, mixed>> $srcFields */
    public static function conditionsText(array $rule, array $srcFields): string
    {
        $out = [];
        $by = [];
        foreach ($rule['conditions'] as $c) {
            $by[(string) $c['field']][] = $c;
        }
        $done = [];
        foreach ($rule['conditions'] as $c) {
            $field = (string) $c['field'];
            if (isset($done[$field])) {
                continue;
            }
            // 复测 F6 · S2：「填了 + 不是其余选项」就是「是 A 或 B」，照客户的说法写
            $any = DocRuleConditions::asAnyOf($by[$field], $srcFields[$field] ?? null);
            if ($any !== null) {
                $done[$field] = true;
                $out[] = '「'.($srcFields[$field]['label'] ?? '').'」是「'.implode('」或「', $any).'」';

                continue;
            }
            $label = '「'.($srcFields[(string) $c['field']]['label'] ?? '').'」';
            $v = '「'.$c['value'].'」';
            $out[] = match ($c['op']) {
                'eq' => $label.'是'.$v,
                'ne' => $label.'不是'.$v,
                'empty' => $label.'没填',
                'not_empty' => $label.'填了',
                'gt' => $label.'大于 '.$c['value'],
                'gte' => $label.'不少于 '.$c['value'],
                'lt' => $label.'小于 '.$c['value'],
                'lte' => $label.'不超过 '.$c['value'],
                default => $label,
            };
        }

        return implode('并且', $out);
    }

    /** 写进提示词的现有规则清单（改、删时照着认） */
    public static function promptText(Blueprint $bp): string
    {
        $rules = self::all($bp);
        if ($rules === []) {
            return '';
        }
        $lines = ['系统里已有的自动生成单据（单据生成规则；改、删用 set_doc_rule / remove_doc_rule，formKey 是来源、to 是目标）：'];
        foreach ($rules as $rule) {
            $rule = self::normalize($bp, $rule);
            $lines[] = '- formKey='.$rule['source'].' to='.$rule['target'].'：'.self::describe($bp, $rule);
        }

        return implode("\n", $lines);
    }

    /** 两个名字是不是同一项（折叠后一样或同义） */
    /**
     * 复测 F16（HK16 · G-A3）：带值两边名字不同、意思也明显不同（「退款金额」→「补偿金额」）的对应。
     *
     * @return list<array{0: string, 1: string}>  [来源项名, 目标项名]
     */
    public static function clashes(array $rule, array $srcFields, array $dstFields): array
    {
        $out = [];
        foreach ((array) ($rule['mappings'] ?? []) as $m) {
            if (! is_array($m) || ! in_array((string) ($m['source']['kind'] ?? ''), ['root', 'row'], true)) {
                continue;
            }
            $from = (string) ($srcFields[(string) ($m['source']['field'] ?? '')]['label'] ?? '');
            $to = (string) ($dstFields[(string) ($m['target'] ?? '')]['label'] ?? '');
            if (self::meaningDiffers($from, $to)) {
                $out[] = [$from, $to];
            }
        }

        return $out;
    }

    /** 「退款金额」↔「补偿金额」：后面的主体词一样、前面的修饰一个字都不沾（「考试科目」↔「补考科目」沾「考」，不算） */
    public static function meaningDiffers(string $a, string $b): bool
    {
        $clean = static fn (string $s): string => (string) preg_replace('/（[^）]*）|\([^)]*\)|\s+/u', '', $s);
        $a = $clean($a);
        $b = $clean($b);
        if ($a === '' || $b === '' || self::same($a, $b) || str_contains($a, $b) || str_contains($b, $a)) {
            return false;
        }
        $ca = preg_split('//u', $a, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $cb = preg_split('//u', $b, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $k = 0;
        while ($k < min(count($ca), count($cb)) && $ca[count($ca) - 1 - $k] === $cb[count($cb) - 1 - $k]) {
            $k++;
        }
        if ($k < 2) {
            return false;
        }
        $qa = array_slice($ca, 0, count($ca) - $k);
        $qb = array_slice($cb, 0, count($cb) - $k);

        return $qa !== [] && $qb !== [] && array_intersect($qa, $qb) === [] && preg_match('/^(?:人|员|名|名称|姓名|编号|日期|时间)$/u', implode('', array_slice($ca, -$k))) !== 1;
    }

    public static function same(string $a, string $b): bool
    {
        return $a !== '' && (ReferenceIndex::fold($a) === ReferenceIndex::fold($b) || PlanDiff::sameMeaning($a, $b));
    }
}
