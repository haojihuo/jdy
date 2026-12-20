<?php

namespace App\Domain\Generation\Modify;

use App\Domain\Generation\Blueprint\Blueprint;

/**
 * 改完之后说什么：只说真改了的，没改的、做不到的照实说。
 *
 * 以前同意方案后的回复是「已按方案执行：」+ 方案摘要；方案写了五条、操作只落了两条，用户也只能看到五条都「已执行」。
 * 现在回复全部从前后蓝图的差异（ChangeDiff）来，再拿用户原话和方案逐条对账：
 *  - 方案里写了、改动里找不到的 → 「这部分没有改」；
 *  - 要的是平台能力（提醒、定时统计、可见范围、公式），改动里没有真能力 → 「做不到，可以这样替代」；
 *  - 方案说新步骤放在谁前面，实际放到了后面 → 指出来；
 *  - 有操作没执行成 → 说哪条没成。
 * 对账结果（audit）随消息存下来，流水线重新检查完时用它，不再一律说「没有问题」。
 */
final class ExecutionReport
{
    public const PAYLOAD_KEY = 'audit';

    /** 方案条目在说删东西 */
    private const REMOVE_WORDS = '/(去掉|删掉|删除|删了|砍掉|拿掉|不要了|不用了|撤掉|合并掉)/u';

    public const UNDO_HINT = '改得不对的话，点这条消息下面的「撤回这次改动」，就回到改之前的样子。';

    /**
     * @param  string  $request  用户原话（同意方案时再拼上方案的摘要和条目）
     * @param  list<array{title?: string, detail?: string}>  $planItems
     * @param  list<string>  $failed  没执行成的操作（给用户看的话）
     * @param  list<string>  $overridden  用户点名改掉的、之前定下来的东西
     * @param  string  $lead  模型自己的那句话，过了「不许说没做的事」这道筛才用
     * @return array{reply: string, audit: array{unmet: list<string>, changes: int}}
     */
    public static function build(
        Blueprint $before,
        Blueprint $after,
        ChangeDiff $diff,
        string $request,
        array $planItems = [],
        array $failed = [],
        array $overridden = [],
        string $lead = '',
        string $notes = '',
    ): array {
        $planText = implode("\n", array_map(static fn (array $i): string => trim(($i['title'] ?? '').'：'.($i['detail'] ?? '')), $planItems));
        // 要没要平台能力只看用户的话和方案摘要；方案条目是模型写的，里面的「提醒」「统计」不一定是用户要的
        $gaps = CapabilityGaps::unmet($request, $diff, $after);
        $gapKinds = array_column($gaps, 'kind');

        $unmet = [];

        foreach ($planItems as $item) {
            $text = trim(($item['title'] ?? '').' '.($item['detail'] ?? ''));

            if ($text === '' || self::covered($text, $diff, $after)) {
                continue;
            }

            // 做不到的能力下面单独说，不重复
            if (array_intersect(CapabilityGaps::requested($text), $gapKinds) !== []) {
                continue;
            }

            $unmet[] = '方案里的「'.trim((string) ($item['title'] ?? mb_substr($text, 0, 20))).'」这次没有对应的改动，系统里没变。';
        }

        // 复测 F17（HK17）：顺序要求只看客户的话；方案条目是模型写的说明，不当承诺（插在哪一步以操作里的 afterNodeId 为准）
        foreach (self::orderMismatches($request, $diff, $after) as $line) {
            $unmet[] = $line;
        }

        foreach (self::directionConflicts($request, $diff, $after) as $line) {
            $unmet[] = $line;
        }

        foreach ($failed as $line) {
            $unmet[] = '没执行成：'.$line;
        }

        foreach ($gaps as $gap) {
            $unmet[] = $gap['text'];
        }

        $lines = [];
        $lead = self::honestLead($lead, $diff, $before, $gaps !== [] || $unmet !== []);

        if ($lead !== '') {
            $lines[] = $lead;
        }

        if ($diff->isEmpty()) {
            $lines[] = '这次系统里没有任何改动。';
        } else {
            $lines[] = '这次实际改了：';

            $changed = array_values($diff->lines());
            foreach ($changed as $i => $line) {
                if ($i >= 12) {
                    // F4（HK4 L6）：按列出来的同一份清单数，和消息里存的改动清单（payload.changes）对得上
                    $lines[] = '…另外还有 '.(count($changed) - 12).' 处小改动，右边能看到。';

                    break;
                }

                $lines[] = ($i + 1).'. '.$line;
            }

            foreach ($diff->chainLines($after) as $chain) {
                $lines[] = $chain;
            }
        }

        if (trim($notes) !== '') {
            $lines[] = trim($notes);
        }

        if ($overridden !== []) {
            $lines[] = '按您这次说的，改掉了之前定下的：'.implode('；', $overridden).'。';
        }

        if ($unmet !== []) {
            $lines[] = '';
            $lines[] = '没做到的：';

            foreach ($unmet as $line) {
                $lines[] = '- '.$line;
            }
        }

        if (! $diff->isEmpty()) {
            $lines[] = '';
            $lines[] = self::UNDO_HINT;
        }

        return [
            'reply' => implode("\n", $lines),
            // 复测 F12：平台做不到的（短信、打电话、连设备…）单独记一份，状态行据此区分「没对上」和「平台做不到」
            'audit' => ['unmet' => $unmet, 'changes' => count($diff->items), 'cannot' => array_values(array_column($gaps, 'text'))],
        ];
    }

    /**
     * 改完一句话、流水线重新检查完的那句话。
     *
     * 以前只看结构预检，冲掉整条审批、重复建子表也说「重新检查过了，没有问题」。
     * 现在还要看最近那次改动的对账结果：和用户说的对不上，就不能说没问题。
     */
    public static function recheckText(\App\Models\AiGenSession $session, bool $structurePassed, ?\App\Domain\Generation\Blueprint\Blueprint $settled = null): string
    {
        $message = \App\Models\AiGenMessage::query()
            ->where('session_id', $session->id)
            ->where('role', 'system')
            ->whereNotNull('blueprint_id')
            ->orderByDesc('id')
            ->first(['id', 'payload_json']);
        $audit = is_array($message?->payload_json) ? ($message->payload_json[self::PAYLOAD_KEY] ?? null) : null;
        $unmet = is_array($audit) ? array_values(array_filter($audit['unmet'] ?? [], 'is_string')) : [];
        // 复测 F13（HK13 阻塞②）：新单据的填写项生成好以后才补配的规则条件 / 带值——没配上的算没对上，配上的条件也说一句
        [$late, $lateDone] = self::pendingRuleNotes($settled);
        $unmet = array_values(array_unique([...$unmet, ...$late]));
        $doneLine = $lateDone === [] ? '' : "\n".implode("\n", $lateDone);
        if ($late !== [] && ! is_array($audit)) {
            $audit = ['unmet' => $unmet];
        }

        $structure = $structurePassed ? '结构检查过了，能正常用' : '结构检查发现几处待修，请看右侧提示';
        // 契约 43 · 6：方案里新建的单据，原型上的填写项是预计的；字段补完后在这里说一句实际多了 / 少了几项
        $estimated = is_array($audit) ? self::estimatedText($session, is_array($audit['plan'] ?? null) ? $audit['plan'] : []) : '';

        // 复测 F12（HK12 一般 5）：没做到的全是平台做不到（卡上 / 回复里已说过替代办法），能改的都改好了，就不说「不能算改好了」
        $cannot = is_array($audit) ? array_values(array_filter((array) ($audit['cannot'] ?? []), 'is_string')) : [];
        $real = array_values(array_filter($unmet, static fn (string $l): bool => ! in_array($l, $cannot, true)));
        if ($unmet !== [] && $real === []) {
            return $structure.'，这次能改的都改好了；另外有 '.count($unmet).' 件平台做不到，替代办法见上面「没做到的」。'
                .($estimated === '' ? '' : "\n".$estimated).$doneLine;
        }
        if ($unmet !== [] && count($real) < count($unmet)) {
            return $structure.'。但这次的改动和您要的还有 '.count($real).' 处没对上：'
                ."\n- ".implode("\n- ", array_slice($real, 0, 5))
                ."\n这几处还要再处理，不能算改好了。另外有 ".(count($unmet) - count($real)).' 件平台做不到，见上面「没做到的」。'
                .($estimated === '' ? '' : "\n".$estimated).$doneLine;
        }

        if ($unmet !== []) {
            return $structure.'。但这次的改动和您要的还有 '.count($unmet).' 处没对上：'
                ."\n- ".implode("\n- ", array_slice($unmet, 0, 5))
                ."\n这几处还要再处理，不能算改好了。"
                .($estimated === '' ? '' : "\n".$estimated).$doneLine;
        }

        if (! is_array($audit)) {
            return $structure.'。'.$doneLine;
        }

        return $structure.'，这次的改动也和您说的对上了。'.($estimated === '' ? '' : "\n".$estimated).$doneLine;
    }

    /**
     * 「新单据是预计的」：读 audit.plan.estimated_forms，拿原型里预计的填写项数和现在实际搭出来的比。
     * 只读：计划按 公司 + 会话 + id 找，找不到就只说「以右边为准」。
     *
     * @param  array<string, mixed>  $plan  payload.audit.plan
     */
    /**
     * 产物阶段补配规则留下的标记（artifact_notes 里 doc_rules.pending_unmet / pending_done）。
     *
     * @return array{0: list<string>, 1: list<string>}
     */
    public static function pendingRuleNotes(?\App\Domain\Generation\Blueprint\Blueprint $bp): array
    {
        if ($bp === null) {
            return [[], []];
        }
        $unmet = [];
        $done = [];
        foreach ((array) $bp->get('artifact_notes', []) as $n) {
            if (! is_array($n) || ! is_string($n['message'] ?? null)) {
                continue;
            }
            if (($n['code'] ?? '') === 'doc_rules.pending_unmet') {
                $unmet[] = $n['message'];
            } elseif (($n['code'] ?? '') === 'doc_rules.pending_done') {
                $done[] = $n['message'];
            }
        }

        return [array_values(array_unique($unmet)), array_values(array_unique($done))];
    }

    private static function estimatedText(\App\Models\AiGenSession $session, array $plan): string
    {
        $keys = array_values(array_filter(is_array($plan['estimated_forms'] ?? null) ? $plan['estimated_forms'] : [], 'is_string'));
        if ($keys === []) {
            return '';
        }
        $names = [];
        foreach (is_array($plan['by_form'] ?? null) ? $plan['by_form'] : [] as $f) {
            if (is_array($f) && isset($f['form'], $f['name'])) {
                $names[(string) $f['form']] = (string) $f['name'];
            }
        }
        $record = \App\Models\AiGenPlan::query()
            ->where('company_id', (int) $session->company_id)
            ->where('session_id', $session->id)
            ->whereKey((int) ($plan['plan_id'] ?? 0))
            ->first(['id', 'preview_json']);
        $preview = is_array($record?->preview_json) ? $record->preview_json : [];
        $latest = \App\Models\AiGenBlueprint::query()->where('session_id', $session->id)->orderByDesc('version')->first(['id', 'blueprint_json']);
        $after = is_array($latest?->blueprint_json) ? Blueprint::fromArray($latest->blueprint_json) : null;

        $lines = [];
        foreach ($keys as $key) {
            $name = $names[$key] ?? (string) ($preview['forms'][$key]['name'] ?? '新单据');
            $expected = is_array($preview['forms'][$key]['fields'] ?? null) ? count($preview['forms'][$key]['fields']) : null;
            $actual = $after !== null && $after->form($key) !== null ? count($after->fields($key)) : null;
            if ($expected === null || $actual === null) {
                $lines[] = '「'.$name.'」是新的单据，原型里的填写项是预计的，以右边实际搭出来的为准。';
            } elseif ($actual === $expected) {
                $lines[] = '「'.$name.'」是新的单据，实际搭了 '.$actual.' 项，和原型里预计的一样多。';
            } else {
                $lines[] = '「'.$name.'」是新的单据，原型里预计 '.$expected.' 项，实际搭了 '.$actual.' 项（'.($actual > $expected ? '多了 '.($actual - $expected) : '少了 '.($expected - $actual)).' 项），以右边为准。';
            }
        }

        return implode("\n", $lines);
    }

    /**
     * 方案的一条算不算落地：它点到的名字（「」里的）在改动里出现过；没写名字的，看改动涉及的表单、字段有没有被它提到。
     */
    public static function covered(string $text, ChangeDiff $diff, ?Blueprint $after = null): bool
    {
        $haystack = $diff->haystack();

        if ($haystack === '') {
            return false;
        }

        // W2：报表类条目（「按等级和部门都看得到」「把等级和损失一起算进去」）对的是报表改动，见 Ops\ReportCoverage
        if (Ops\ReportCoverage::covers($text, $diff)) {
            return true;
        }

        preg_match_all('/[「『“"]([^」』”"]{1,30})[」』”"]/u', $text, $m);
        $quoted = array_values(array_filter(array_map('trim', $m[1] ?? [])));

        // W3（大系统验证 M3）：引号里常是用户原话（「先车间主任批」），不是系统里的名字。
        // 引的是原话（带「先 / 再 / 要 / 批」这类口语、又不是系统里的名字）就不按名字硬对，往下按改动的意思对
        if ($quoted !== []) {
            $known = $after !== null ? array_flip(CapabilityGaps::names($after)) : [];
            $quoted = array_values(array_filter($quoted, static fn (string $q): bool => isset($known[$q])
                || mb_strpos($haystack, $q) !== false
                || (preg_match('/[先再后要能批改加让把就吧了呢啊得]/u', $q) !== 1 && mb_strlen($q) <= 12)));
        }

        if ($quoted !== []) {
            foreach ($quoted as $name) {
                if (mb_strpos($haystack, $name) !== false) {
                    return true;
                }
            }

            // 狠测 M1（会话 42）：引号里常是用作条件的字段（「所需资金（元）」超过一万加老板审批），它本身不会出现在改动里；
            // 名字对不上时再按改动的意思对一次（只认种类 + 说法都对得上的，「「隐患整改通知单」加一个整改照片」照样算没做到）
            return self::coveredByMeaning($text, $diff, $after);
        }

        foreach ($diff->items as $item) {
            // 新建 / 删掉的单据只有一个名字（单据名）：「新建复查单」「去掉委外炉次与装架」点到的就是它（计划模式真实试用 S1；狠测 M1 会话 57）
            foreach (in_array($item['kind'], ['form_added', 'form_removed'], true) ? $item['names'] : array_slice($item['names'], 1) as $name) {
                if (mb_strlen($name) >= 2 && RequirementLocks::mentions($text, $name)) {
                    return true;
                }
            }

            // 狠测 M1（会话 57）：「去掉镗刀、拉刀、滚刀、超硬四张检验记录」—— 说的是简称，删的是「镗刀检验记录」
            if ($item['kind'] === 'form_removed' && preg_match(self::REMOVE_WORDS, $text) === 1) {
                $stem = self::nameStem((string) ($item['names'][0] ?? ''));
                if (mb_strlen($stem) >= 2 && mb_strpos($text, $stem) !== false) {
                    return true;
                }
            }
        }

        return self::coveredByMeaning($text, $diff, $after);
    }

    /**
     * W3（大系统验证 M1b / M3）：方案条目常不点名，只说做了什么（「检查项逐条记录并拍照」「配一张打印样式」
     * 「车间主任审批挪到最前面」）。按改动的种类和新单据里实际建的东西对一遍，真做了就不算「没做到」。
     */
    private static function coveredByMeaning(string $text, ChangeDiff $diff, ?Blueprint $after): bool
    {
        $kinds = array_column($diff->items, 'kind');
        $has = static fn (string ...$k): bool => array_intersect($k, $kinds) !== [];

        $rules = [
            ['/打印|版式|打出来|纸质|签字栏|签字行/u', ['print']],
            ['/挪|移到|提到|放到|放在|调到|最前|最后|顺序|先后|先.{1,10}(再|后|然后)/u', ['node_moved', 'flow_replaced', 'node_added']],
            ['/自动算|算出|公式|合计|小计|求和|时长|天数/u', ['field_formula']],
            ['/编号|单号|流水号/u', ['field_serial']],
            ['/带出|带过来|自动填|自动带/u', ['field_fill']],
            ['/超过|大于|小于|以上|以下|条件|分支|分级/u', ['branch_added']],
            ['/抄送/u', ['node_cc']],
            ['/签名|签字/u', ['node_signature', 'print']],
            ['/退回|打回|驳回/u', ['node_rollback']],
            // 狠测 M1（会话 40）：看板的改动（W1）。「饼图挪到最上面」「换成深色科技主题」「换成饼图」
            ['/挪|移到|放到|放在|最上|最前|顶上|置顶|第一个|排在|整行|占满|调大|放大|变大|调小|布局|位置/u', ['dashboard_layout']],
            ['/主题|深色|浅色|暗色|科技|大屏|风格/u', ['dashboard_theme']],
            ['/配色|颜色|色系/u', ['dashboard_scheme', 'dashboard_theme', 'dashboard_widget_changed']],
            ['/(换成|改成|改为|变成|换个|改个).{0,6}(饼|柱|条形|折线|环形|面积|排行|数字|卡片|表格|仪表)/u', ['dashboard_widget_changed']],
            ['/(加|添|新增|再来|多).{0,8}(图|表|排行|指标|卡片)/u', ['dashboard_widget_added']],
            ['/(去掉|删|不要|拿掉).{0,8}(图|表|排行|指标|卡片)/u', ['dashboard_widget_removed']],
            ['/(新建|做|建|搭).{0,6}(看板|驾驶舱|大屏)/u', ['dashboard_board_added']],
        ];

        foreach ($rules as [$pattern, $want]) {
            if (preg_match($pattern, $text) === 1 && $has(...$want)) {
                return true;
            }
        }

        if ($after === null) {
            return false;
        }

        // 新建的单据：按它实际建了的项（字段已生成就看字段，还没生成就看写进说明里的要求）对
        foreach ($diff->items as $item) {
            if ($item['kind'] !== 'form_added') {
                continue;
            }

            $key = (string) ($item['lock']['formKey'] ?? '');
            $column = $key !== '' ? $after->findColumn($key) : null;

            if ($column === null) {
                continue;
            }

            $fields = $after->fields($key);
            $purpose = (string) ($column['purpose'] ?? '');
            $labels = array_values(array_filter(array_map(static fn (array $f): string => (string) ($f['label'] ?? ''), $fields)));
            $types = array_column($fields, 'type');
            $photo = in_array('image_upload', $types, true) || preg_match('/照片|图片|拍照/u', $purpose) === 1;
            $detail = in_array('subform', $types, true) || preg_match('/每行填|明细|逐条|检查项/u', $purpose) === 1;
            $flow = ($column['node_type'] ?? '') === 'flow_form';

            if (preg_match('/拍照|照片|图片/u', $text) === 1 && $photo
                && (preg_match('/逐条|每条|明细|每一?项|检查项/u', $text) !== 1 || $detail)) {
                return true;
            }

            if (preg_match('/逐条|每条|明细|每一?项/u', $text) === 1 && $detail) {
                return true;
            }

            if (preg_match('/审批|审核|确认|批/u', $text) === 1 && $flow) {
                return true;
            }

            // 新单据的打印样式要等填写项生成后才排得出来，方案阶段标了要打印就算
            if (preg_match('/打印|版式/u', $text) === 1 && ($column['needs_print'] ?? false)) {
                return true;
            }

            foreach ($labels as $label) {
                if (mb_strlen($label) >= 3 && RequirementLocks::mentions($text, $label)) {
                    return true;
                }
            }

            foreach (preg_split('/[、，,；;：:（）()\s]+/u', $purpose) ?: [] as $bit) {
                $bit = trim($bit);
                if (mb_strlen($bit) >= 3 && mb_strlen($bit) <= 8 && mb_strpos($text, $bit) !== false) {
                    return true;
                }
            }
        }

        return false;
    }

    /** 单据名去掉「检验记录 / 记录 / 单 / 表」这类尾巴：「镗刀检验记录」→「镗刀」 */
    private static function nameStem(string $name): string
    {
        return (string) preg_replace('/(检验记录|检查记录|登记表|记录表|记录|台账|清单|报告|申请单|通知单|单据|单|表|卡)$/u', '', $name);
    }

    /**
     * 「复查放在老板过目之后、区域经理审核之前」，实际却接在区域经理审核后面：说出来。
     *
     * @return list<string>
     */
    public static function orderMismatches(string $text, ChangeDiff $diff, Blueprint $after): array
    {
        $out = [];

        foreach ($diff->items as $item) {
            if ($item['kind'] !== 'node_added') {
                continue;
            }

            $newName = (string) ($item['lock']['ref'] ?? '');
            $formKey = (string) ($item['lock']['formKey'] ?? '');
            $order = array_values(array_map(
                static fn (array $n): string => (string) ($n['name'] ?? ''),
                ChangeDiff::flat(ChangeDiff::nodesOf(ChangeDiff::flowOf($after, $formKey), $after, $formKey, null), true),
            ));
            $at = array_search($newName, $order, true);

            if ($newName === '' || $at === false) {
                continue;
            }

            foreach (preg_split('/[。；;\n]/u', $text) ?: [] as $clause) {
                if (! RequirementLocks::mentions($clause, $newName)) {
                    continue;
                }

                foreach ($order as $i => $other) {
                    if ($other === $newName) {
                        continue;
                    }

                    $expect = self::expectedSide($clause, $other, $order);

                    if ($expect === null) {
                        continue;
                    }

                    $actual = $at < $i ? 'before' : 'after';

                    if ($expect !== $actual) {
                        $out[] = '「'.$newName.'」应该在「'.$other.'」'.($expect === 'before' ? '之前' : '之后').'，实际放在了它'.($actual === 'before' ? '前面' : '后面').'。';
                    }
                }
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * 改的方向和要的方向反了：要「少填 / 简单点」，结果多了必填项；把要人填的项改成只读，结果谁都填不了。
     *
     * @return list<string>
     */
    public static function directionConflicts(string $request, ChangeDiff $diff, ?Blueprint $after = null): array
    {
        $out = [];
        $simplify = preg_match('/(减负|太多|太长|简单|简化|少填|填不过来|麻烦|别让[^，。]{0,6}填)/u', $request) === 1;
        $required = [];

        foreach ($diff->items as $item) {
            $lock = $item['lock'] ?? null;

            if ($simplify && $item['kind'] === 'field_required' && ($lock['value'] ?? false) === true) {
                $required[] = (string) $lock['label'];
            }

            // 复测 F12（HK12 阻塞②）：自动算的项（有公式）本来就只读，是平台默认，不是改反了
            if ($item['kind'] === 'field_readonly' && ($lock['value'] ?? false) === true
                && preg_match('/(只读|不能改|不让改|锁)/u', $request) !== 1
                && ! ($after !== null && self::isFormulaField($after, $lock))
                && preg_match('/自动(计算|算|统计|汇总|求和|合计)|公式/u', $request) !== 1) {
                $out[] = '「'.$lock['label'].'」改成只读以后，在哪一步都填不了；要某一步的人来填，应该设成审批那一步「可以填」。';
            }
        }

        if ($required !== []) {
            array_unshift($out, '您要的是让人少填，这次反而把「'.implode('」「', $required).'」改成了必填。');
        }

        return $out;
    }

    /** 这条改动说的那一项在改完的蓝本里有公式 */
    private static function isFormulaField(Blueprint $after, ?array $lock): bool
    {
        $formKey = (string) ($lock['formKey'] ?? '');
        $ref = (string) ($lock['ref'] ?? '');
        $label = (string) ($lock['label'] ?? '');
        foreach ($formKey !== '' ? $after->fields($formKey) : [] as $f) {
            if (((string) ($f['id'] ?? '') === $ref || (string) ($f['label'] ?? '') === $label) && FormulaChain::formulaOf($f) !== '') {
                return true;
            }
        }

        return false;
    }

    /** 这句话说「新步骤」在 $other 的前面还是后面；没说返回 null */
    private static function expectedSide(string $clause, string $other, array $order): ?string
    {
        $names = [$other];
        $short = (string) preg_replace('/(名称|名字|信息|情况|记录|编号|人员|字段|这一项|审批|审核)$/u', '', $other);

        // 简称只在不和别的步骤撞名时才用（「区域经理分派」「区域经理审核」都叫「区域经理」）
        if ($short !== $other && mb_strlen($short) >= 2) {
            $clash = array_filter($order, static fn (string $n): bool => $n !== $other && str_starts_with($n, $short));

            if ($clash === []) {
                $names[] = $short;
            }
        }

        foreach ($names as $name) {
            $pos = mb_strpos($clause, $name);

            if ($pos === false) {
                continue;
            }

            $tail = mb_substr($clause, $pos + mb_strlen($name), 6);

            if (preg_match('/^[^、，,]{0,4}?(之前|前面|以前|前)/u', $tail) === 1) {
                return 'before';
            }

            if (preg_match('/^[^、，,]{0,4}?(之后|后面|以后|后)/u', $tail) === 1) {
                return 'after';
            }
        }

        return null;
    }

    /**
     * 模型自己写的那句话：它说的名字改动里都有、也没许诺做不到的能力，才留着当开头；否则一句都不用，
     * 免得「已加自动提醒」这种话又出现在回复里。
     */
    private static function honestLead(string $lead, ChangeDiff $diff, Blueprint $before, bool $hasGaps): string
    {
        $lead = trim($lead);

        if ($lead === '' || $diff->isEmpty() || $hasGaps) {
            return '';
        }

        if (preg_match('/已按方案执行|已按你的要求调整|已按您的要求调整/u', $lead) === 1) {
            return '';
        }

        preg_match_all('/[「『]([^」』]{1,30})[」』]/u', $lead, $m);
        $haystack = $diff->haystack();

        foreach ($m[1] ?? [] as $name) {
            if (mb_strpos($haystack, $name) === false && ! self::existsIn($before, $name)) {
                return '';
            }
        }

        return mb_substr($lead, 0, 200);
    }

    private static function existsIn(Blueprint $blueprint, string $name): bool
    {
        foreach ($blueprint->columns() as $column) {
            if (($column['name'] ?? '') === $name) {
                return true;
            }
        }

        foreach ($blueprint->formColumns() as $column) {
            foreach ($blueprint->fields((string) ($column['key'] ?? '')) as $field) {
                if (($field['label'] ?? '') === $name) {
                    return true;
                }
            }
        }

        return false;
    }
}
