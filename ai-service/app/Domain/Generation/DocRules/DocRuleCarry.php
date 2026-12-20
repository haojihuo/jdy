<?php

namespace App\Domain\Generation\DocRules;

use App\Domain\Generation\Blueprint\Blueprint;

/**
 * 复测 F15（HK15 · S-B2）：客户在生成规则那句里点名要带的项（「把学员和考试科目带上」）逐项核对。
 *
 * 以前只按名字自动对应：「考试科目」（单选）和「补考科目」（下拉）名字不同、没对上，规则照配、回复只说「已配上」，
 * 客户点名的那一项没带也没人说。现在：
 *  - named：从原话里抽出点名要带的项；
 *  - apply：建规则时，点名的项还没带上、来源里有这一项、目标里只有一项和它同一个「主体词」（科目）且选项文字完全一样 → 按客户的话带上（by = chat）；
 *  - missing：最后还是没带上的，逐项列出来（进「还没做到」）。
 * 纯规则、不调模型。
 */
final class DocRuleCarry
{
    private const VERB = '(?:都|也|一起|一并|全)?(?:带上|带过去|带过来|带出来|带进去|带进|带入|带到|带给|一起带|填进去|填进|填上|写进去|写进|抄过去)';

    /** @return list<string> 点名要带的项（去重、按出现先后） */
    public static function named(string $text): array
    {
        $out = [];
        $chunks = [];
        if (preg_match_all('/把([^，,。；;！!？?\n]{1,40}?)'.self::VERB.'/u', $text, $m) > 0) {
            array_push($chunks, ...$m[1]);
        }
        if (preg_match_all('/(?:带上|带出|带过去)([^，,。；;！!？?\n]{1,30})/u', $text, $m) > 0) {
            array_push($chunks, ...$m[1]);
        }
        // 复测 F17（HK17 · S-B1）：「印件名称和印数跟过去」「客户名称和电话带过去」——没有「把」，项在动词前面
        if (preg_match_all('/(?:^|[，,。；;！!？?\n])([^，,。；;！!？?\n把]{2,30}?)(?:都|也|一起|一并|全)?(?:跟过去|跟着过去|照搬过去|带过去|带过来|带上)(?:就行|就好|即可)?(?=$|[，,。；;！!？?\n])/u', $text, $m) > 0) {
            foreach ($m[1] as $c) {
                // 「回头给开一张返工单」这种动作小句不是项
                if (preg_match('/一张|一份|生成|开|单据/u', (string) $c) !== 1) {
                    $chunks[] = (string) preg_replace('/^(?:并且|并|再|还要|还|要|然后|同时)?(?:把)?/u', '', (string) $c);
                }
            }
        }
        foreach ($chunks as $chunk) {
            foreach (preg_split('/和|与|及|以及|跟|还有|、|\/|＋|\+/u', (string) $chunk) ?: [] as $piece) {
                $piece = trim((string) preg_replace('/^(?:它的|他的|原来的|原单的|这张单的|那张单的|对应的|上面的|里面的|的)|(?:等|这些|那些|几项|这几项|都|也|一起)$/u', '', trim($piece, " \t")));
                $piece = \App\Support\Text::trim($piece, '「」“”"\' ');
                if (mb_strlen($piece) >= 2 && mb_strlen($piece) <= 12 && preg_match('/^(?:过去|过来|进去|它|他们|这些|那些|东西|信息|内容|数据)$/u', $piece) !== 1 && ! in_array($piece, $out, true)) {
                    $out[] = $piece;
                }
            }
        }

        return $out;
    }

    /**
     * 点名的项里还没带上的，能按客户的话带上的带上（只在把握很大时）。
     *
     * @param  array<string, mixed>  $rule
     * @param  list<string>  $names
     * @return array<string, mixed>
     */
    public static function apply(Blueprint $bp, array $rule, array $names): array
    {
        if ($names === [] || ($rule['split'] ?? 'record') === 'row') {
            return $rule;
        }
        $src = DocRuleFields::root($bp->fields((string) $rule['source']));
        // 复测 F22（HK22 · S2）：审批人员项不带值（客户点名要带也不带，回复里说明）
        $approvers = \App\Domain\Generation\Followthrough\ApproverFields::ids($bp, (string) $rule['target']);
        $dst = array_values(array_filter(DocRuleFields::root($bp->fields((string) $rule['target'])), static fn (array $f): bool => ! isset($approvers[(string) ($f['id'] ?? '')])));
        foreach (self::missing($bp, $rule, $names) as $miss) {
            $from = self::find($src, $miss['name']);
            if ($from === null) {
                continue;
            }
            $taken = array_flip(array_map(static fn (array $m): string => (string) ($m['target'] ?? ''), (array) ($rule['mappings'] ?? [])));
            $core = self::core($miss['name']);
            $cands = array_values(array_filter($dst, static function (array $to) use ($from, $miss, $core, $taken): bool {
                $label = (string) ($to['label'] ?? '');
                if (isset($taken[(string) $to['id']]) || ! DocRuleFields::writable($to) || DocRuleFields::formula($to) || ! DocRuleFields::fits($from, $to)) {
                    return false;
                }
                if (DocRules::same($label, $miss['name'])) {
                    return true;
                }

                // 名字不同（考试科目 / 补考科目）：主体词一样、两边都是选项且选项文字完全一样才算
                // 复测 F16（HK16 · G-A3）：意思明显不同的（「退款金额」↔「补偿金额」）不自动带
                return mb_strlen($core) >= 2 && str_ends_with($label, $core) && self::sameOptions($from, $to) && ! DocRules::meaningDiffers($miss['name'], $label);
            }));
            if (count($cands) !== 1) {
                continue;
            }
            $rule['mappings'][] = ['target' => (string) $cands[0]['id'], 'source' => ['kind' => 'root', 'field' => (string) $from['id']], 'by' => 'chat'];
        }

        return $rule;
    }

    /**
     * 点名要带、规则里却没带上的项。
     *
     * @param  array<string, mixed>  $rule
     * @param  list<string>  $names
     * @return list<array{name: string, near: ?string, back: bool}>  near：目标单里名字像的那一项（说给客户听）；back：那一项是选回来源单据的（平台生成时填不了）
     */
    public static function missing(Blueprint $bp, array $rule, array $names): array
    {
        $src = DocRuleFields::byId($bp->fields((string) $rule['source']));
        $dst = DocRuleFields::byId($bp->fields((string) $rule['target']));
        $carried = [];
        foreach ((array) ($rule['mappings'] ?? []) as $m) {
            if (! is_array($m)) {
                continue;
            }
            $carried[] = (string) ($dst[(string) ($m['target'] ?? '')]['label'] ?? '');
            if (in_array((string) ($m['source']['kind'] ?? ''), ['root', 'row'], true)) {
                $carried[] = (string) ($src[(string) ($m['source']['field'] ?? '')]['label'] ?? '');
            }
        }
        foreach ((array) ($rule['subforms'] ?? []) as $s) {
            $carried[] = (string) ($dst[(string) ($s['target'] ?? '')]['label'] ?? '');
            $carried[] = (string) ($src[(string) ($s['source'] ?? '')]['label'] ?? '');
        }
        $carried = array_values(array_filter($carried, static fn (string $l): bool => $l !== ''));
        $out = [];
        foreach ($names as $name) {
            $hit = false;
            foreach ($carried as $l) {
                if (DocRules::same($l, $name) || self::loose($l, $name)) {
                    $hit = true;
                    break;
                }
            }
            if ($hit) {
                continue;
            }
            $core = self::core($name);
            $near = null;
            // 先找名字里整个包含它的（「来源检查单号」包含「检查单号」），再按主体词找（「补考科目」↔「考试科目」）
            foreach ([static fn (string $l): bool => DocRules::same($l, $name) || str_contains($l, $name),
                // 复测 F22（HK22 · G-2）：「期望到货日期」↔「要求到货日」——先按共有的实词（「到货日」）找，
                // 光是「日期 / 名称 / 数量」这种通用尾巴相同（「订单日期」）不算像
                static fn (string $l): bool => self::sharedCore($l, $name),
                static fn (string $l): bool => mb_strlen($core) >= 2 && preg_match(self::GENERIC, $core) !== 1 && str_ends_with($l, $core)] as $try) {
                foreach ($dst as $f) {
                    $l = (string) ($f['label'] ?? '');
                    if ($l !== '' && ($f['parentId'] ?? null) === null && $try($l)) {
                        $near = $f;
                        break 2;
                    }
                }
            }
            $back = $near !== null && ($near['type'] ?? '') === 'select_data' && ($near['specialSettings']['__targetFormKey'] ?? '') === (string) $rule['source'];
            // 来源里只有明细行里有这一项、规则按整张单生成（一张来源出一张）：一对多，带不过去
            $detail = false;
            if (($rule['split'] ?? 'record') !== 'row') {
                $inRoot = false;
                foreach ($src as $f) {
                    if (DocRules::same((string) ($f['label'] ?? ''), $name)) {
                        ($f['parentId'] ?? null) === null ? $inRoot = true : $detail = true;
                    }
                }
                $detail = $detail && ! $inRoot;
            }
            // 两边同名的选择项、选项文字不一样：平台按选项对应着带，对不上的带不过去
            $from = self::find(DocRuleFields::root($bp->fields((string) $rule['source'])), $name);
            $options = $near !== null && $from !== null && DocRules::same((string) $near['label'], $name)
                && in_array((string) ($near['type'] ?? ''), DocRuleFields::CHOICE, true) && in_array((string) ($from['type'] ?? ''), DocRuleFields::CHOICE, true)
                && ! self::sameOptions($near, $from);
            // 复测 F17（HK17 · G-A2）：名字一样却没带上的，原因说对——来源上根本没有这一项，或者两边类型不一样（文字 → 选择数据），不是「名字不一样」
            $nosrc = $from === null && ! $detail;
            $typed = ! $nosrc && $near !== null && $from !== null && ! $options && ! $back && DocRules::same((string) $near['label'], $name)
                && (string) ($near['type'] ?? '') !== (string) ($from['type'] ?? '');
            // 复测 F18（HK18 · G-A4）：来源上没有同名项、但有名字里含它的项（「教练」↔「授课教练」「教练姓名」）——指出来问客户，不说「没东西可带」
            $srcNear = [];
            if ($nosrc && mb_strlen($name) >= 2) {
                foreach (DocRuleFields::root($bp->fields((string) $rule['source'])) as $sf) {
                    $l = (string) ($sf['label'] ?? '');
                    if ($l !== '' && $l !== $name && (str_contains($l, $name) || (mb_strlen($l) >= 2 && str_contains($name, $l)))) {
                        $srcNear[] = $l;
                    }
                }
            }
            // 复测 F22（HK22 · S2）：对上的那一项是目标单的审批人员项——不带值是有意的（带了就成了自审自过）
            $approver = $near !== null && isset(\App\Domain\Generation\Followthrough\ApproverFields::ids($bp, (string) $rule['target'])[(string) ($near['id'] ?? '')]);
            $out[] = ['name' => $name, 'near' => $near !== null ? (string) $near['label'] : null, 'back' => $back, 'approver' => $approver, 'detail' => $detail, 'options' => $options, 'nosrc' => $nosrc, 'typed' => $typed, 'src_near' => array_slice(array_values(array_unique($srcNear)), 0, 2)];
        }

        return $out;
    }

    /**
     * 复测 F16（HK16 · B-G2）：目标单上必填、却没带上的项里，本该从来源带的——
     * 选回来源单的「关联××单」（平台生成时填不了），或者来源里有同名项却没带上的。草稿模式下平台不拦，要在回复里照实说。
     *
     * @param  array<string, mixed>  $rule
     * @return list<array{name: string, back: bool}>
     */
    public static function requiredUncarried(Blueprint $bp, array $rule): array
    {
        $taken = array_flip(array_map(static fn ($m): string => is_array($m) ? (string) ($m['target'] ?? '') : '', (array) ($rule['mappings'] ?? [])));
        $skip = array_flip(array_map('strval', (array) ($rule['no_carry'] ?? [])));
        $src = DocRuleFields::root($bp->fields((string) $rule['source']));
        // 复测 F22（HK22 · S2）：审批人员项是有意留空的（DocRules::describe 里单独说明），不算「漏带」
        $skip += \App\Domain\Generation\Followthrough\ApproverFields::ids($bp, (string) $rule['target']);
        $out = [];
        foreach (DocRuleFields::root($bp->fields((string) $rule['target'])) as $to) {
            $tid = (string) ($to['id'] ?? '');
            if (($to['required'] ?? false) !== true || isset($taken[$tid]) || isset($skip[$tid]) || ! DocRuleFields::writable($to) || DocRuleFields::formula($to)) {
                continue;
            }
            $label = (string) ($to['label'] ?? '');
            if (in_array($label, array_map('strval', (array) ($rule['left_blank'] ?? [])), true)) {
                continue;
            }
            $back = ($to['type'] ?? '') === 'select_data' && ($to['specialSettings']['__targetFormKey'] ?? '') === (string) $rule['source'];
            if ($back || self::find($src, $label) !== null) {
                $out[] = ['name' => $label, 'back' => $back];
            }
        }

        return $out;
    }

    /** 复测 F22（HK22 · G-2）：通用尾巴，单靠它们相同不算名字像 */
    private const GENERIC = '/^(?:日期|时间|名称|名字|数量|金额|编号|单号|备注|类型|状态|说明|人员|部门)$/u';

    /** 两个名字共有一段三个字以上的词，去掉「日期 / 名称 / 数量…」这类通用词后还剩两个字以上（「到货日」算，「货日期」「订单日期」里的「日期」不算） */
    private static function sharedCore(string $a, string $b): bool
    {
        $a = (string) preg_replace('/（[^）]*）|\([^)]*\)/u', '', $a);
        $b = (string) preg_replace('/（[^）]*）|\([^)]*\)/u', '', $b);
        $n = mb_strlen($b);
        for ($len = min($n, mb_strlen($a)); $len >= 3; $len--) {
            for ($i = 0; $i + $len <= $n; $i++) {
                $piece = mb_substr($b, $i, $len);
                if (str_contains($a, $piece) && mb_strlen((string) preg_replace('/日期|时间|名称|名字|数量|金额|编号|单号|备注|类型|状态|说明/u', '', $piece)) >= 2) {
                    return true;
                }
            }
        }

        return false;
    }

    /** 「学员」对上「学员」「学员姓名」都算带了（选人 / 选数据项常常连名字一起带） */
    private static function loose(string $label, string $name): bool
    {
        $label = (string) preg_replace('/（[^）]*）|\([^)]*\)/u', '', $label);

        return mb_strlen($name) >= 2 && (str_starts_with($label, $name) || ($name !== '' && str_starts_with($name, $label) && mb_strlen($label) >= 2));
    }

    private static function find(array $fields, string $name): ?array
    {
        foreach ($fields as $f) {
            if (DocRules::same((string) ($f['label'] ?? ''), $name)) {
                return $f;
            }
        }

        return null;
    }

    /** 「考试科目」→「科目」：去掉前面的修饰，留最后两个字当主体词 */
    private static function core(string $name): string
    {
        $name = (string) preg_replace('/（[^）]*）|\([^)]*\)/u', '', $name);

        return mb_strlen($name) >= 3 ? mb_substr($name, -2) : $name;
    }

    private static function sameOptions(array $a, array $b): bool
    {
        if (! in_array((string) ($a['type'] ?? ''), DocRuleFields::CHOICE, true) || ! in_array((string) ($b['type'] ?? ''), DocRuleFields::CHOICE, true)) {
            return false;
        }
        $norm = static fn (array $o): array => array_values(array_unique(array_map(static fn (string $s): string => (string) preg_replace('/\s+/u', '', $s), $o)));
        $x = $norm(DocRuleFields::options($a));
        $y = $norm(DocRuleFields::options($b));
        sort($x);
        sort($y);

        return $x !== [] && $x === $y;
    }
}
