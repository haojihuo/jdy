<?php

namespace App\Domain\Generation\Review;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\DocRules\DocRuleCheck;
use App\Domain\Generation\DocRules\DocRuleFields;
use App\Domain\Generation\DocRules\DocRuleMapper;
use App\Domain\Generation\DocRules\DocRules;
use App\Domain\Generation\Followthrough\ApprovalGuard;
use App\Domain\Generation\Followthrough\ApprovalWish;
use App\Domain\Generation\Followthrough\ApproverFields;
use App\Domain\Generation\Followthrough\StepDefaults;
use App\Domain\Generation\Followthrough\TierPaths;

/**
 * 生成后的检查器：建得出来不等于好用 —— 单子会不会走到一半没人管、能自动带的是不是还在手填。
 *
 * 和预检（Precheck）分开：预检回答「建得出来吗」，有错就不能发布；这里只提醒，不进预检报告，不拦发布。
 * 全部按结构判断（谁指着谁、走不走审批、选项有没有收尾的），不按行业、不按表单名写死；不调模型，不扣点。
 */
final class FlowReview
{
    public const FLOW = 'flow';

    public const LINK = 'link';

    /**
     * 先不开的规则：拿现有蓝图离线跑过，误报超过两成的不给用户看（2026-12-23：「前后没连着」19 条里约一半本来就是单独一张的证、卡）。
     */
    public const OFF = ['alone'];

    /**
     * 审批步骤那几条（会没人审、该填的填不了、退不回去）要不要也给以前生成的系统提。
     * 现在只提给 2026-12-25 以后首次生成的；打开后，以前的系统也能一条条点「一键补」，不点不改。
     */
    public const OLD_STEPS = false;

    /** 单张单据自己的值，同名也不该从关联那边带过来 */
    private const OWN_VALUE = '/^(?:备注|说明|描述|状态|附件|图片|照片|日期|时间|编号|单号|序号|名称|标题|类型|类别|数量|金额|单价|合计|总额|小计|结果|意见|内容|原因|创建人|提交人|申请人|填报人|登记人|经办人|创建时间|部门|负责人|责任人|联系人|联系电话|电话|地址|地点)$|证号$|备案|(?:周期|次数|原因)$|(?:确认|验收|验证|审核|批准|检查|复核|经办|记录|操作)人$|(?:状态|备注|意见|结论|结果|情况|证据|措施|签名|签字)$/u';

    /** 每张单各填各的类型，不提带出 */
    private const OWN_TYPES = ['date_time', 'date_range', 'attachment', 'image_upload', 'member_multi', 'rich_text', 'serial_number', 'divider', 'tabs', 'subform', 'select_data', 'query', 'checkbox', 'multi_select', 'number', 'currency', 'percent'];

    /** 还在办的选项 */
    private const DOING = '/^(?:待|未)|中$|^已(?:提交|派|安排|受理|接|登记|通知|下达|报|分|指派|创建|挂|启动|开始|预约|响应|确认$)|^(?:新建|草稿|挂起|暂停)/u';

    /** 收尾的选项（办完了、不办了，都算有结束） */
    private const ENDED = '/^已|完成|完结|完毕|关闭|结束|结案|归档|终止|取消|作废|撤销|驳回|拒绝|合格|通过|销项|闭环|报废|退回|离职|停用|失效|失败|流失|成交|解决|恢复|正常/u';

    private const DUE = '/到期|截止|有效期|失效|过期|下次.{0,6}(?:日期|时间)|(?:完成|归还|还款|整改|交付).{0,2}(?:期限|时限)/u';

    /**
     * @return list<array<string, mixed>>  每条：key、rule、group、text、why、form、form_name、field、confirm、fix（null 或 {type: program|ask, label, preview, ask?}）、level
     */
    public static function check(Blueprint $bp): array
    {
        if ($bp->formColumns() === [] || $bp->forms() === []) {
            return [];
        }

        $out = [
            ...self::noApproval($bp),
            ...self::approverHoles($bp),
            ...self::steps($bp),
            ...self::tiers($bp),
            ...self::nextStep($bp),
            ...self::guessedEmpty($bp),
            ...self::noEnding($bp),
            ...self::carry($bp),
            ...self::alone($bp),
            ...self::dueDates($bp),
        ];

        $out = array_filter($out, static fn (array $f): bool => ! in_array($f['rule'], self::OFF, true));

        return array_values(array_map(static fn (array $f): array => ['key' => self::keyOf($f['rule'], $f['form'], $f['field'] ?? '')] + $f, $out));
    }

    public static function keyOf(string $rule, string $form, string $field = ''): string
    {
        return $rule.':'.substr(sha1($form.'|'.$field), 0, 12);
    }

    // ---------- 流程 ----------

    /** 1. 审批单没配审批 */
    private static function noApproval(Blueprint $bp): array
    {
        $covered = [];
        foreach ($bp->approvalFlows() as $flow) {
            if (ApprovalWish::approvalNodes((array) ($flow['flow']['nodes'] ?? [])) !== []) {
                $covered[(string) ($flow['__columnKey'] ?? '')] = true;
            }
        }
        $out = [];
        foreach ($bp->flowFormColumns() as $c) {
            $key = (string) ($c['key'] ?? '');
            if ($key === '' || isset($covered[$key])) {
                continue;
            }
            $name = self::name($bp, $key);
            $out[] = self::finding('no_approval', self::FLOW, $key, $name,
                "「{$name}」要走审批，但没有配审批人，提交后没人处理。",
                self::ask('让 AI 配上', "给「{$name}」配上审批：谁来审、分几步，按它的用途给我一个方案"));
        }

        return $out;
    }

    /** 2 / 3. 审批人可能空着、可能就是提交人自己 */
    private static function approverHoles(Blueprint $bp): array
    {
        $empty = [];
        $self = [];
        foreach (ApprovalGuard::structural($bp) as $p) {
            if ($p['code'] === 'approver_optional') {
                $empty[$p['form']] = true;
            } elseif ($p['code'] === 'approver_defaults_self') {
                $self[$p['form']] = true;
            }
        }
        // 审批人能选自己、流程又写了「发起人自己审就自动同意」：选了自己，一提交就通过
        foreach ($bp->approvalFlows() as $flow) {
            $key = (string) ($flow['__columnKey'] ?? '');
            $ids = ApproverFields::ids($bp, $key);
            foreach (ApprovalWish::approvalNodes((array) ($flow['flow']['nodes'] ?? [])) as $node) {
                if (($node['approver']['mode'] ?? '') !== 'memberField' || ! in_array('initiator', (array) ($node['advanced']['autoApprove'] ?? []), true)) {
                    continue;
                }
                $ref = (string) (($node['approver']['memberFieldId'] ?? '') ?: ($node['approver']['memberFieldCode'] ?? ''));
                foreach ($bp->fields($key) as $f) {
                    if (is_array($f) && isset($ids[(string) ($f['id'] ?? '')]) && in_array($ref, [(string) ($f['id'] ?? ''), (string) ($f['code'] ?? ''), (string) ($f['key'] ?? '')], true)
                        && ($f['specialSettings']['allowSelf'] ?? true) !== false) {
                        $self[$key] = true;
                    }
                }
            }
        }

        $out = [];
        foreach (array_keys($empty) as $key) {
            $name = self::name($bp, (string) $key);
            $who = self::quote(ApproverFields::ids($bp, (string) $key));
            $out[] = self::finding('approver_empty', self::FLOW, (string) $key, $name,
                "「{$name}」的审批人{$who}可以不填。空着提交，这一步可能没人批。",
                self::program('设成必填', "把{$who}设成必填，不选审批人就提交不了"));
        }
        foreach (array_keys($self) as $key) {
            $name = self::name($bp, (string) $key);
            $who = self::quote(ApproverFields::ids($bp, (string) $key));
            $out[] = self::finding('approver_self', self::FLOW, (string) $key, $name,
                "「{$name}」的审批人{$who}可以是提交人自己，等于自己批自己的单。",
                self::program('不许选自己', "{$who}不再默认填本人，也不能选自己"));
        }

        return $out;
    }

    /** 11 ~ 14. 审批步骤：找不到人就跳过、该审批人填的填不了、说不准归谁填、退不回去 */
    public static function steps(Blueprint $bp, bool $old = self::OLD_STEPS): array
    {
        if (! $old && ! StepDefaults::on($bp)) {
            return [];
        }
        $skip = $fill = $unsure = $back = [];
        foreach ($bp->approvalFlows() as $flow) {
            $key = (string) ($flow['__columnKey'] ?? '');
            $nodes = array_filter(ApprovalWish::approvalNodes((array) ($flow['flow']['nodes'] ?? [])), StepDefaults::plain(...));
            if ($key === '' || $nodes === []) {
                continue;
            }
            $name = self::name($bp, $key);
            $names = static fn (array $list): string => self::quote(array_map(static fn (array $n): string => (string) ($n['name'] ?? ''), $list));

            if (($list = array_filter($nodes, StepDefaults::skips(...))) !== []) {
                $skip[] = self::finding('step_skip', self::FLOW, $key, $name,
                    "「{$name}」的{$names($list)}找不到审批人时会直接跳过，等于没人审就通过。",
                    self::program('改成先停住', "{$names($list)}找不到审批人时先停住，并通知发起人和管理员"));
            }
            ['give' => $give, 'unsure' => $maybe] = StepDefaults::missing($bp, $key);
            if ($give !== []) {
                $what = [];
                foreach ($nodes as $n) {
                    if (isset($give[$n['id'] ?? ''])) {
                        $what[] = "「{$n['name']}」填".self::quote(array_column($give[$n['id']], 'label'));
                    }
                }
                $what = implode('，', $what);
                $fill[] = self::finding('step_unfilled', self::FLOW, $key, $name,
                    "「{$name}」有该审批人填的内容，但审批时改不了：{$what}。",
                    self::program('让审批人能填', "{$what}；提单时不再必填"));
            }
            if ($maybe !== []) {
                $labels = self::quote(array_column($maybe, 'label'));
                $unsure[] = self::finding('step_unsure', self::FLOW, $key, $name,
                    "「{$name}」的{$labels}像是审批时才填的，但现在哪一步都填不了，提单后就没人能改。该由谁填？",
                    self::ask('告诉 AI 谁来填', "「{$name}」的{$labels}，让（写上哪一步）的审批人能填"), true);
            }
            if (($list = array_filter($nodes, static fn (array $n): bool => ! StepDefaults::canRollback($n))) !== []) {
                $back[] = self::finding('no_rollback', self::FLOW, $key, $name,
                    "「{$name}」的{$names($list)}不能退回。单子填错了只能拒绝，提单的人改不了也不能重交，只好重新填一张。",
                    self::program('加上退回', "{$names($list)}可以退回，默认退给发起人，改完重新提交后从头审"));
            }
        }

        return [...$skip, ...$fill, ...$unsure, ...$back];
    }

    /** 4. 按金额分档：有一档没人批，或者金额大的反而批得少 */
    private static function tiers(Blueprint $bp): array
    {
        $out = [];
        foreach ($bp->approvalFlows() as $flow) {
            $key = (string) ($flow['__columnKey'] ?? '');
            $nodes = (array) ($flow['flow']['nodes'] ?? []);
            $cuts = [];
            $fields = [];
            foreach (ApprovalWish::rules($nodes) as $r) {
                if (is_numeric($r['value'] ?? null)) {
                    $cuts[] = (float) $r['value'];
                    $fields[(string) ($r['fieldId'] ?? '')] = true;
                }
            }
            // 只看按同一个数分档的；几个数混着分的认不准，不提
            if ($key === '' || $cuts === [] || count($fields) !== 1) {
                continue;
            }
            $cuts = array_values(array_unique($cuts));
            sort($cuts);
            $paths = [];
            // 正好等于门槛的那个数，两边常常都含，算哪一档说不准，不拿来比
            foreach ([$cuts[0] - 1, ...array_map(static fn (float $c): float => $c + 1, $cuts)] as $n) {
                $path = TierPaths::path($bp, $key, $n);
                if ($path === null) {
                    continue 2;
                }
                $paths[(string) $n] = $path;
            }
            uksort($paths, static fn ($a, $b): int => (float) $a <=> (float) $b);
            $empty = array_keys(array_filter($paths, static fn (array $p): bool => $p === []));
            $name = self::name($bp, $key);

            if ($empty !== [] && count($empty) < count($paths)) {
                $at = (float) $empty[0];
                $where = $at < $cuts[0] ? ApprovalWish::fmt($cuts[0]).' 以下' : ApprovalWish::fmt($at - 1).' 以上';
                $out[] = self::finding('tier_empty', self::FLOW, $key, $name,
                    "「{$name}」按数额分了档，其中 {$where}没有人审批，会直接通过。是有意这样的吗？",
                    self::ask('让 AI 补上', "「{$name}」{$where}现在没人审批，给这一档也配上审批人"), true);

                continue;
            }
            $counts = array_values(array_map('count', $paths));
            for ($i = 1, $n = count($counts); $i < $n; $i++) {
                if ($counts[$i] < $counts[$i - 1]) {
                    $out[] = self::finding('tier_order', self::FLOW, $key, $name,
                        "「{$name}」数额大的那一档，审批的人反而比小的少。是不是反了？",
                        self::ask('让 AI 看看', "「{$name}」的分档审批好像反了：数额大的审批人更少，帮我检查并改过来"), true);

                    break;
                }
            }
        }

        return $out;
    }

    /** 6. 前一张批完了，后一张要人自己去新建 */
    private static function nextStep(Blueprint $bp): array
    {
        $out = [];
        foreach (self::links($bp) as [$from, $to]) {
            if (self::nextRule($bp, $from, $to) === null) {
                continue;
            }
            $a = self::name($bp, $from);
            $b = self::name($bp, $to);
            $out[] = self::finding('next_step', self::FLOW, $from, $a,
                "「{$a}」批完以后，要有人自己去新建「{$b}」，容易漏。",
                self::program('自动生成', "「{$a}」审批通过后，自动生成一张「{$b}」草稿，相同的内容直接带过去"), false, $to);
        }

        return $out;
    }

    /** 15. 自动生成的单子里，有一栏要照另一栏推，另一栏却没人填：必填的整张都生成不出来 */
    private static function guessedEmpty(Blueprint $bp): array
    {
        $out = [];
        foreach (DocRules::ready($bp) as $rule) {
            foreach (DocRules::orphans($bp, $rule) as $o) {
                $from = self::name($bp, (string) $rule['source']);
                $to = self::name($bp, (string) $rule['target']);
                $out[] = self::finding('guessed_empty', self::FLOW, (string) $rule['target'], $to,
                    "「{$from}」办完自动生成「{$to}」时，「{$o['label']}」要照「{$o['of']}」的部门填，但「{$o['of']}」生成时是空的，".($o['required'] ? '这张单会生成不出来。' : '这一栏会空着。'),
                    self::program('留给人填', "「{$o['label']}」不再自动填，由收到「{$to}」的人自己选"), false, (string) $rule['key'], $o['id']);
            }
        }

        return $out;
    }

    /**
     * 该接上的那条自动生成规则；接不上、已经有了、或带不过去什么内容时为 null。
     *
     * 只认结构：后一张上有「从前一张里选」，前一张要审批（平台只在审批结束时自动生成），后一张不是给人挑选用的资料。
     */
    public static function nextRule(Blueprint $bp, string $from, string $to): ?array
    {
        if (! DocRules::isFlow($bp, $from) || DocRules::between($bp, $from, $to) !== null || DocRules::between($bp, $to, $from) !== null) {
            return null;
        }
        // 后一张已经由别的单据生成了，再加一条会重复出单
        foreach (DocRules::all($bp) as $r) {
            if (($r['target'] ?? '') === $to) {
                return null;
            }
        }
        // 后一张同时要从好几张审批单里选：汇总类的单，不是接着某一张办
        if (count(array_filter(self::links($bp), static fn (array $l): bool => $l[1] === $to && DocRules::isFlow($bp, $l[0]))) !== 1) {
            return null;
        }
        // 后一张不选前一张也能提交：可接可不接，不提
        if (array_filter($bp->fields($to), static fn ($f): bool => is_array($f) && ($f['type'] ?? '') === 'select_data' && ($f['required'] ?? false) === true
            && ($f['specialSettings']['__targetFormKey'] ?? '') === $from) === []) {
            return null;
        }
        $rule = DocRules::normalize($bp, [
            'source' => $from, 'target' => $to, 'trigger' => 'approved', 'origin' => 'chat', 'submit_mode' => 'draft', 'conditions' => [],
            'reason' => DocRules::formName($bp, $to).'接着'.DocRules::formName($bp, $from).'办',
        ]);
        $rule = DocRuleMapper::fillRequired($bp, DocRuleMapper::autoMap($bp, $rule));
        $rule['missing'] = DocRules::missing($bp, $rule);
        $carried = array_filter($rule['mappings'], static fn (array $m): bool => ($m['source']['kind'] ?? '') === 'root');
        if ($rule['missing'] !== [] || count($carried) + count($rule['subforms']) < 3 || count(DocRules::fillLater($bp, $rule)) > 2
            || DocRuleCheck::cycles(DocRules::put($bp, [...DocRules::all($bp), $rule])) !== []) {
            return null;
        }

        return $rule;
    }

    /** 5. 状态只有「办着」的，没有收尾的 */
    private static function noEnding(Blueprint $bp): array
    {
        $out = [];
        foreach (self::forms($bp) as $key => $name) {
            foreach (DocRuleFields::root($bp->fields($key)) as $f) {
                $label = (string) ($f['label'] ?? '');
                if (! in_array((string) ($f['type'] ?? ''), DocRuleFields::CHOICE, true) || preg_match('/(?:状态|进度|阶段)$/u', $label) !== 1) {
                    continue;
                }
                $options = self::options($f);
                $doing = array_filter($options, static fn (string $o): bool => preg_match(self::DOING, $o) === 1);
                $ended = array_filter($options, static fn (string $o): bool => preg_match(self::DOING, $o) !== 1 && preg_match(self::ENDED, $o) === 1);
                // 至少两个「还在办」的才算流程状态：「在用 / 闲置」这种是资料，没有结束一说
                if (count($doing) < 2 || $ended !== [] || array_filter($options, static fn (string $o): bool => preg_match('/^(?:在用|使用中|可用|空闲|闲置|启用|正常|在职|在岗)$/u', $o) === 1) !== []) {
                    continue;
                }
                $out[] = self::finding('no_ending', self::FLOW, $key, $name,
                    "「{$name}」的「{$label}」只有".self::quote(array_slice($options, 0, 4)).'，没有办完的选项，单子永远停在办理中。',
                    self::program('加「已完成」', "给「{$label}」加一个选项「已完成」，原来的选项不动"), false, '', (string) ($f['id'] ?? ''));
            }
        }

        return $out;
    }

    /** 9. 和谁都没关系的单（系统里别的单大多连着时才提） */
    private static function alone(Blueprint $bp): array
    {
        $forms = self::forms($bp);
        $linked = [];
        foreach (self::links($bp) as [$a, $b]) {
            $linked[$a] = $linked[$b] = true;
        }
        foreach (DocRules::all($bp) as $r) {
            $linked[(string) ($r['source'] ?? '')] = $linked[(string) ($r['target'] ?? '')] = true;
        }
        $alone = array_diff_key($forms, $linked);
        // 本来就是各记各的小工具，或者一大片都没连：不是哪一张漏了，不提
        if (count($forms) < 4 || $alone === [] || count($alone) * 4 > count($forms)) {
            return [];
        }
        $flow = array_filter(array_keys($alone), static fn (string $k): bool => DocRules::isFlow($bp, $k));
        $out = [];
        foreach ($flow as $key) {
            $name = $forms[$key];
            $out[] = self::finding('alone', self::FLOW, $key, $name,
                "「{$name}」批完就停了，前后都没有连着别的单。后面还有要办的事吗？",
                self::ask('问问 AI', "「{$name}」批完以后应该接到哪张单？给我一个建议"), true);
        }

        return $out;
    }

    // ---------- 联动 ----------

    /** 7 / 8. 选了数据，同名的内容还要手填 */
    private static function carry(Blueprint $bp): array
    {
        $out = [];
        foreach (self::forms($bp) as $key => $name) {
            foreach (DocRuleFields::root($bp->fields($key)) as $f) {
                $pairs = self::carryPairs($bp, $key, $f);
                if ($pairs === []) {
                    continue;
                }
                $labels = array_map(static fn (array $p): string => (string) $p['to']['label'], $pairs);
                $what = self::quote(array_slice($labels, 0, 3)).(count($labels) > 3 ? '等 '.count($labels).' 项' : '');
                $has = ((array) ($f['specialSettings']['mappingRules'] ?? [])) !== [];
                $out[] = self::finding($has ? 'carry_more' : 'carry_none', self::LINK, $key, $name,
                    "「{$name}」选了「{$f['label']}」以后，{$what}还要手填，其实可以自动带出来。",
                    self::program('自动带出', "选「{$f['label']}」时自动填好{$what}，填完还能改"), false, '', (string) ($f['id'] ?? ''));
            }
        }

        return $out;
    }

    /**
     * 这个「选数据」还能多带出哪几项：两边同名、类型对得上、本单上还没有别的来源。
     *
     * @return list<array{from: array, to: array}>
     */
    public static function carryPairs(Blueprint $bp, string $key, array $select): array
    {
        $settings = is_array($select['specialSettings'] ?? null) ? $select['specialSettings'] : [];
        $target = (string) ($settings['__targetFormKey'] ?? '');
        if (($select['type'] ?? '') !== 'select_data' || $target === '' || $target === $key || $bp->findColumn($target) === null) {
            return [];
        }
        // 「适用设备」「受影响订单」：说的是和它有关，不是照着它填
        if (preg_match('/^(?:适用|受?影响|涉及)/u', (string) ($select['label'] ?? '')) === 1) {
            return [];
        }
        // 两张单互相选、或那张是由本单生成出来的：先有本单，不该反过来带
        if (DocRules::between($bp, $key, $target) !== null || in_array([$key, $target], self::links($bp), true)) {
            return [];
        }
        $own = DocRuleFields::root($bp->fields($key));
        $taken = ApproverFields::ids($bp, $key);
        foreach ($own as $f) {
            foreach ((array) ($f['specialSettings']['mappingRules'] ?? []) as $r) {
                $taken[(string) ($r['targetFieldId'] ?? '')] = true;
            }
        }
        // 同一张资料选两次（调出仓库 / 调入仓库）：同名的那一项说不清跟哪个走
        if (count(array_filter($own, static fn (array $f): bool => ($f['type'] ?? '') === 'select_data' && ($f['specialSettings']['__targetFormKey'] ?? '') === $target)) > 1) {
            return [];
        }
        $stem = DocRuleFields::stem(DocRules::formName($bp, $target));
        $out = [];
        foreach ($own as $to) {
            $id = (string) ($to['id'] ?? '');
            $label = trim((string) ($to['label'] ?? ''));
            if (isset($taken[$id]) || self::skipCarry($to) || ($to['readonly'] ?? false) === true || DocRuleFields::formula($to)
                || ! DocRuleFields::writable($to) || (string) ($to['specialSettings']['defaultMode'] ?? 'custom') !== 'custom') {
                continue;
            }
            // 资料上的人（门店的主管）是固定的；前一张单上的人（谁验的、谁修的）到这张单往往换了
            if (in_array((string) $to['type'], DocRuleFields::MEMBER, true) && DocRules::isFlow($bp, $target)) {
                continue;
            }
            foreach (DocRuleFields::root($bp->fields($target)) as $from) {
                $name = trim((string) ($from['label'] ?? ''));
                // 只认同名，或者一边多了前缀（资料里叫「规格」，单上叫「配件规格」）
                if (($name !== $label && ! ($stem !== '' && $label === $stem.$name)) || (string) ($from['type'] ?? '') !== (string) ($to['type'] ?? '')
                    || ! DocRuleFields::fits($from, $to)) {
                    continue;
                }
                if (in_array((string) $to['type'], DocRuleFields::CHOICE, true) && ! DocRuleMapper::optionsCarry($from, $to)) {
                    continue;
                }
                $out[] = ['from' => $from, 'to' => $to];

                break;
            }
        }

        return $out;
    }

    private static function skipCarry(array $f): bool
    {
        return in_array((string) ($f['type'] ?? ''), self::OWN_TYPES, true) || preg_match(self::OWN_VALUE, trim((string) ($f['label'] ?? ''))) === 1;
    }

    /** 10. 有到期的日子，没人提醒 */
    private static function dueDates(Blueprint $bp): array
    {
        $out = [];
        foreach (self::forms($bp) as $key => $name) {
            foreach (DocRuleFields::root($bp->fields($key)) as $f) {
                if (($f['type'] ?? '') === 'date_time' && preg_match(self::DUE, (string) ($f['label'] ?? '')) === 1) {
                    $out[] = self::finding('due_date', self::LINK, $key, $name,
                        "「{$name}」有「{$f['label']}」，快到日子时没有提醒，要靠人自己记得看。",
                        null, true, '', (string) ($f['id'] ?? ''));

                    break;
                }
            }
        }

        return $out;
    }

    // ---------- 内部 ----------

    /** @return array<string, string> 有内容的表单 key => 名字 */
    private static function forms(Blueprint $bp): array
    {
        $out = [];
        foreach ($bp->formColumns() as $c) {
            $key = (string) ($c['key'] ?? '');
            if ($key !== '' && $bp->fields($key) !== []) {
                $out[$key] = (string) ($c['name'] ?? $key);
            }
        }

        return $out;
    }

    /** @return list<array{0: string, 1: string}> [被选的那张, 选它的那张]，明细里选的也算 */
    private static function links(Blueprint $bp): array
    {
        $out = [];
        $forms = self::forms($bp);
        foreach (array_keys($forms) as $key) {
            foreach ($bp->fields($key) as $f) {
                $t = is_array($f) && ($f['type'] ?? '') === 'select_data' ? (string) ($f['specialSettings']['__targetFormKey'] ?? '') : '';
                if ($t !== '' && $t !== $key && isset($forms[$t])) {
                    $out[$t.'|'.$key] = [$t, (string) $key];
                }
            }
        }

        return array_values($out);
    }

    /** @return list<string> */
    private static function options(array $f): array
    {
        return array_values(array_filter(array_map(static fn ($o): string => trim((string) (is_array($o) ? ($o['label'] ?? $o['value'] ?? '') : $o)), (array) ($f['specialSettings']['options'] ?? []))));
    }

    private static function name(Blueprint $bp, string $key): string
    {
        return DocRules::formName($bp, $key);
    }

    private static function quote(array $names): string
    {
        return $names === [] ? '' : '「'.implode('」「', array_values(array_unique($names))).'」';
    }

    /** @return array{type: string, label: string, preview: string} */
    private static function program(string $label, string $preview): array
    {
        return ['type' => 'program', 'label' => $label, 'preview' => $preview];
    }

    /** 要 AI 动手的：只把话填进输入框，由用户自己发，不替人扣点 */
    private static function ask(string $label, string $ask): array
    {
        return ['type' => 'ask', 'label' => $label, 'preview' => '', 'ask' => $ask];
    }

    private static function finding(string $rule, string $group, string $form, string $name, string $text, ?array $fix, bool $confirm = false, string $other = '', string $field = ''): array
    {
        return ['rule' => $rule, 'group' => $group, 'text' => $text, 'form' => $form, 'form_name' => $name, 'field' => $field !== '' ? $field : $other, 'other' => $other, 'confirm' => $confirm, 'fix' => $fix];
    }
}
