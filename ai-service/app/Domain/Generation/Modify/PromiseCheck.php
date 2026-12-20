<?php

namespace App\Domain\Generation\Modify;

use App\Domain\Generation\Artifacts\DataFlowBuilder;
use App\Domain\Generation\Artifacts\ReportDraft;
use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Modify\Ops\ReportOps;

/**
 * 方案卡承诺核对（复测 F10 · 通用防线，堵「假完成」这一整类）。
 *
 * 起因：会话 65 方案卡 #99 写的是「预警里加上保管人和下次到期日期」「只看可用或限用」，客户同意了；
 * 执行时原预警一列没加，另建了一张汇总表，筛选也丢了，回复却说「1 处都改好了 ✓」「和您说的对上了」。
 * 以前的核对只看「方案里点到的名字在改动里出现过没有」（ExecutionReport::covered），新汇总表的名字里带着原预警的名字，就算对上了。
 *
 * 现在：
 *  1. 出卡时把方案卡的每一条拆成结构化的承诺（extract）：动哪张报表 / 哪张表单 / 生成规则 / 审批 / 看板，
 *     加 / 删 / 改哪一项，筛选值，窗口天数……，存进 analysis_json.promises；
 *  2. 同意后拿最终蓝本逐条核对（verify）：报表看输出列、筛选条件、分组；表单看那一项在不在、必填、改名、选项、类型；
 *     生成规则 / 审批 / 看板看真的变了没有、点名的角色在不在；
 *  3. 对不上的判「没做到」，进 audit.unmet（回复「没做到的」、对账段、流水线检查完那句话都读它），状态行不打勾。
 *
 * 只在认得准的时候判「没做到」：目标和要核的那一项都认出来了才核；认不准的记 unchecked，不说成没做到（不制造「假失败」）。
 * 纯规则、不调模型。
 */
final class PromiseCheck
{
    private const RULE = '/(自动生成|生成规则|自动出(一张|一份|单)|自动建(一张|一份|单)|自动创建|生成一张|生成.{0,8}草稿)/u';

    /** 「单号自动生成」「金额自动算」不是生成规则 */
    private const NOT_RULE = '/(编号|单号|流水号|序号|自动生成.{0,4}(公式|数值|金额|日期))/u';

    private const APPROVAL = '/(审批|审核|批准|会签|签批|知会|抄送|审批人|审批节点|流程节点)/u';

    private const BOARD = '/(看板|驾驶舱|仪表盘|图表)/u';

    private const ADD = '/(加|新增|增加|添加|补上|补一|多一|新加)/u';

    private const REMOVE = '/(删掉|删除|删了|去掉|拿掉|不要了|砍掉|撤掉|移除)/u';

    private const FILTER = '/(只看|只算|只留|只要|只统计|只显示|只列|筛选|范围|不算|排除|不再出现|不包括|不包含|不显示|过滤|收窄)/u';

    private const NEGATIVE = '/(不算|排除|不再出现|不包括|不包含|不显示|去掉|剔除|不列)/u';

    private const COLUMN = '/(列|显示|带上|带出|加上|加入|列进|列出|多看|输出|字段)/u';

    private const NEW_REPORT = '/(另(建|加|做|起)|新建|新做|再加一张|加一张|新增一张|另外一张|单独一张)/u';

    /** 挪到最前 / 最上 / 第一个 */
    private const MOVE_FIRST = '/(挪|移|放|排|调|提)(到|在|至)?[^，,。；;]{0,8}?(最前|最上|第一|顶部|开头|最左)|置顶|排第一|放最前/u';

    /** 要把某一项改成自动算 */
    private const AUTO_CALC = '/(?:改成|改为|做成|变成|要|得|能)?\s*(?:自动(?:计算|算|统计|汇总|求和|合计|加总)|用公式算|改成公式)/u';

    /** 单据名常见的尾巴：「新建「换人通知」记录」「加一张巡检表」 */
    private const FORM_TAIL = '/(单|表|记录|台账|登记|档案|清单|通知|报告|日志|申请|计划|台帐)$/u';

    // ---------- 1. 拆承诺 ----------

    /**
     * @param  list<array{title?: string, detail?: string}>  $planItems
     * @param  list<array<string, mixed>>  $ops
     * @return list<array<string, mixed>>
     */
    public static function extract(array $planItems, array $ops, Blueprint $before, bool $fromCard = true): array
    {
        $out = [];
        $seen = [];

        foreach ($planItems as $item) {
            if (! is_array($item)) {
                continue;
            }
            $title = trim((string) ($item['title'] ?? ''));
            $text = trim((string) preg_replace('/^[。\s]+|[。\s]+$/u', '', $title.'。'.(string) ($item['detail'] ?? '')));

            if ($text === '') {
                continue;
            }

            foreach (self::fromItem($title !== '' ? $title : mb_substr($text, 0, 20), $text, $ops, $before) as $p) {
                $key = json_encode([$p['item'] ?? '', $p['kind'], $p['target'] ?? '', $p['subjects'] ?? [], $p['values'] ?? [], $p['negatives'] ?? [], $p['number'] ?? null], JSON_UNESCAPED_UNICODE);
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $out[] = $p;
            }
        }

        // 复测 F17（HK17 · S-A1）：方案卡的承诺只来自结构化操作。说明 / 理由文字里的一句（「实际时长仍由签到、签退时间自动算出来」）
        // 没有对应的操作，就不是承诺——以前它被拆成「给签退时间加公式」，签退时间是手填项，判了「没做到」（假失败）。
        // 直接改模式（Verdict::direct）条目是客户自己的原话（要求，不是说明），不走这一道，没做的照样说没做到。
        return $fromCard ? self::onlyFromOps($out, $planItems, array_values(array_filter($ops, 'is_array')), $before) : $out;
    }

    /** 审批类操作 */
    private const APPROVAL_OPS = ['set_pattern', 'update_node_approver', 'rename_node', 'insert_node', 'remove_node', 'move_node', 'set_node_fields', 'set_node_rollback', 'convert_to_flow', 'add_condition_branch', 'set_node_cc', 'set_node_signature', 'set_branch_condition'];

    /**
     * 复测 F17：文字拆出的承诺只留有操作撑着的；操作里有、文字没拆出来的（生成规则、新建 / 删单据、公式、必填、加项）按操作补上，
     * 挂到说到它的那一条（没有说到的挂到还没有承诺的第一条）。
     *
     * @param  list<array<string, mixed>>  $promises
     * @param  list<array<string, mixed>>  $ops
     * @return list<array<string, mixed>>
     */
    private static function onlyFromOps(array $promises, array $planItems, array $ops, Blueprint $before): array
    {
        $kept = [];
        foreach ($promises as $p) {
            $b = self::backed($p, $ops, $before);
            if ($b !== null) {
                $kept[] = $b;
            }
        }

        $titles = [];
        $texts = [];
        foreach ($planItems as $item) {
            if (! is_array($item)) {
                continue;
            }
            $t = trim((string) ($item['title'] ?? ''));
            $text = trim($t.'。'.(string) ($item['detail'] ?? ''));
            $t = $t !== '' ? $t : mb_substr($text, 0, 20);
            if ($t !== '') {
                $titles[] = $t;
                $texts[$t] = $text;
            }
        }
        if ($titles === []) {
            return $kept;
        }
        $cardText = implode("\n", $texts);

        foreach (self::opPromises($ops, $before) as $op) {
            $covered = false;
            foreach ($kept as $k) {
                if ($k['kind'] === $op['kind'] && ($op['kind'] !== 'rule' || array_intersect((array) ($k['forms'] ?? []), $op['forms']) !== [])
                    && (! isset($op['subjects']) || array_intersect(array_map([self::class, 'norm'], (array) ($k['subjects'] ?? [])), array_map([self::class, 'norm'], $op['subjects'])) !== [])) {
                    $covered = true;
                    break;
                }
            }
            if ($covered) {
                continue;
            }
            // 挂到哪几条：说到了操作里那张单据 / 那一项、而且说的就是这件事（生成规则说到「生成 / 带过去…」，新建说到「新建 / 加一张…」）。
            // 卡上没有哪一条在说这件事的（程序按原话补的操作、模型没写进方案条目），不挂：做没做到由「这次实际改了」照实列，不拿来判某一条没做到
            $about = match ($op['kind']) {
                'rule', 'rule_remove' => '/生成|带过去|带上|带到|带进|草稿|规则|自动出|自动开/u',
                'form_add' => '/新建|新增|新加|加一张|建一张|多一张|建/u',
                'form_remove' => '/删|去掉|不要|移除|拿掉/u',
                'field_formula' => '/公式|自动算|算出|计算|合计|求和|相减|相乘|等于/u',
                default => '/./u',
            };
            $owners = [];
            foreach ($titles as $t) {
                $hay = $texts[$t];
                $hit = false;
                foreach ($op['names'] as $n) {
                    $hit = $hit || (mb_strlen($n) >= 2 && str_contains($hay, $n));
                }
                if ($hit && preg_match($about, $hay) === 1) {
                    $owners[] = $t;
                }
            }
            foreach ($owners as $t) {
                $p = ['item' => $t] + array_diff_key($op, ['names' => true]);
                if ($p['kind'] === 'rule') {
                    // 核「怎么生成」以整张卡写的为准（卡上写了勾选后点生成，就不按原话要自动去判）
                    $p['text'] = mb_substr($cardText, 0, 400);
                }
                $kept[] = $p;
                // 这一条有了按操作核的承诺，「一条里涉及多张单据」那个占位就不要了
                $kept = array_values(array_filter($kept, static fn (array $k): bool => ! (($k['item'] ?? '') === $t && $k['kind'] === 'unchecked')));
            }
        }

        return $kept;
    }

    /**
     * 文字拆出的这条承诺有没有操作撑着；有就返回（字段类只留操作动到的那几项），没有返回 null。
     *
     * @param  list<array<string, mixed>>  $ops
     */
    private static function backed(array $p, array $ops, Blueprint $before): ?array
    {
        $names = array_map(static fn (array $o): string => (string) ($o['op'] ?? ''), $ops);
        $kind = (string) $p['kind'];
        if ($kind === 'unchecked') {
            return $p;
        }
        if ($kind === 'rule' || $kind === 'rule_remove') {
            return array_intersect($names, ['set_doc_rule', 'remove_doc_rule']) !== [] ? $p : null;
        }
        if (str_starts_with($kind, 'report_')) {
            return array_intersect($names, ['set_report', 'regenerate_data_flow', 'remove_data_flow']) !== [] ? $p : null;
        }
        if ($kind === 'dashboard' || $kind === 'dashboard_first') {
            return self::opsTouchBoards($ops) || array_intersect($names, ['set_dashboard_theme', 'add_dashboard', 'remove_dashboard']) !== [] ? $p : null;
        }
        if ($kind === 'approval') {
            return array_intersect($names, self::APPROVAL_OPS) !== [] ? $p : null;
        }
        if ($kind === 'form_add') {
            return in_array('add_form', $names, true) ? $p : null;
        }
        if ($kind === 'form_remove') {
            return in_array('remove_column', $names, true) ? $p : null;
        }
        if (! str_starts_with($kind, 'field_')) {
            return $p;
        }
        $formKey = (string) ($p['target'] ?? '');
        $touched = self::opFieldLabels($ops, $formKey, $before, $kind === 'field_formula');
        if ($touched === []) {
            return null;
        }
        $subjects = (array) ($p['subjects'] ?? []);
        if ($subjects === []) {
            return $p;
        }
        // 复测 F19（HK19 · S-A4）：名字只是部分对上（「施工金额（元）」⊂「平均施工金额」）、而它本身就是这张单上另一项的名字——
        // 说的是那一项，不是这次动到的这一项，不挂（以前挂上后核「施工金额不是自动算的」→ 假失败）
        $existing = [];
        foreach ($before->fields($formKey) as $bf) {
            if (is_array($bf)) {
                $existing[self::norm((string) ($bf['label'] ?? ''))] = true;
            }
        }
        $keep = array_values(array_filter($subjects, static function ($s) use ($touched, $existing): bool {
            $n = self::norm((string) $s);
            foreach ($touched as $l) {
                $m = self::norm($l);
                if ($n !== '' && $m !== '' && $n === $m) {
                    return true;
                }
            }
            foreach ($touched as $l) {
                $m = self::norm($l);
                if ($n !== '' && $m !== '' && (str_contains($m, $n) || str_contains($n, $m)) && ! isset($existing[$n])) {
                    return true;
                }
            }

            return false;
        }));

        return $keep === [] ? null : array_merge($p, ['subjects' => $keep]);
    }

    /**
     * 这批操作在这张单据上动到的项（名字）。公式承诺只认 set_formula（或带公式的 add_field）。
     *
     * @return list<string>
     */
    private static function opFieldLabels(array $ops, string $formKey, Blueprint $before, bool $formulaOnly): array
    {
        $byId = [];
        foreach ($before->fields($formKey) as $f) {
            if (is_array($f)) {
                foreach (['id', 'code', 'key'] as $k) {
                    if ((string) ($f[$k] ?? '') !== '') {
                        $byId[(string) $f[$k]] = (string) ($f['label'] ?? '');
                    }
                }
            }
        }
        $out = [];
        foreach ($ops as $op) {
            if ((string) ($op['formKey'] ?? '') !== $formKey) {
                continue;
            }
            $name = (string) ($op['op'] ?? '');
            if ($formulaOnly && $name !== 'set_formula' && ! ($name === 'add_field' && trim((string) ($op['field']['formula'] ?? '')) !== '')) {
                continue;
            }
            if ($formulaOnly || in_array($name, ['add_field', 'update_field', 'remove_field', 'set_formula', 'set_fill', 'add_subform', 'set_serial_rule', 'reorder_fields'], true)) {
                foreach ([(string) ($op['field']['label'] ?? ''), (string) ($op['label'] ?? ''), (string) ($byId[(string) ($op['fieldId'] ?? '')] ?? ''), (string) ($op['set']['label'] ?? '')] as $l) {
                    if ($l !== '') {
                        $out[] = $l;
                    }
                }
                foreach ((array) ($op['fills'] ?? []) as $fill) {
                    if (is_array($fill) && (string) ($fill['to'] ?? '') !== '') {
                        $out[] = (string) $fill['to'];
                    }
                }
                if ($name === 'set_serial_rule') {
                    $out[] = '编号';
                }
                if ($name === 'reorder_fields') {
                    array_push($out, ...array_values($byId));
                }
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * 操作本身就是承诺：生成规则（加 / 去掉）、新建 / 删掉单据、给某一项设公式。names 是挂条目时用来对的名字。
     *
     * @return list<array<string, mixed>>
     */
    private static function opPromises(array $ops, Blueprint $before): array
    {
        $formName = static fn (string $k): string => (string) ($before->findColumn($k)['name'] ?? '');
        $keyOf = static function (string $ref) use ($before): string {
            if ($ref === '') {
                return '';
            }
            if ($before->findColumn($ref) !== null) {
                return $ref;
            }
            foreach ($before->formColumns() as $c) {
                if (self::sameName((string) ($c['name'] ?? ''), $ref)) {
                    return (string) $c['key'];
                }
            }

            return '';
        };
        $out = [];
        foreach ($ops as $op) {
            $name = (string) ($op['op'] ?? '');
            if ($name === 'set_doc_rule' || $name === 'remove_doc_rule') {
                $src = $keyOf((string) ($op['formKey'] ?? ''));
                $dst = $keyOf((string) ($op['to'] ?? ''));
                $forms = array_values(array_filter([$src, $dst]));
                if ($forms === []) {
                    continue;
                }
                $out[] = ['kind' => $name === 'set_doc_rule' ? 'rule' : 'rule_remove', 'forms' => $forms,
                    'names' => array_values(array_filter([$formName($src), $formName($dst), (string) ($op['to'] ?? '')]))];
            } elseif ($name === 'add_form' && trim((string) ($op['name'] ?? '')) !== '') {
                $out[] = ['kind' => 'form_add', 'subjects' => [trim((string) $op['name'])], 'names' => [trim((string) $op['name'])]];
            } elseif ($name === 'remove_column' && $before->isFormColumn((string) ($op['key'] ?? ''))) {
                $n = $formName((string) $op['key']);
                $out[] = ['kind' => 'form_remove', 'subjects' => [$n], 'names' => [$n]];
            } elseif ($name === 'set_formula' && trim((string) ($op['formula'] ?? '')) !== '' && $before->isFormColumn((string) ($op['formKey'] ?? ''))) {
                $labels = self::opFieldLabels([$op], (string) $op['formKey'], $before, true);
                if ($labels !== []) {
                    $out[] = ['kind' => 'field_formula', 'target' => (string) $op['formKey'], 'target_name' => $formName((string) $op['formKey']), 'subjects' => [$labels[0]], 'names' => [$labels[0]]];
                }
            }
        }

        return $out;
    }

    /** @return list<array<string, mixed>> */
    private static function fromItem(string $title, string $text, array $ops, Blueprint $before): array
    {
        $base = ['item' => $title];

        if (preg_match(self::RULE, $text) === 1 && (preg_match('/(草稿|一张|一份|单据)/u', $text) === 1 || self::formsIn($text, $before) !== [])
            && (preg_match(self::NOT_RULE, $text) !== 1 || preg_match('/(草稿|一张|一份)/u', $text) === 1)) {
            // 复测 F13（HK13 阻塞③）：带上卡上的原文——核对「怎么生成」以卡上写的为准
            return [$base + ['kind' => preg_match(self::REMOVE, $text) === 1 || preg_match('/不(要|再)自动/u', $text) === 1 ? 'rule_remove' : 'rule', 'forms' => array_keys(self::formsIn($text, $before)), 'text' => mb_substr($text, 0, 200)]];
        }

        $flow = self::flowIn($text, $ops, $before);
        if ($flow !== null) {
            return self::reportPromises($base, $text, $flow, $before, $ops, $title);
        }

        // 复测 F11 自测（会话 80 #110）：同一张卡里有加图的改动，不等于每一条都是看板——「工单补一个服务顾问项」要按字段核
        if (preg_match(self::BOARD, $text) === 1 || (self::opsTouchBoards($ops) && preg_match('/图|指标|排行|趋势|统计|占比|卡片|组件/u', $text) === 1)) {
            $out = [$base + ['kind' => 'dashboard']];
            // 复测 F11：「今日收入指标卡挪到最前面」——挪动 / 排序类要核到具体那一块，不能看板有变化就打勾
            if (preg_match(self::MOVE_FIRST, $text) === 1 && ($w = self::movedWidget($text, $ops, $before)) !== null) {
                $out[] = $base + ['kind' => 'dashboard_first', 'subjects' => [$w]];
            }

            return $out;
        }

        $forms = self::formsIn($text, $before);
        if ($forms === []) {
            $forms = self::opForms($ops, $before);
        }

        // 审批里那一步要填 / 必填（set_node_fields）也算审批的改动，不按表单字段的必填核
        // 复测 F11：「压缩为『区域经理确认 → 复查人验收』」没写「审批」两个字，但这次的改动就是改审批、话里点了人——也按审批核
        $approvalOps = array_filter($ops, static fn ($op): bool => is_array($op) && in_array($op['op'] ?? '', ['set_pattern', 'insert_node', 'update_node_approver', 'add_condition_branch', 'set_branch_condition', 'remove_node', 'set_flow'], true));
        if ((preg_match(self::APPROVAL, $text) === 1 && (preg_match('/(字段|这一项|这一栏|一项|一栏)/u', $text) !== 1 || preg_match('/(那一步|这一步|节点|审批时)/u', $text) === 1))
            || ($approvalOps !== [] && \App\Domain\Generation\Followthrough\ApprovalWish::wishes($text) !== [] && preg_match('/(字段|一项|一栏)/u', $text) !== 1)) {
            // 复测 F11 · 阻塞②：角色按通用职务后缀认（「改由排班主管批」「门店店长审批」），金额档位一起核
            $wishes = \App\Domain\Generation\Followthrough\ApprovalWish::wishes($text);
            // 复测 F19（自检会话 104）：一句里分了两档（「超过一万…财务主管…经理，一万以内还是客服主管一个人批」），
            // 每一档的人按自己那一档核——以前所有人都挂在第一个档位上，「客服主管」被当成超过一万也要审
            $tiered = array_values(array_filter($wishes, static fn (array $w): bool => ($w['number'] ?? null) !== null && ($w['tier_unsure'] ?? false) !== true));
            $tierKeys = array_values(array_unique(array_map(static fn (array $w): string => (string) $w['op'].'|'.(string) $w['number'], $tiered)));
            if (count($tierKeys) > 1) {
                $out = [];
                foreach ($tierKeys as $k) {
                    $roles = [];
                    $tier = null;
                    foreach ($tiered as $w) {
                        if ((string) $w['op'].'|'.(string) $w['number'] === $k) {
                            array_push($roles, ...$w['roles']);
                            $tier ??= ['op' => $w['op'], 'number' => $w['number'], 'unit' => $w['unit'], 'subject' => $w['subject']];
                        }
                    }
                    $out[] = $base + ['kind' => 'approval', 'forms' => array_keys($forms), 'subjects' => array_values(array_unique($roles)), 'tier' => $tier, 'text' => mb_substr($text, 0, 200)];
                }

                return $out;
            }
            $roles = [];
            $tier = null;
            foreach ($wishes as $w) {
                array_push($roles, ...$w['roles']);
                $tier ??= ($w['number'] ?? null) !== null ? ['op' => $w['op'], 'number' => $w['number'], 'unit' => $w['unit'], 'subject' => $w['subject']] : null;
            }

            return [$base + ['kind' => 'approval', 'forms' => array_keys($forms), 'subjects' => array_values(array_unique($roles)), 'tier' => $tier, 'text' => mb_substr($text, 0, 200)]];
        }

        // 新建 / 删掉整张单据
        $out = [];
        foreach (self::quoted($text) as $q) {
            // 复测 F11（会话 76 #108「接车环检单加「机油不足的拍照」」被当成建新表）：要有证据才算「新建一张单据」——
            // 同一批操作里真有 add_form 叫这个名字；或话里明说「新建 / 加一张」、名字本身像单据（…单 / 表 / 记录 / 通知），
            // 而且「加」前面不是一张已有的单据（「X单加「Y」」是给 X 单加一项）
            $byOps = self::opAddsForm($ops, $q);
            $saysNew = preg_match('/(新建|新增一张|新加一张|建一张|加一张|另建|新做一张|新开一张)[「“"]?'.preg_quote($q, '/').'/u', $text) === 1
                || (preg_match('/(新建|新增|新加|建)(一张|一个|个|张)?[「“"]?'.preg_quote($q, '/').'/u', $text) === 1 && preg_match(self::FORM_TAIL, $q) === 1);
            $intoForm = self::addsIntoForm($text, $q, $before);
            if (! self::isFormName($q, $before) && ($byOps || ($saysNew && ! $intoForm))) {
                $out[] = $base + ['kind' => 'form_add', 'subjects' => [$q]];
            }
            if (self::isFormName($q, $before) && preg_match('/(删掉|删除|去掉|不要了|拿掉)[^，。；]{0,4}[「“"]?'.preg_quote($q, '/').'|[「“"]?'.preg_quote($q, '/').'[」”"]?[^，。；]{0,4}(删掉|删除|去掉|不要了|拿掉)/u', $text) === 1
                && preg_match('/(字段|一项|一栏|一列|里的|上的)/u', $text) !== 1) {
                $out[] = $base + ['kind' => 'form_remove', 'subjects' => [$q]];
            }
        }
        if ($out !== []) {
            return $out;
        }

        if (count($forms) !== 1) {
            // 一条里说到好几张表单、或者一张都认不出：不知道该去哪张核，不核（记成认不准）
            return $forms === [] ? [] : [$base + ['kind' => 'unchecked', 'why' => '一条里涉及多张单据']];
        }

        $formKey = (string) array_key_first($forms);
        $formName = (string) $forms[$formKey];
        $baseLabels = self::labels($before->fields($formKey));

        foreach (self::clauses($text) as $clause) {
            $clean = str_replace($formName, ' ', $clause);

            if (preg_match('/[「“"]?([^「」“”"，。；\s]{1,20}?)[」”"]?\s*(?:改名为|改名成|改名叫|改叫|重命名为|名字改成|改成叫|更名为|改称)\s*[「“"]?([^「」“”"，。；\s]{1,20})[」”"]?/u', $clean, $m) === 1) {
                $out[] = $base + ['kind' => 'field_rename', 'target' => $formKey, 'target_name' => $formName, 'subjects' => [self::stripPunct($m[1])], 'values' => [self::stripPunct($m[2])]];

                continue;
            }

            $existing = self::mentioned($clean, $baseLabels);
            $quoted = array_values(array_filter(self::quoted($clean), static fn (string $q): bool => ! self::isFormName($q, $before)));

            // 复测 F12（HK12 阻塞①）：「有差异项数改成自动计算」——核到公式依赖链的底（引用的项有没有值来源）
            if ($existing !== [] && preg_match(self::AUTO_CALC, $clean, $am, PREG_OFFSET_CAPTURE) === 1
                && ($target = self::labelBefore($clean, $existing, (int) $am[0][1])) !== null) {
                $out[] = $base + ['kind' => 'field_formula', 'target' => $formKey, 'target_name' => $formName, 'subjects' => [$target]];

                continue;
            }

            if (preg_match('/(选填|非必填|不必填|不用必填|不强制)/u', $clean) === 1 && $existing !== []) {
                $out[] = $base + ['kind' => 'field_optional', 'target' => $formKey, 'target_name' => $formName, 'subjects' => $existing];
            } elseif (preg_match('/必填/u', $clean) === 1 && ($existing !== [] || $quoted !== [])) {
                $out[] = $base + ['kind' => 'field_required', 'target' => $formKey, 'target_name' => $formName, 'subjects' => $existing !== [] ? $existing : $quoted];
            } elseif (preg_match(self::ADD, $clean) === 1 && $quoted !== [] && preg_match(self::BESIDE, $clean) !== 1 && ($optionValues = self::optionAdds($clean, $quoted, $existing, $baseLabels, $before->fields($formKey), $ops, $formKey)) !== null) {
                // 复测 F11（会话 78 #106「在职状态加「培训中」」被当成加一个叫「培训中」的字段）：
                // 加的是已有下拉 / 单选的一个选项（话里点了那个选择项、或说了「选项」、或操作里就是给它加选项），不是加字段
                $out[] = $base + ['kind' => 'field_options', 'target' => $formKey, 'target_name' => $formName] + $optionValues;
            } elseif (preg_match(self::REMOVE, $clean) === 1 && $existing !== []) {
                $out[] = $base + ['kind' => 'field_remove', 'target' => $formKey, 'target_name' => $formName, 'subjects' => $existing];
            } elseif (preg_match('/(改成|改为|做成|换成|变成)(下拉|单选|多选|复选|选人|人员|选部门|部门|日期|数字|图片|附件|文本|多行|关联|签名)/u', $clean) === 1 && $existing !== []) {
                $out[] = $base + ['kind' => 'field_type', 'target' => $formKey, 'target_name' => $formName, 'subjects' => $existing];
            } elseif (preg_match(self::ADD, $clean) === 1) {
                $new = array_values(array_filter($quoted, static fn (string $q): bool => ! self::hasLabel($baseLabels, $q)));
                if ($new === []) {
                    $new = array_values(array_filter(self::opLabels($ops, $formKey), static fn (string $l): bool => mb_strpos($clause, $l) !== false || mb_strpos($clause, self::norm($l)) !== false));
                }
                if ($new !== []) {
                    $out[] = $base + ['kind' => 'field_add', 'target' => $formKey, 'target_name' => $formName, 'subjects' => $new];
                }
            }
        }

        return $out;
    }

    /** @return list<array<string, mixed>> */
    private static function reportPromises(array $base, string $text, array $flow, Blueprint $before, array $ops = [], string $title = ''): array
    {
        $out = [];
        // 复测 F15（HK15 · S-A2，同 HK11 F10① 一类）：承诺的种类以卡上的结构化操作为准。
        // 卡 #123「统计表增加实际结算费用平均值」的说明写「每个分组下多算一个数」，「分组」二字让它又成了一条「按实际结算费用分组」，
        // 而操作里实际结算费用是算平均的那一列（measure）——结果做到了却判没做到。
        $structure = self::reportOpStructure($ops, $flow, $before);
        $name = (string) ($flow['name'] ?? '');
        $formKey = (string) ($flow['__columnKey'] ?? '');
        $formName = (string) ($flow['form_name'] ?? '');
        $fields = array_values(array_filter($before->fields($formKey), static fn (array $f): bool => ($f['parentId'] ?? null) === null));
        $labels = self::labels($fields);
        $allowNew = preg_match(self::NEW_REPORT, $text) === 1;
        $target = ['target' => (string) ($flow['pattern_code'] ?? ''), 'target_name' => $name, 'form' => $formKey, 'allow_new' => $allowNew];

        if (preg_match('/(删掉|删除|去掉|不要了|拿掉)(这张|这个)?(报表|统计|预警)?/u', $text) === 1 && preg_match('/(一列|这列|这一项|列|筛选|条件)/u', $text) !== 1) {
            return [$base + $target + ['kind' => 'report_remove']];
        }

        foreach (self::clauses($text) as $clause) {
            $clean = str_replace(array_filter([$name, $formName]), ' ', $clause);

            if (preg_match('/(\d{1,4})\s*天(以内|之内|内|前|到期)/u', $clean, $m) === 1 && preg_match('/(预警|到期|提前|范围|天内)/u', $clause) === 1) {
                $out[] = $base + $target + ['kind' => 'report_window', 'number' => (int) $m[1]];
            }

            if (preg_match(self::FILTER, $clean) === 1 || preg_match('/(为|是)[「“"][^」”"]+[」”"](或|和|、)/u', $clean) === 1) {
                [$field, $values, $all] = self::optionValues($clean, $fields);
                $negative = preg_match(self::NEGATIVE, $clean) === 1 && preg_match('/(只看|只算|只留|只要|只统计|只显示|只列)/u', $clean) !== 1;
                // 复测 F15（HK15 · S-A2）：只在说明文字里提到、标题没说筛选、操作里也没按这一项筛的，不单独成一条筛选承诺
                if ($structure !== null && $title !== '' && mb_strpos($title, $clause) === false && preg_match(self::FILTER, $title) !== 1
                    && (string) $field !== '' && ! self::inList((string) $field, $structure['filters'])) {
                    continue;
                }
                if ($values !== []) {
                    // 「只看 A 或 B」：同一项的其他选项都要被挡掉
                    $others = $negative ? [] : array_values(array_diff($all, $values));
                    $out[] = $base + $target + ['kind' => 'report_filter', 'subjects' => [$field], 'values' => $negative ? [] : $values, 'negatives' => $negative ? $values : [], 'others' => $others];
                } elseif (($named = self::mentioned($clean, $labels)) !== [] && ! $negative && preg_match('/(只看|只算|只留|只要|只统计|筛选)/u', $clean) === 1) {
                    $out[] = $base + $target + ['kind' => 'report_filter', 'subjects' => $named, 'values' => [], 'negatives' => []];
                }

                continue;
            }

            if (ReportOps::wantsSummary($clean) && ($named = self::mentioned($clean, $labels)) !== []) {
                // 复测 F22（HK22 · S3）：「加「拟退货金额合计」」「多算一列拟退货金额的合计」——这一项是被算的那一列（输出列），
                // 不是分组；卡标题里这样说也一样（以前操作只带一句话、没有维度 / 指标结构时，被当成「按拟退货金额分组」去核 → 假失败）
                $measured = self::measured($clean, $named);
                if ($measured !== []) {
                    $out[] = $base + $target + ['kind' => 'report_columns', 'subjects' => $measured];
                    $named = array_values(array_diff($named, $measured));
                    if ($named === []) {
                        continue;
                    }
                }
                // 这句话是卡的标题（或直接改模式里客户的原话）才算客户 / 卡明说的分组；只在说明文字里出现的词不能单独生成承诺
                $fromTitle = $title !== '' && (mb_strpos($title, $clause) !== false || ReportOps::wantsSummary($title));
                if ($structure !== null) {
                    $group = array_values(array_filter($named, static fn (string $s): bool => self::inList($s, $structure['dims'])));
                    $measure = array_values(array_filter($named, static fn (string $s): bool => ! in_array($s, $group, true) && self::inList($s, $structure['measures'])));
                    $rest = array_values(array_diff($named, $group, $measure));
                    if ($group !== []) {
                        $out[] = $base + $target + ['kind' => 'report_group', 'subjects' => $group, 'allow_new' => true];
                    }
                    if ($measure !== []) {
                        // 操作里它是被算的那一列（平均 / 合计…），核输出列，不核分组
                        $out[] = $base + $target + ['kind' => 'report_columns', 'subjects' => $measure];
                    }
                    // 复测 F22（HK22 · S3）：操作里没有维度结构时，标题里只是提到的项不算「按它分组」——得明说「按 X / X 分组」
                    $rest = array_values(array_filter($rest, static fn (string $r): bool => $structure['dims'] !== [] || $structure['measures'] !== []
                        || preg_match('/按\s*[「『“"]?'.preg_quote($r, '/').'|'.preg_quote($r, '/').'[」』”"]?\s*(?:分组|分类|维度|来分|分开)/u', $clause) === 1));
                    if ($rest !== [] && $fromTitle && mb_strpos($title, $clause) !== false) {
                        $out[] = $base + $target + ['kind' => 'report_group', 'subjects' => $rest, 'allow_new' => true];
                    }
                } elseif ($fromTitle) {
                    $out[] = $base + $target + ['kind' => 'report_group', 'subjects' => $named, 'allow_new' => true];
                }

                continue;
            }

            if (preg_match(self::COLUMN, $clean) === 1 || preg_match(self::ADD, $clean) === 1) {
                $named = self::mentioned($clean, $labels);
                if ($named !== []) {
                    $out[] = $base + $target + ['kind' => 'report_columns', 'subjects' => $named];
                }
            }
        }

        if ($out === [] && $allowNew) {
            $out[] = $base + $target + ['kind' => 'report_new'];
        }

        return $out;
    }

    /**
     * 复测 F22（HK22 · S3）：小句里被「合计 / 求和 / 平均…」算的那几项（「拟退货金额合计」「拟退货金额的合计」「合计拟退货金额」）。
     *
     * @param  list<string>  $named
     * @return list<string>
     */
    private static function measured(string $clause, array $named): array
    {
        $agg = '合计|总计|总额|汇总|求和|之和|总和|平均值|平均|均值|总数|小计|累计|最大值|最小值';
        $out = [];
        foreach ($named as $n) {
            $q = preg_quote((string) $n, '/');
            if (preg_match('/'.$q.'[」』”"]?\s*(?:的)?\s*(?:'.$agg.')|(?:'.$agg.')\s*(?:的)?\s*[「『“"]?'.$q.'/u', $clause) === 1) {
                $out[] = (string) $n;
            }
        }

        return $out;
    }

    // ---------- 2. 核对 ----------

    /**
     * @param  list<array<string, mixed>>  $promises
     * @return list<array<string, mixed>> 每条多 status（ok / unmet / unchecked）和 why
     */
    public static function verify(array $promises, Blueprint $before, Blueprint $after, array $context = []): array
    {
        $out = [];
        // 复测 F11：出卡试改时，同一批新建的单据还没有填写项（字段等流水线接着生成），生成规则、审批也可能还挂不上——
        // 涉及这些单据的承诺，出卡时一律「认不准」，同意后再按最终蓝本核
        $newForms = array_values(array_filter(array_map('strval', (array) ($context['new_forms'] ?? []))));
        $card = ($context['stage'] ?? '') === 'card';

        foreach ($promises as $p) {
            if (! is_array($p) || ! isset($p['kind'])) {
                continue;
            }
            try {
                [$status, $why] = self::check($p, $before, $after);
                // 复测 F11（会话 77 #109）：生成规则不只看「加没加」，还看能不能用：客户原话要「提交后自动生成」做成了手点；
                // 条件用到的项没有值来源（不合格项数不会算、也不必填），规则永远不触发——这两种都是确定没做到
                if ($status === 'ok' && $p['kind'] === 'rule') {
                    [$status, $why] = self::ruleUsable($p, $before, $after, (string) ($context['said'] ?? ''));
                }
            } catch (\Throwable) {
                [$status, $why] = ['unchecked', '核对时出错'];
            }
            if ($status === 'unmet' && $card && self::touchesNew($p, $newForms)) {
                [$status, $why] = ['unchecked', '出卡试改时「'.implode('」「', $newForms).'」还没建好，同意后再核：'.$why];
            }
            $out[] = $p + ['status' => $status, 'why' => $why];
        }

        return $out;
    }

    /** 这条承诺沾不沾这一批新建的单据（条目里点到它的名字、或是生成规则 / 审批这类要挂在单据上的） */
    private static function touchesNew(array $p, array $newForms): bool
    {
        if ($newForms === []) {
            return false;
        }
        if (in_array($p['kind'], ['rule', 'rule_remove', 'approval', 'form_add'], true)) {
            return true;
        }
        $hay = (string) ($p['item'] ?? '').' '.(string) ($p['target_name'] ?? '').' '.implode(' ', array_map('strval', (array) ($p['subjects'] ?? [])));
        foreach ($newForms as $n) {
            if (mb_strlen($n) >= 2 && str_contains($hay, $n)) {
                return true;
            }
        }

        return false;
    }

    /** 这批操作里新建的单据名 @return list<string> */
    public static function newForms(array $ops): array
    {
        $out = [];
        foreach ($ops as $op) {
            if (is_array($op) && ($op['op'] ?? '') === 'add_form' && trim((string) ($op['name'] ?? '')) !== '') {
                $out[] = trim((string) $op['name']);
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * 同意后：核对 + 给回复用的「没做到」行。
     *
     * @return array{checked: list<array<string, mixed>>, unmet: list<string>}
     */
    public static function run(array $promises, Blueprint $before, Blueprint $after): array
    {
        $checked = self::verify($promises, $before, $after);
        $unmet = [];
        $byItem = [];

        foreach ($checked as $c) {
            if ($c['status'] === 'unmet') {
                $byItem[(string) $c['item']][] = (string) $c['why'];
            }
        }
        foreach ($byItem as $item => $whys) {
            $unmet[] = '方案里答应的「'.$item.'」没做到：'.implode('；', array_values(array_unique($whys))).'。';
        }

        return ['checked' => $checked, 'unmet' => $unmet];
    }

    /** @return array{0: string, 1: string} */
    private static function check(array $p, Blueprint $before, Blueprint $after): array
    {
        $kind = (string) $p['kind'];

        if ($kind === 'unchecked') {
            return ['unchecked', (string) ($p['why'] ?? '')];
        }

        if (str_starts_with($kind, 'report_')) {
            return self::checkReport($p, $before, $after);
        }

        if ($kind === 'rule' || $kind === 'rule_remove') {
            $b = self::rulesOf($before, $p['forms'] ?? []);
            $a = self::rulesOf($after, $p['forms'] ?? []);
            if ($kind === 'rule_remove') {
                return count($a) < count($b) ? ['ok', ''] : ['unmet', '自动生成规则还在，没有去掉'];
            }

            if (json_encode($a) === json_encode($b) || $a === []) {
                return ['unmet', '没有加上或改动对应的自动生成规则'];
            }

            // 复测 F13 · 核对层加固（✓ 要锚定）：话里认不出是哪张单据的规则，别处的规则变了不能算这条做到了
            return ($p['forms'] ?? []) === [] ? ['unchecked', '认不出是哪张单据的自动生成规则'] : ['ok', ''];
        }

        if ($kind === 'approval') {
            $forms = (array) ($p['forms'] ?? []);
            $roles = array_values(array_filter(array_map('strval', (array) ($p['subjects'] ?? []))));
            $tier = is_array($p['tier'] ?? null) ? $p['tier'] : null;
            $wish = ['roles' => $roles, 'op' => $tier['op'] ?? null, 'number' => $tier['number'] ?? null, 'unit' => (string) ($tier['unit'] ?? ''), 'subject' => (string) ($tier['subject'] ?? ''), 'said' => (string) ($p['text'] ?? $p['item'] ?? '')];
            $b = self::approvalOf($before, $forms);
            $a = self::approvalOf($after, $forms);
            if ($roles === [] && $tier === null) {
                // 没点人、没点档位：只能看审批变没变；没变就是没改（这是确定的）
                return $a !== $b ? ['ok', ''] : ['unmet', '审批流程没有任何变化'];
            }
            // 复测 F11：点了人 / 档位的，按 ApprovalWish 核（节点名、按人员项审批的那一项、分支条件），认不准的不判没做到
            // 复测 F12（HK12）：修改时连审批人配置一起核（节点叫「财务主管审批」、实际是第 2 级上级审，照实说）
            $c = \App\Domain\Generation\Followthrough\ApprovalWish::check($after, $wish, $forms, true, true);
            if ($a === $b) {
                // 审批一点没动：本来就满足的算做到了，否则就是没改（确定）
                // 复测 F13 · 核对层加固：本来就认不准满不满足的（unsure），审批没动也只能认不准，不判没做到
                return match (\App\Domain\Generation\Followthrough\ApprovalWish::check($before, $wish, $forms)['status']) {
                    'ok' => ['ok', ''],
                    'unmet' => ['unmet', '审批流程没有任何变化'],
                    default => ['unchecked', '审批流程没有变化，原来的是否满足认不准'],
                };
            }

            return match ($c['status']) {
                'ok' => ['ok', ''],
                'unmet' => ['unmet', $c['why']],
                default => ['unchecked', $c['why']],
            };
        }

        if ($kind === 'dashboard_first') {
            $title = (string) (($p['subjects'] ?? [])[0] ?? '');
            foreach ($after->dashboards() as $board) {
                $widgets = array_values(array_filter((array) ($board['widgets'] ?? []), static fn ($w): bool => is_array($w) && ($w['kind'] ?? '') !== 'text'));
                foreach ($widgets as $i => $w) {
                    if (self::sameName((string) ($w['title'] ?? ''), $title)) {
                        return $i === 0 ? ['ok', ''] : ['unmet', '「'.$title.'」没有挪到最前面（最前面的是「'.($widgets[0]['title'] ?? '').'」）'];
                    }
                }
            }

            return ['unchecked', '看板上没认出「'.$title.'」'];
        }

        if ($kind === 'dashboard') {
            $b = json_encode([$before->dashboards(), $before->aggregatePages(), $before->get('custom_pages_ref')], JSON_UNESCAPED_UNICODE);
            $a = json_encode([$after->dashboards(), $after->aggregatePages(), $after->get('custom_pages_ref')], JSON_UNESCAPED_UNICODE);

            if ($a === $b) {
                return ['unmet', '看板没有任何变化'];
            }

            // 复测 F13 · 核对层加固（✓ 要锚定）：话里用引号点了是哪一块，改动的组件里要有这一块；没有就认不准
            $quoted = self::quoted((string) ($p['text'] ?? $p['item'] ?? ''));
            if ($quoted !== []) {
                $old = [];
                foreach ($before->dashboards() as $board) {
                    foreach ((array) ($board['widgets'] ?? []) as $w) {
                        $old[] = json_encode($w, JSON_UNESCAPED_UNICODE);
                    }
                }
                $hit = false;
                foreach ($after->dashboards() as $board) {
                    foreach ((array) ($board['widgets'] ?? []) as $w) {
                        if (! is_array($w) || in_array(json_encode($w, JSON_UNESCAPED_UNICODE), $old, true)) {
                            continue;
                        }
                        foreach ($quoted as $q) {
                            $hit = $hit || self::sameName((string) ($w['title'] ?? ''), $q) || str_contains(self::norm((string) ($w['title'] ?? '')), self::norm($q));
                        }
                    }
                }
                if (! $hit && json_encode($before->dashboards()) !== json_encode($after->dashboards())) {
                    return ['unchecked', '看板改了，但改动的组件里没认出「'.implode('」「', $quoted).'」'];
                }
            }

            // 复测 F11（会话 77 #105）：指标口径。说的是「XX率」（完成率 / 合格率…），新加的那张图数的却是条数 / 合计——名字是率、算的不是率
            return self::rateKept((string) ($p['text'] ?? $p['item'] ?? ''), $before, $after);
        }

        if ($kind === 'form_add') {
            foreach ((array) $p['subjects'] as $s) {
                if (! self::hasForm($after, (string) $s)) {
                    // 复测 F11 · 原则①：名字对不上、但这次确实新建了单据的，认不准；一张新单据都没有才是确定没做到
                    $beforeKeys = array_map(static fn (array $c): string => (string) ($c['key'] ?? ''), $before->formColumns());
                    $fresh = array_values(array_filter($after->formColumns(), static fn (array $c): bool => ! in_array((string) ($c['key'] ?? ''), $beforeKeys, true)));

                    return $fresh !== [] || self::appearsNew($before, $after, (string) $s)
                        ? ['unchecked', '没找到叫「'.$s.'」的单据，但这次新建了「'.implode('」「', array_map(static fn (array $c): string => (string) ($c['name'] ?? ''), $fresh)).'」']
                        : ['unmet', '没有建出「'.$s.'」这张单据'];
                }
            }

            return ['ok', ''];
        }

        if ($kind === 'form_remove') {
            foreach ((array) $p['subjects'] as $s) {
                if (self::isFormName((string) $s, $after)) {
                    return ['unmet', '「'.$s.'」这张单据还在'];
                }
            }

            return ['ok', ''];
        }

        $formKey = (string) ($p['target'] ?? '');
        $formName = (string) ($p['target_name'] ?? $formKey);
        if ($after->findColumn($formKey) === null) {
            return ['unmet', '「'.$formName.'」这张单据不在了'];
        }
        $fields = $after->fields($formKey);
        $beforeFields = $before->fields($formKey);
        $oldIds = array_flip(array_map(static fn (array $f): string => (string) ($f['id'] ?? $f['code'] ?? ''), $beforeFields));
        $grew = array_values(array_filter($fields, static fn (array $f): bool => ! isset($oldIds[(string) ($f['id'] ?? $f['code'] ?? '')])));
        $missing = [];
        $unsure = [];

        // 复测 F11 · 原则①：只有在蓝本里确定找不到承诺的结果才判没做到。名字对不上、但这张表这次确实多了项 / 名字在别处出现了，一律「认不准」
        foreach ((array) ($p['subjects'] ?? []) as $s) {
            $s = (string) $s;
            $f = self::findField($fields, $s);
            // 复测 F13 · 核对层加固：名字只是部分对上（「温度」↔「冷链温度」）的那一项，拿它判 ✗ 依据不够，只能认不准
            $exact = $f !== null && self::norm((string) ($f['label'] ?? '')) === self::norm($s);
            if ($f !== null && ! $exact && $kind !== 'field_add' && $kind !== 'field_remove' && $kind !== 'field_rename') {
                [$st] = self::check(['subjects' => [(string) $f['label']]] + $p, $before, $after);
                if ($st !== 'ok') {
                    $unsure[] = '「'.$formName.'」上没找到正好叫「'.$s.'」的项（最像的是「'.$f['label'].'」）';
                }

                continue;
            }

            switch ($kind) {
                case 'field_add':
                    // ✓ 要锚定：名字只部分对上、而且那一项本来就有（不是这次加的），不能算加上了
                    if ($f !== null && ! $exact && isset($oldIds[(string) ($f['id'] ?? $f['code'] ?? '')]) && self::newLike($beforeFields, $fields, $s) === null) {
                        $unsure[] = '「'.$formName.'」上没找到新加的「'.$s.'」，只有原来就有的「'.$f['label'].'」';
                        break;
                    }
                    if ($f === null && self::newLike($beforeFields, $fields, $s) === null) {
                        if ($grew !== [] || self::appearsNew($before, $after, $s)) {
                            $unsure[] = '「'.$formName.'」上没找到叫「'.$s.'」的项，但这次加了「'.implode('」「', array_map(static fn (array $g): string => (string) ($g['label'] ?? ''), array_slice($grew, 0, 3))).'」';
                        } else {
                            $missing[] = '「'.$formName.'」上没有加出「'.$s.'」';
                        }
                    }
                    break;
                case 'field_formula':
                    if ($f === null) {
                        $unsure[] = '「'.$formName.'」上找不到「'.$s.'」';
                    } elseif (FormulaChain::formulaOf($f) === '') {
                        $missing[] = '「'.$formName.'」的「'.$s.'」还不是自动算的（没有公式）';
                    } elseif (preg_match('/^\s*COUNT\s*\(/iu', FormulaChain::formulaOf($f)) === 1
                        && preg_match('/^(.{2,8}?)(?:的)?(?:项数|条数|个数|行数|处数)$/u', (string) $f['label'], $qm) === 1
                        && in_array($qm[1], array_map([self::class, 'norm'], self::allOptions($fields)), true)) {
                        $missing[] = '「'.$s.'」= '.FormulaChain::formulaOf($f).'，数的是明细的全部行，不是「'.$qm[1].'」的行';
                    } else {
                        $leaves = FormulaChain::deadLeaves($after, $formKey, (string) ($f['id'] ?? ''), [], FormulaChain::fresh($before, $after, $formKey));
                        if ($leaves !== []) {
                            $missing[] = '「'.$s.'」= '.FormulaChain::formulaOf($f).'，但它引用的「'.implode('」「', $leaves).'」没有公式、也没人填，「'.$s.'」会一直是 0';
                        }
                    }
                    break;
                case 'field_remove':
                    if ($f !== null && self::norm((string) $f['label']) === self::norm($s)) {
                        $missing[] = '「'.$formName.'」上的「'.$s.'」还在';
                    }
                    break;
                case 'field_required':
                    if ($f === null) {
                        $unsure[] = '「'.$formName.'」上找不到「'.$s.'」';
                    } elseif (! self::required($f)) {
                        $missing[] = '「'.$formName.'」的「'.$s.'」还不是必填';
                    }
                    break;
                case 'field_optional':
                    if ($f !== null && self::required($f)) {
                        $missing[] = '「'.$formName.'」的「'.$s.'」还是必填';
                    }
                    break;
                case 'field_type':
                    $old = self::findField($beforeFields, $s);
                    if ($f === null) {
                        $unsure[] = '「'.$formName.'」上找不到「'.$s.'」';
                    } elseif ($old !== null && (string) ($old['type'] ?? '') === (string) ($f['type'] ?? '')) {
                        $missing[] = '「'.$formName.'」的「'.$s.'」类型没变';
                    }
                    break;
                case 'field_rename':
                    $new = (string) (($p['values'] ?? [])[0] ?? '');
                    if ($new !== '' && self::findField($fields, $new) === null) {
                        // 老名字还原样在：确定没改；老名字也没了：认不准（可能改成了别的说法）
                        if ($f !== null && self::norm((string) $f['label']) === self::norm($s)) {
                            $missing[] = '「'.$formName.'」上没有改名后的「'.$new.'」';
                        } else {
                            $unsure[] = '「'.$formName.'」上没找到「'.$new.'」';
                        }
                    }
                    break;
                case 'field_options':
                    if ($f === null) {
                        $unsure[] = '「'.$formName.'」上找不到「'.$s.'」';
                        break;
                    }
                    foreach ((array) ($p['values'] ?? []) as $v) {
                        if (! in_array(self::norm((string) $v), array_map([self::class, 'norm'], self::options($f)), true)) {
                            // 复测 F13（HK13 阻塞④）：判没做到之前先看这次新加的项里有没有同名的——有就是加成了一项（话里的「加」本来就是加项），
                            // 系统里别处多出了这个名字的，认不准
                            if (self::findField($grew, (string) $v) !== null) {
                                continue;
                            }
                            if (self::appearsNew($before, $after, (string) $v)) {
                                $unsure[] = '「'.$v.'」没加在「'.$s.'」的选项里，但这次系统里多了叫这个名字的东西';

                                continue;
                            }
                            if (in_array(self::norm((string) $v), array_map([self::class, 'norm'], self::allOptions($fields)), true)) {
                                $unsure[] = '「'.$v.'」加在了这张单据的别的选择项上';
                            } else {
                                $missing[] = '「'.$s.'」的选项里没有「'.$v.'」';
                            }
                        }
                    }
                    break;
            }
        }

        if ($kind === 'field_options' && ($p['subjects'] ?? []) === []) {
            $opts = array_map([self::class, 'norm'], self::allOptions($fields));
            foreach ((array) ($p['values'] ?? []) as $v) {
                if (! in_array(self::norm((string) $v), $opts, true)) {
                    // 没认出是哪一项：选项里没有、表上也没加出这个名字的项，才算确定没做到；这次新加出了同名的一项就是做到了
                    if (self::findField($grew, (string) $v) !== null) {
                        continue;
                    }
                    if (self::findField($fields, (string) $v) !== null || self::appearsNew($before, $after, (string) $v)) {
                        $unsure[] = '「'.$v.'」不在选项里，但系统里别处有这个名字';
                    } else {
                        $missing[] = '「'.$formName.'」的选项里没有「'.$v.'」';
                    }
                }
            }
        }

        if ($missing !== []) {
            return ['unmet', implode('，', $missing)];
        }

        return $unsure === [] ? ['ok', ''] : ['unchecked', implode('，', $unsure)];
    }

    /**
     * 这个名字在改完的蓝本里比改之前多出现了（单据名、任何一项的名字、任何一个选项）：
     * 说明东西大概落到了别处 / 换了个说法，不能说「确定没做到」。
     */
    /** 「X改成自动算」里的 X：自动算前面、离它最近的那一项 */
    private static function labelBefore(string $clause, array $labels, int $byteAt): ?string
    {
        $head = substr($clause, 0, $byteAt);
        $best = null;
        $bestEnd = -1;
        foreach ($labels as $l) {
            $pos = strrpos($head, (string) $l);
            if ($pos !== false && $pos + strlen((string) $l) > $bestEnd) {
                $best = (string) $l;
                $bestEnd = $pos + strlen((string) $l);
            }
        }

        return $best;
    }

    private static function appearsNew(Blueprint $before, Blueprint $after, string $name): bool
    {
        $n = self::norm($name);
        if (mb_strlen($n) < 2) {
            return false;
        }
        $count = static function (Blueprint $bp) use ($n): int {
            $hits = 0;
            foreach ($bp->formColumns() as $c) {
                $hits += str_contains(self::norm((string) ($c['name'] ?? '')), $n) ? 1 : 0;
                foreach ($bp->fields((string) ($c['key'] ?? '')) as $f) {
                    $hits += str_contains(self::norm((string) ($f['label'] ?? '')), $n) ? 1 : 0;
                    foreach (self::options($f) as $o) {
                        $hits += self::norm($o) === $n ? 1 : 0;
                    }
                }
            }

            return $hits;
        };

        return $count($after) > $count($before);
    }

    /** @return array{0: string, 1: string} */
    private static function checkReport(array $p, Blueprint $before, Blueprint $after): array
    {
        $kind = (string) $p['kind'];
        $code = (string) ($p['target'] ?? '');
        $name = (string) ($p['target_name'] ?? '');
        $own = null;
        foreach ($after->dataFlows() as $f) {
            if ((string) ($f['pattern_code'] ?? '') === $code) {
                $own = $f;
            }
        }

        if ($kind === 'report_remove') {
            return $own === null ? ['ok', ''] : ['unmet', '「'.$name.'」这张报表还在'];
        }

        $beforeCodes = array_map(static fn (array $f): string => (string) ($f['pattern_code'] ?? ''), $before->dataFlows());
        $fresh = array_values(array_filter($after->dataFlows(), static fn (array $f): bool => ! in_array((string) ($f['pattern_code'] ?? ''), $beforeCodes, true)));

        if ($kind === 'report_new') {
            return $fresh !== [] || ($own !== null && ! in_array($code, $beforeCodes, true)) ? ['ok', ''] : ['unmet', '没有新建报表'];
        }

        // 能算数的报表：原报表；方案明说了「另建一张」的，新建的那几张也算
        $candidates = $own === null ? [] : [$own];
        if (($p['allow_new'] ?? false) === true) {
            $candidates = array_merge($candidates, $fresh);
        }
        if ($candidates === []) {
            return ['unmet', '「'.$name.'」这张报表不在了'];
        }

        $where = ($p['allow_new'] ?? false) === true ? '「'.$name.'」（及新建的报表）' : '「'.$name.'」';
        $bestWhy = '';
        $allUnsure = true;

        foreach ($candidates as $flow) {
            $r = self::reportSatisfies($p, $flow);
            [$ok, $why] = $r;
            if ($ok) {
                return ['ok', ''];
            }
            $allUnsure = $allUnsure && ($r[2] ?? false) === true;
            $bestWhy = $bestWhy === '' ? $why : $bestWhy;
        }
        if ($allUnsure) {
            return ['unchecked', $where.$bestWhy];
        }

        // 原报表没改、改到了另建的那张上：照实说
        if ($own !== null && ($p['allow_new'] ?? false) !== true) {
            foreach ($fresh as $flow) {
                if (self::reportSatisfies($p, $flow)[0]) {
                    return ['unmet', $where.'本身没改，改到了另建的「'.($flow['name'] ?? '').'」上'];
                }
            }
        }

        return ['unmet', $where.$bestWhy];
    }

    /** @return array{0: bool, 1: string} */
    private static function reportSatisfies(array $p, array $flow): array
    {
        $kind = (string) $p['kind'];
        $data = is_array($flow['data'] ?? null) ? $flow['data'] : [];
        $columns = DataFlowBuilder::outputColumns($data);
        $conds = self::conditions($data);
        $groups = self::groupFields($data);

        if ($kind === 'report_columns') {
            $miss = array_values(array_filter((array) $p['subjects'], static fn (string $s): bool => ! self::inList($s, $columns)));

            return $miss === [] ? [true, ''] : [false, '的输出列里没有「'.implode('」「', $miss).'」'];
        }

        if ($kind === 'report_group') {
            $miss = array_values(array_filter((array) $p['subjects'], static fn (string $s): bool => ! self::inList($s, $groups)));

            return $miss === [] ? [true, ''] : [false, '没有按「'.implode('」「', $miss).'」分组'];
        }

        if ($kind === 'report_window') {
            $days = [];
            foreach ($conds as $c) {
                if (preg_match('/剩余|天数|距/u', $c['field']) === 1 && in_array($c['op'], ['<=', '<'], true)) {
                    if ((int) $c['value'] === (int) $p['number']) {
                        return [true, ''];
                    }
                    $days[] = (int) $c['value'];
                }
            }

            // 复测 F13 · 核对层加固：报表上确实写着别的天数才判 ✗；认不出窗口（按日期范围筛、没有天数条件）的认不准
            return $days === [] ? [false, '上认不出预警范围是几天', true] : [false, '的预警范围不是 '.(int) $p['number'].' 天'];
        }

        if ($kind === 'report_filter') {
            $field = (string) (($p['subjects'] ?? [])[0] ?? '');
            $mine = array_values(array_filter($conds, static fn (array $c): bool => $field === '' || self::sameName($c['field'], $field)));
            $values = array_map('strval', (array) ($p['values'] ?? []));
            $negatives = array_map('strval', (array) ($p['negatives'] ?? []));

            if ($mine === []) {
                return [false, '上没有按「'.($field !== '' ? $field : '这一项').'」筛选'];
            }
            if ($values === [] && $negatives === []) {
                return [true, ''];
            }
            foreach ($values as $v) {
                if (! self::admits($mine, $v)) {
                    return [false, '的筛选没有放进「'.$v.'」'];
                }
            }
            // 「只看可用或限用」：别的值都要被挡掉（原来就挡掉了的也算）
            foreach ((array) ($p['others'] ?? []) as $o) {
                if (! in_array($o, $values, true) && self::admits($mine, (string) $o)) {
                    return [false, '的筛选还会把「'.$o.'」算进去，不是只看「'.implode('」「', $values).'」'];
                }
            }
            foreach ($negatives as $v) {
                if (self::admits($mine, $v)) {
                    return [false, '的筛选还会把「'.$v.'」算进去'];
                }
            }

            return [true, ''];
        }

        return [true, ''];
    }

    // ---------- 报表读取 ----------

    /** @return list<array{field: string, op: string, value: string}> */
    private static function conditions(array $data): array
    {
        $out = [];
        foreach (is_array($data['nodes'] ?? null) ? $data['nodes'] : [] as $node) {
            if (($node['type'] ?? '') === 'aggregate') {
                break;
            }
            if (($node['type'] ?? '') === 'row_filter' && strtoupper((string) ($node['config']['row_filter_logic'] ?? 'AND')) === 'AND') {
                foreach ((array) ($node['config']['row_filter_conditions'] ?? []) as $c) {
                    $out[] = ['field' => (string) ($c['fieldName'] ?? $c['fieldCode'] ?? ''), 'op' => strtoupper(trim((string) ($c['operator'] ?? ''))), 'value' => (string) ($c['value'] ?? '')];
                }
            }
        }

        return $out;
    }

    /** @return list<string> */
    private static function groupFields(array $data): array
    {
        $out = [];
        foreach (is_array($data['nodes'] ?? null) ? $data['nodes'] : [] as $node) {
            if (($node['type'] ?? '') === 'aggregate') {
                foreach ((array) ($node['config']['groupFields'] ?? []) as $g) {
                    $out[] = (string) ($g['fieldName'] ?? '');
                }
            }
        }

        return $out;
    }

    /** 这一组「都要满足」的条件放不放这个值进来 */
    private static function admits(array $conds, string $v): bool
    {
        foreach ($conds as $c) {
            $list = array_map('trim', preg_split('/[,，、]/u', $c['value']) ?: []);
            $in = in_array($v, $list, true);
            $pass = match ($c['op']) {
                '=', '==' => $c['value'] === $v,
                'IN' => $in,
                '!=', '<>' => $c['value'] !== $v,
                'NOT IN' => ! $in,
                'LIKE' => mb_strpos($v, $c['value']) !== false,
                default => true,
            };
            if (! $pass) {
                return false;
            }
        }

        return true;
    }

    // ---------- 认名字 ----------

    /** 话里点到的已有报表：名字一字不差出现（最长的优先）；没写名字、方案里只有一条 set_report 改已有报表的，用它 */
    private static function flowIn(string $text, array $ops, Blueprint $before): ?array
    {
        $best = null;
        foreach ($before->dataFlows() as $f) {
            $n = (string) ($f['name'] ?? '');
            if (mb_strlen($n) >= 4 && mb_strpos($text, $n) !== false && ($best === null || mb_strlen($n) > mb_strlen((string) $best['name']))) {
                $best = $f;
            }
        }
        if ($best !== null) {
            return $best;
        }
        if (preg_match('/(报表|预警|统计|清单)/u', $text) !== 1) {
            return null;
        }
        $codes = [];
        foreach ($ops as $op) {
            if (is_array($op) && in_array($op['op'] ?? '', ['set_report', 'remove_data_flow', 'regenerate_data_flow'], true) && (string) ($op['flowCode'] ?? '') !== '') {
                $codes[(string) $op['flowCode']] = true;
            }
        }
        if (count($codes) !== 1) {
            return null;
        }
        foreach ($before->dataFlows() as $f) {
            if ((string) ($f['pattern_code'] ?? '') === (string) array_key_first($codes)) {
                return $f;
            }
        }

        return null;
    }

    /**
     * 复测 F15（HK15 · S-A2）：这次操作里改这张报表的 set_report——分组维度、被算的列（平均 / 合计 / 计数…）各是哪几项（按填写项名字）。
     * 没有改这张报表的结构化操作时返回 null。
     *
     * @return array{dims: list<string>, measures: list<string>, filters: list<string>}|null
     */
    private static function reportOpStructure(array $ops, array $flow, Blueprint $before): ?array
    {
        $code = (string) ($flow['pattern_code'] ?? '');
        $formKey = (string) ($flow['__columnKey'] ?? '');
        $names = [];
        foreach ($before->fields($formKey) as $f) {
            if (! is_array($f)) {
                continue;
            }
            foreach (['code', 'key', 'id', 'label'] as $k) {
                if ((string) ($f[$k] ?? '') !== '') {
                    $names[(string) $f[$k]] = (string) ($f['label'] ?? '');
                }
            }
        }
        foreach ($ops as $op) {
            if (! is_array($op) || ($op['op'] ?? '') !== 'add_field' || (string) ($op['formKey'] ?? '') !== $formKey || ! is_array($op['field'] ?? null)) {
                continue;
            }
            $names[(string) ($op['field']['key'] ?? '')] = (string) ($op['field']['label'] ?? '');
        }
        $label = static fn ($f): string => is_string($f) ? ($names[$f] ?? $f) : '';
        $found = false;
        $dims = [];
        $measures = [];
        $filters = [];
        foreach ($ops as $op) {
            if (! is_array($op) || ($op['op'] ?? '') !== 'set_report' || ($code !== '' && (string) ($op['flowCode'] ?? '') !== $code)) {
                continue;
            }
            $found = true;
            foreach ((array) ($op['dimensions'] ?? []) as $d) {
                $l = $label(is_array($d) ? ($d['field'] ?? null) : $d);
                if ($l !== '') {
                    $dims[] = $l;
                }
            }
            foreach ((array) ($op['measures'] ?? []) as $m) {
                $l = $label(is_array($m) ? ($m['field'] ?? null) : null);
                if ($l !== '') {
                    $measures[] = $l;
                }
            }
            foreach ((array) ($op['filters'] ?? []) as $f) {
                $l = $label(is_array($f) ? ($f['field'] ?? null) : null);
                if ($l !== '') {
                    $filters[] = $l;
                }
            }
        }

        return $found ? ['dims' => array_values(array_unique($dims)), 'measures' => array_values(array_unique($measures)), 'filters' => array_values(array_unique($filters))] : null;
    }

    /** @return array<string, string> formKey => 名字（话里一字不差出现的，长名字优先、不重复算短名字） */
    private static function formsIn(string $text, Blueprint $bp): array
    {
        $cols = $bp->formColumns();
        usort($cols, static fn (array $a, array $b): int => mb_strlen((string) ($b['name'] ?? '')) <=> mb_strlen((string) ($a['name'] ?? '')));
        $out = [];
        foreach ($cols as $c) {
            $n = (string) ($c['name'] ?? '');
            if (mb_strlen($n) >= 2 && mb_strpos($text, $n) !== false) {
                $out[(string) $c['key']] = $n;
                $text = str_replace($n, '　', $text);
            }
        }

        return $out;
    }

    /** @return array<string, string> */
    private static function opForms(array $ops, Blueprint $bp): array
    {
        $out = [];
        foreach ($ops as $op) {
            $key = is_array($op) ? (string) ($op['formKey'] ?? '') : '';
            if ($key !== '' && $bp->isFormColumn($key)) {
                $out[$key] = (string) ($bp->findColumn($key)['name'] ?? $key);
            }
        }

        return $out;
    }

    /** @return list<string> */
    private static function opLabels(array $ops, string $formKey): array
    {
        $out = [];
        foreach ($ops as $op) {
            if (! is_array($op) || (string) ($op['formKey'] ?? '') !== $formKey || ! in_array($op['op'] ?? '', ['add_field', 'add_subform', 'set_formula'], true)) {
                continue;
            }
            $l = (string) ($op['field']['label'] ?? $op['label'] ?? '');
            if ($l !== '' && ($op['op'] !== 'set_formula' || ! isset($op['fieldId']))) {
                $out[] = $l;
            }
        }

        return $out;
    }

    private static function opsTouchBoards(array $ops): bool
    {
        foreach ($ops as $op) {
            if (is_array($op) && in_array($op['op'] ?? '', ['add_widget', 'move_widget', 'update_widget', 'remove_widget'], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * 「X 挪到最前面」说的是哪一块：话里点到的组件名（引号里的、已有看板组件的标题、这一批新加组件的标题），
     * 认不出返回 null（不核，不冤枉）。
     */
    private static function movedWidget(string $text, array $ops, Blueprint $before): ?string
    {
        $titles = [];
        foreach ($before->dashboards() as $board) {
            foreach ((array) ($board['widgets'] ?? []) as $w) {
                if (is_array($w) && trim((string) ($w['title'] ?? '')) !== '') {
                    $titles[] = trim((string) $w['title']);
                }
            }
        }
        foreach ($ops as $op) {
            if (is_array($op) && ($op['op'] ?? '') === 'add_widget' && trim((string) ($op['widget']['title'] ?? '')) !== '') {
                $titles[] = trim((string) $op['widget']['title']);
            }
        }
        // 移动那句前面点到的名字：先看引号，再看出现过的组件标题（长的优先）
        $at = preg_match(self::MOVE_FIRST, $text, $m, PREG_OFFSET_CAPTURE) === 1 ? (int) $m[0][1] : strlen($text);
        $head = substr($text, 0, $at);
        $quoted = self::quoted($head);
        foreach (array_reverse($quoted) as $q) {
            foreach ($titles as $t) {
                if (self::sameName($t, $q)) {
                    return $t;
                }
            }
        }
        // 标题里没点名（「当天收入指标卡放到最前面」），说明里用引号点了（「加一张「今日服务费收入」指标卡并挪到最上方」）
        foreach (self::quoted($text) as $q) {
            foreach ($titles as $t) {
                if (self::sameName($t, $q)) {
                    return $t;
                }
            }
        }
        usort($titles, static fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));
        foreach ($titles as $t) {
            if (mb_strlen($t) >= 3 && str_contains($head, $t)) {
                return $t;
            }
        }
        // 「当天收入指标卡放到最前面」：话里说的和新加组件的标题对得上大半（字对重合）
        $best = null;
        $score = 0.0;
        $clause = (string) (preg_split('/[，,。；;]/u', $head) ?: [''])[count(preg_split('/[，,。；;]/u', $head) ?: ['']) - 1];
        foreach ($titles as $t) {
            $x = self::bigrams(self::norm($t));
            $y = self::bigrams(self::norm($clause));
            if ($x === [] || $y === []) {
                continue;
            }
            $c = count(array_intersect_key($x, $y)) / count($x);
            if ($c > $score) {
                [$best, $score] = [$t, $c];
            }
        }

        return $score >= 0.5 ? $best : null;
    }

    /** @return array<string, true> */
    private static function bigrams(string $s): array
    {
        $out = [];
        for ($i = 0; $i + 1 < mb_strlen($s); $i++) {
            $out[mb_substr($s, $i, 2)] = true;
        }

        return $out;
    }

    private static function opAddsForm(array $ops, string $name): bool
    {
        foreach ($ops as $op) {
            if (is_array($op) && ($op['op'] ?? '') === 'add_form' && self::sameName((string) ($op['name'] ?? ''), $name)) {
                return true;
            }
        }

        return false;
    }

    /** 「接车环检单加「机油不足的拍照」」：加的东西前面紧挨着一张已有的单据 —— 是往这张单据里加 */
    private static function addsIntoForm(string $text, string $q, Blueprint $before): bool
    {
        foreach ($before->formColumns() as $c) {
            $n = (string) ($c['name'] ?? '');
            if (mb_strlen($n) >= 2 && preg_match('/'.preg_quote($n, '/').'(里|上|中)?(再)?(加|新增|增加|添加|多加|补)(一个|一项|一栏|个)?[「“"]?'.preg_quote($q, '/').'/u', $text) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * 「X 加「Y」」是不是给已有的选择项 X 加选项 Y：
     *  - 话里点到的已有项里有下拉 / 单选 / 多选，Y 不是已有项的名字；或
     *  - 话里说了「选项 / 可选」；或
     *  - 同一批操作里就是给某一项的 options 加了 Y。
     *
     * @return array{subjects: list<string>, values: list<string>}|null
     */
    private static function optionAdds(string $clause, array $quoted, array $existing, array $labels, array $fields, array $ops, string $formKey): ?array
    {
        $values = array_values(array_filter($quoted, static fn (string $q): bool => ! in_array($q, $existing, true) && ! self::hasLabel($labels, $q)));
        if ($values === []) {
            return null;
        }
        $choice = array_values(array_filter($existing, static function (string $l) use ($fields): bool {
            $f = self::findField($fields, $l);

            return $f !== null && (self::options($f) !== [] || in_array((string) ($f['type'] ?? ''), ['select', 'radio', 'checkbox', 'multi_select', 'radio_group', 'checkbox_group'], true));
        }));
        $saysOption = preg_match('/选项|可选|下拉里|选择项/u', $clause) === 1;
        $byOps = false;
        foreach ($ops as $op) {
            if (! is_array($op) || (string) ($op['formKey'] ?? '') !== $formKey || ! in_array($op['op'] ?? '', ['update_field', 'add_field'], true)) {
                continue;
            }
            $opts = $op['set']['options'] ?? ($op['op'] === 'update_field' ? null : null);
            foreach (is_array($opts) ? $opts : [] as $o) {
                $v = is_array($o) ? (string) ($o['label'] ?? $o['value'] ?? '') : (string) $o;
                if (in_array(trim($v), $values, true)) {
                    $byOps = true;
                }
            }
        }
        if ($choice === [] && ! $saysOption && ! $byOps) {
            return null;
        }

        return ['subjects' => $choice, 'values' => $values];
    }

    private static function isFormName(string $name, Blueprint $bp): bool
    {
        foreach ($bp->formColumns() as $c) {
            if ((string) ($c['name'] ?? '') === $name) {
                return true;
            }
        }

        return false;
    }

    private static function hasForm(Blueprint $bp, string $name): bool
    {
        foreach ($bp->formColumns() as $c) {
            if (self::sameName((string) ($c['name'] ?? ''), $name)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    private static function quoted(string $text): array
    {
        preg_match_all('/[「『“"]([^」』”"]{1,30})[」』”"]/u', $text, $m);

        return array_values(array_unique(array_filter(array_map('trim', $m[1] ?? []))));
    }

    /** @return list<string> */
    private static function clauses(string $text): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/[，,。；;！!\n]+|(?:另外|同时|并且)/u', $text) ?: []), static fn (string $c): bool => $c !== ''));
    }

    /** @return list<string> 字段名（去掉括号里的单位） */
    private static function labels(array $fields): array
    {
        $out = [];
        foreach ($fields as $f) {
            if (is_array($f) && ! in_array((string) ($f['type'] ?? ''), ['divider', 'description'], true)) {
                $l = trim((string) ($f['label'] ?? ''));
                if ($l !== '') {
                    $out[] = $l;
                }
            }
        }

        return array_values(array_unique($out));
    }

    /** 话里点到的字段名（长的先认，认过的那段抹掉，「设备名称」里不再认出「名称」） @return list<string> */
    private static function mentioned(string $text, array $labels): array
    {
        $cands = [];
        foreach ($labels as $l) {
            foreach (array_unique([$l, ReportDraft::clean($l)]) as $v) {
                if (mb_strlen($v) >= 2) {
                    $cands[$v] = $l;
                }
            }
        }
        uksort($cands, static fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));
        $hits = [];
        foreach ($cands as $v => $l) {
            $at = mb_strpos($text, $v);
            if ($at !== false && ! isset($hits[$l])) {
                $hits[$l] = $at;
                $text = str_replace($v, str_repeat('　', mb_strlen($v)), $text);
            }
        }
        asort($hits);

        return array_keys($hits);
    }

    /**
     * 筛选里点到的选项值：属于这张表单哪一个下拉 / 单选的选项。
     *
     * @return array{0: string, 1: list<string>, 2: list<string>} 字段名、点到的值、这一项全部选项
     */
    private static function optionValues(string $text, array $fields): array
    {
        $quoted = self::quoted($text);
        $best = ['', [], []];
        foreach ($fields as $f) {
            $opts = self::options($f);
            if ($opts === []) {
                continue;
            }
            $hit = [];
            foreach ($opts as $o) {
                if (in_array($o, $quoted, true) || (mb_strlen($o) >= 2 && mb_strpos($text, $o) !== false)) {
                    $hit[] = $o;
                }
            }
            if (count($hit) > count($best[1])) {
                $best = [(string) ($f['label'] ?? ''), $hit, $opts];
            }
        }

        return $best;
    }

    /** @return list<string> */
    private static function options(array $f): array
    {
        $opts = $f['specialSettings']['options'] ?? $f['props']['options'] ?? $f['options'] ?? [];
        $out = [];
        foreach (is_array($opts) ? $opts : [] as $o) {
            $v = is_array($o) ? (string) ($o['label'] ?? $o['value'] ?? '') : (string) $o;
            if (trim($v) !== '') {
                $out[] = trim($v);
            }
        }

        return $out;
    }

    /** @return list<string> */
    private static function allOptions(array $fields): array
    {
        $out = [];
        foreach ($fields as $f) {
            array_push($out, ...self::options($f));
        }

        return $out;
    }

    private static function findField(array $fields, string $name): ?array
    {
        $n = self::norm($name);
        if ($n === '') {
            return null;
        }
        $loose = null;
        foreach ($fields as $f) {
            $l = self::norm((string) ($f['label'] ?? ''));
            if ($l === $n) {
                return $f;
            }
            if ($loose === null && mb_strlen($n) >= 2 && mb_strlen($l) >= 2 && (mb_strpos($l, $n) !== false || mb_strpos($n, $l) !== false)) {
                $loose = $f;
            }
        }

        return $loose;
    }

    /** 这张表这次新加的项里，和这个名字有两个字以上连着一样的那一项 */
    private static function newLike(array $before, array $after, string $name): ?array
    {
        $old = array_flip(array_map(static fn (array $f): string => (string) ($f['id'] ?? $f['code'] ?? ''), $before));
        $n = self::norm($name);
        foreach ($after as $f) {
            if (isset($old[(string) ($f['id'] ?? $f['code'] ?? '')])) {
                continue;
            }
            $l = self::norm((string) ($f['label'] ?? ''));
            for ($i = 0; $i + 2 <= mb_strlen($n); $i++) {
                if (mb_strpos($l, mb_substr($n, $i, 2)) !== false) {
                    return $f;
                }
            }
        }

        return null;
    }

    private static function hasLabel(array $labels, string $name): bool
    {
        foreach ($labels as $l) {
            if (self::norm($l) === self::norm($name)) {
                return true;
            }
        }

        return false;
    }

    private static function required(array $f): bool
    {
        return (bool) ($f['required'] ?? $f['props']['required'] ?? $f['rules']['required'] ?? false);
    }

    /** @return list<array> */
    /** @return array{0: string, 1: string} */
    private static function rateKept(string $text, Blueprint $before, Blueprint $after): array
    {
        if (preg_match_all('/([\x{4e00}-\x{9fa5}]{1,4}率)/u', $text, $m) < 1) {
            return ['ok', ''];
        }
        $rates = array_values(array_unique(array_filter($m[1], static fn (string $r): bool => preg_match('/(效率|频率|汇率|税率|利率|概率|功率)$/u', $r) !== 1)));
        if ($rates === []) {
            return ['ok', ''];
        }
        $old = [];
        foreach ($before->dashboards() as $board) {
            foreach ((array) ($board['widgets'] ?? []) as $w) {
                $old[] = json_encode($w);
            }
        }
        $bad = [];
        foreach ($after->dashboards() as $board) {
            foreach ((array) ($board['widgets'] ?? []) as $w) {
                if (! is_array($w) || in_array(json_encode($w), $old, true)) {
                    continue;
                }
                $title = (string) ($w['title'] ?? '');
                $rate = null;
                foreach ($rates as $r) {
                    $rate = str_contains($title, mb_substr($r, -2)) ? $r : $rate;
                }
                if ($rate === null) {
                    continue;
                }
                $metric = is_array($w['metric'] ?? null) ? $w['metric'] : [];
                $agg = strtolower((string) ($metric['aggregation'] ?? ''));
                $label = (string) ($metric['label'] ?? '');
                // 率：对 0/1 标记（是否已完成）求平均，或者那一项本身就是率 / 百分比
                $isRate = preg_match('/率|百分比|占比|%/u', $label) === 1 || (in_array($agg, ['avg', 'average'], true) && preg_match('/^是否|标记/u', $label) === 1) || ($w['kind'] ?? '') === 'progress';
                if (! $isRate && in_array($agg, ['count', 'sum', 'count_distinct', 'distinct'], true)) {
                    $bad[] = '「'.$title.'」算的是'.($label !== '' ? '「'.$label.'」的' : '').($agg === 'sum' ? '合计' : '条数').'，不是'.$rate.'（要的是比例，例如已完成数 ÷ 总数）';
                }
            }
        }

        return $bad === [] ? ['ok', ''] : ['unmet', implode('；', $bad)];
    }

    /** 客户原话要自动（「提交后自动生成」「一提交就生成」「自动生成一张」） */
    /** 复测 F13（HK13 阻塞④）：「在验收结论旁边加一项「冷链到货温度」」——旁边 / 后面 / 前面是位置，加的是新的一项，不是给验收结论加选项 */
    private const BESIDE = '/(?:旁边|边上|后面|前面|下面|上面|之后|之前|左边|右边|下方|上方|后边|前边|紧挨着)[，,]?\s*(?:再|另)?(?:加|添|增|新增|补|放)/u';

    /** 卡上答应的是手点生成（勾选后生成 / 一键生成 / 点「生成」/ 手动生成） */
    private const MANUAL_PROMISE = '/勾选[^，。；]{0,8}(生成|点)|一键生成|手动生成|手工生成|点[「“]?生成|列表上[^，。；]{0,6}生成/u';

    private const AUTO_WISH = '/(提交|审批|审核|批完|通过)[^，。；]{0,6}(后|以后|之后|了就|就)[^，。；]{0,10}自动[^，。；]{0,6}(生成|建|创建|开)|自动(生成|建|创建|开)(一张|一条|一个|对应)?/u';

    /** @return array{0: string, 1: string} */
    private static function ruleUsable(array $p, Blueprint $before, Blueprint $after, string $said): array
    {
        // 只看这次加上 / 改动的规则
        // 复测 F19（HK19 · S-A5）：只看这条承诺说的那一对（来源 → 目标）；别的规则（「施工单 → 返工单」）上的问题不能挂到这一条上。
        // 「改没改」只比规则本身（条件、带值、时机），不比说明文字
        $forms = array_values((array) ($p['forms'] ?? []));
        $core = static fn ($r): string => is_array($r) ? (string) json_encode([$r['source'] ?? null, $r['target'] ?? null, $r['trigger'] ?? null, $r['conditions'] ?? [], $r['mappings'] ?? [], $r['submit_mode'] ?? null]) : '';
        $pair = static fn ($r): bool => count($forms) !== 2 || (is_array($r) && (string) ($r['source'] ?? '') === (string) $forms[0] && (string) ($r['target'] ?? '') === (string) $forms[1]);
        $old = array_map($core, self::rulesOf($before, $forms));
        $rules = array_values(array_filter(self::rulesOf($after, $forms), static fn ($r): bool => $pair($r) && ! in_array($core($r), $old, true)));
        $problems = [];
        foreach ($rules as $rule) {
            if (! is_array($rule)) {
                continue;
            }
            foreach (\App\Domain\Generation\DocRules\DocRules::unsourcedConditions($after, $rule) as $label) {
                $problems[] = '「'.($rule['name'] ?? '').'」的生成条件用到「'.$label.'」，可这一项不会自动算、也不是必填，平时是空的，条件永远不满足，这条规则不会生成';
            }
            foreach (\App\Domain\Generation\DocRules\DocRules::brokenChains($after, $rule) as $b) {
                $problems[] = '「'.($rule['name'] ?? '').'」的生成条件用到「'.$b['label'].'」，它引用的「'.implode('」「', $b['leaves']).'」没有公式、也没人填，「'.$b['label'].'」会一直是 0，条件永远不满足，这条规则不会生成';
            }
        }
        // 复测 F13（HK13 阻塞③）：承诺的标准以卡上写的为准——卡上写明「在列表里勾选后（一键）生成」、客户同意了，
        // 做成手点正是照卡做到的，不能再拿原话里的「自动」判没做到。卡上没说怎么生成时才回头看原话
        $text = (string) ($p['text'] ?? '');
        $cardManual = preg_match(self::MANUAL_PROMISE, $text) === 1;
        $wantAuto = ! $cardManual && (preg_match(self::AUTO_WISH, $text) === 1 || preg_match(self::AUTO_WISH, $said) === 1);
        $manual = array_values(array_filter($rules, static fn ($r): bool => is_array($r) && ($r['trigger'] ?? 'manual') === 'manual'));
        if ($wantAuto && $rules !== [] && count($manual) === count($rules)) {
            $src = (string) ($manual[0]['name'] ?? '');
            $flow = \App\Domain\Generation\DocRules\DocRules::isFlow($after, (string) ($manual[0]['source'] ?? ''));
            $problems[] = '原话要的是自动生成，做成的是「'.$src.'」在来源列表上勾选后点「生成」'
                .($flow ? '（来源单据走审批，可以改成审批通过后自动生成，再说一次就行）' : '（来源单据不走审批，平台只能在审批流程结束时自动生成；要全自动得让来源单据走审批）');
        }

        return $problems === [] ? ['ok', ''] : ['unmet', implode('；', array_values(array_unique($problems)))];
    }

    private static function rulesOf(Blueprint $bp, array $forms): array
    {
        $rules = is_array($bp->get('doc_rules')) ? $bp->get('doc_rules') : [];
        if ($forms === []) {
            return array_values($rules);
        }

        return array_values(array_filter($rules, static fn ($r): bool => is_array($r) && (in_array((string) ($r['source'] ?? ''), $forms, true) || in_array((string) ($r['target'] ?? ''), $forms, true))));
    }

    private static function approvalOf(Blueprint $bp, array $forms): string
    {
        $flows = array_values(array_filter($bp->approvalFlows(), static fn ($f): bool => is_array($f) && ($forms === [] || in_array((string) ($f['__columnKey'] ?? $f['form_key'] ?? ''), $forms, true))));

        return (string) json_encode($flows, JSON_UNESCAPED_UNICODE);
    }

    private static function inList(string $name, array $list): bool
    {
        foreach ($list as $x) {
            if (self::sameName((string) $x, $name)) {
                return true;
            }
        }

        return false;
    }

    private static function sameName(string $a, string $b): bool
    {
        $a = self::norm($a);
        $b = self::norm($b);
        if ($a === '' || $b === '') {
            return false;
        }

        return $a === $b || (mb_strlen($a) >= 2 && mb_strlen($b) >= 2 && (mb_strpos($a, $b) !== false || mb_strpos($b, $a) !== false));
    }

    public static function norm(string $s): string
    {
        $s = (string) preg_replace('/[（(][^）)]*[）)]/u', '', $s);

        return (string) preg_replace('/[\s「」『』“”"\'，,。.：:、]/u', '', $s);
    }

    private static function stripPunct(string $s): string
    {
        // 复测 F15（HK15 · S-A3）：按字去引号（PHP 的 trim 按字节，会把「刀」这类末字节撞上「」的字切坏）
        return trim((string) preg_replace('/^(把|将)/u', '', \App\Support\Text::trim($s, " 「」“”\"'")));
    }
}
