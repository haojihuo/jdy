<?php

namespace App\Domain\Generation\Followthrough;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\DocRules\DocRuleAnswers;
use App\Domain\Generation\DocRules\DocRuleCarry;
use App\Domain\Generation\DocRules\DocRules;

/**
 * 复测 F5 · G4：生成完了对一遍账 —— 客户原话里明确要的、追问卡里采纳了的，哪些这次没做到，照实写进生成回复。
 *
 * 只核对能从蓝图上看出来的几类：自动生成单据、审批要谁确认、要看的「X 率」、到期提醒。做到了不说，没做到的一条一句话 + 怎么跟我说。
 * 和 H3 的「如实」一个口径：不能只报「已生成 8 张、可以发布了」，让客户以为都做了。
 */
final class Followthrough
{
    /** 「X 率」里这些太泛，不当成要看的指标 */
    private const RATE_STOP = ['效率', '频率', '概率', '税率', '汇率', '利率', '比率', '费率'];

    /**
     * 追问卡里采纳了的答案（客户自己选的和按推荐代填的都算：代填的也是他点了「按推荐答案」认下的）。
     *
     * @return list<string>
     */
    public static function adopted(Blueprint $bp): array
    {
        $answers = $bp->answers();
        $out = [];

        foreach ($bp->questions() as $q) {
            $picked = array_map('strval', (array) ($answers[(string) ($q['key'] ?? '')] ?? []));
            foreach (is_array($q['options'] ?? null) ? $q['options'] : [] as $o) {
                if (in_array((string) ($o['key'] ?? ''), $picked, true) && trim((string) ($o['label'] ?? '')) !== '') {
                    $out[] = trim((string) $o['label']);
                }
            }
            foreach ($picked as $v) {
                if (str_starts_with($v, 'custom:')) {
                    $out[] = trim(mb_substr($v, 7));
                }
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * 没做到的，一条一句话。
     *
     * @return list<string>
     */
    public static function unmet(string $intent, Blueprint $bp): array
    {
        $adopted = self::adopted($bp);
        $out = [];

        // 1. 自动生成单据
        // 复测 F14（HK14 · B1 / 一般）：先看已有规则里有没有这一对——有就是配了（手动的照实说「要勾选后生成」）；
        // 只认出了目标单、而去这张目标单的规则只有一条，也算这条；同一张目标单只说一次（原话、追问答案各说一遍的不再列两遍）
        $spoken = [];
        // 复测 F18（HK18 · S-B1）：两头单据都认出来了的那几句规则——它们的小句不再拿去对「目录裁掉的表」（「客户说花蔫了的」不是在说「客户档案」）
        $ruleSentences = [];
        foreach (DocRuleAnswers::wishes($bp, [$intent, ...$adopted]) as $wish) {
            if ($wish['from'] !== null && $wish['to'] !== null) {
                $ruleSentences[] = (string) ($wish['sentence'] ?? $wish['said']);
            }
        }
        foreach (DocRuleAnswers::wishes($bp, [$intent, ...$adopted]) as $wish) {
            $rule = $wish['from'] !== null && $wish['to'] !== null ? DocRules::between($bp, $wish['from'], $wish['to']) : null;
            if ($rule === null && $wish['to'] !== null) {
                $into = array_values(array_filter(DocRules::all($bp), static fn (array $r): bool => (string) ($r['target'] ?? '') === $wish['to']));
                $rule = count($into) === 1 ? $into[0] : null;
            }
            $slot = $wish['to'] ?? ('?'.$wish['said']);
            if (isset($spoken[$slot])) {
                continue;
            }
            $spoken[$slot] = true;
            // 复测 F18（原则 P2）：话里有条件小句、规则却没条件（或者因为条件对不上没建）——照实说「条件没认准，先没配」，问清条件
            // 复测 F21（HK21 · S4）：条件小句认不出、但话里有来源单的选项值的，已有的无条件规则同样判没配好
            if ($wish['from'] !== null && $wish['to'] !== null
                && ($rule === null
                    ? \App\Domain\Generation\DocRules\RuleCondition::phrase((string) $wish['said']) !== null && \App\Domain\Generation\DocRules\RuleCondition::unmappable($bp, $wish['from'], (string) $wish['said'])
                    : \App\Domain\Generation\DocRules\RuleCondition::lacking($rule, (string) $wish['said'], $bp))) {
                $out[] = $rule === null
                    ? \App\Domain\Generation\DocRules\RuleCondition::line($bp, $wish['from'], $wish['to'], (string) $wish['said'])
                    : '「'.mb_substr((string) $wish['said'], 0, 40).'」：这条规则配上了，但生成条件「'.\App\Domain\Generation\DocRules\RuleCondition::condText((string) $wish['said']).'」没配上，现在勾哪张'.DocRules::formName($bp, (string) $rule['source']).'都能生成。请跟我说清楚条件，我来补上。';

                continue;
            }
            // 复测 F20（HK20 · S-3）：客户说了几个值（「中评或差评」），条件只配了其中一部分——不算做到，照实说
            if ($rule !== null && $wish['from'] !== null && ($left = \App\Domain\Generation\DocRules\RuleCondition::uncovered($bp, $rule, (string) $wish['said'])) !== null) {
                $ph = \App\Domain\Generation\DocRules\RuleCondition::condText((string) $wish['said']);
                // 复测 F21（HK21 · S3）：话里只说了一个值、配的却是别的值——不是「盖住一部分」，照实说配错了
                if (count(\App\Domain\Generation\DocRules\RuleCondition::valuesIn($bp, (string) $rule['source'], $ph)) === 1) {
                    $out[] = '「'.mb_substr((string) $wish['said'], 0, 40).'」：生成条件配成了「'.\App\Domain\Generation\DocRules\RuleCondition::shown($bp, $rule).'」，和您说的「'.implode('」「', $left).'」对不上，'
                        .'这条先按没配好算。请跟我说一声，我按「'.$ph.'」改过来。';

                    continue;
                }
                $out[] = '「'.mb_substr((string) $wish['said'], 0, 40).'」：您说的是「'.$ph.'」，几种情况都要生成，现在的生成条件只盖住了一部分，「'.implode('」「', $left).'」的'
                    .DocRules::formName($bp, (string) $rule['source']).'不会生成'.DocRules::formName($bp, (string) $rule['target']).'，这条先按没配好算。请跟我说一声，我把这几种都配上。';

                continue;
            }
            // 复测 F19（HK19 · S-A2，原则 P2）：条件配上了，但只是字面沾边（「赶上取衣等待久」配成「取衣状态 = 已取衣」），几乎每张都会生成——不算做到，照实说并给近似项
            if ($rule !== null && $wish['from'] !== null && \App\Domain\Generation\DocRules\RuleCondition::literalOnly($bp, $rule, (string) $wish['said'])) {
                $ph = (string) \App\Domain\Generation\DocRules\RuleCondition::phrase((string) $wish['said']);
                $near = \App\Domain\Generation\DocRules\RuleCondition::near($bp, (string) $rule['source'], $ph);
                $out[] = '「'.mb_substr((string) $wish['said'], 0, 40).'」：生成条件配成了「'.\App\Domain\Generation\DocRules\RuleCondition::shown($bp, $rule).'」，只是字面上沾边，和您说的「'.$ph.'」不是一回事，这样几乎每张'
                    .DocRules::formName($bp, (string) $rule['source']).'都会生成。这条先按没配好算'.($near !== [] ? '；'.implode('、', $near).'意思接近，是不是指这个？' : '。')
                    .'请跟我说清楚条件，我来改。';

                continue;
            }
            if ($rule !== null) {
                // 复测 F15（HK15 · S-B2）：客户点名要带的项逐项核——没带上的照实说（以前只说「已配上」）
                $miss = DocRuleCarry::missing($bp, $rule, DocRuleCarry::named((string) ($wish['sentence'] ?? $wish['said'])));
                if ($miss !== []) {
                    $dstName = DocRules::formName($bp, (string) $rule['target']);
                    $srcName = DocRules::formName($bp, (string) $rule['source']);
                    $fixable = array_values(array_filter($miss, static fn (array $m): bool => ! $m['back'] && ! ($m['approver'] ?? false) && ! ($m['detail'] ?? false) && ! ($m['options'] ?? false) && ! ($m['nosrc'] ?? false) && ! ($m['typed'] ?? false)));
                    $out[] = '「'.mb_substr((string) ($wish['sentence'] ?? $wish['said']), 0, 50).'」：'.implode('；', array_map(static fn (array $m): string => '「'.$m['name'].'」没带进'.$dstName
                        // 复测 F22（HK22 · S2）：审批人员项有意不带值，说清原因
                        .(($m['approver'] ?? false) ? '的「'.$m['near'].'」（这一项是'.$dstName.'的审批人，生成时不带值——带了会变成申请人自己审自己、提交就通过；由提交'.$dstName.'的人选）'
                        : (($m['options'] ?? false) ? '的「'.$m['near'].'」（两边选项不一样，平台按选项对应着带，对不上；要带的话跟我说「把'.$dstName.'的'.$m['near'].'选项改成和'.$srcName.'一样」）'
                            : (($m['detail'] ?? false) ? '（「'.$m['name'].'」在'.$srcName.'的明细里，一张单有好几行，按整张单生成时带不过去；要每行出一张的话跟我说「按明细每行生成一张'.$dstName.'」）'
                            : ($m['back'] ? '的「'.$m['near'].'」（这一项是选回'.$srcName.'的，平台生成时填不了；生成的单子在「上查下查」里能看到来源）'
                            : (($m['nosrc'] ?? false) ? ($m['near'] !== null ? '的「'.$m['near'].'」' : '').((($m['src_near'] ?? []) !== [])
                                // 复测 F18（HK18 · G-A4）：来源上有近似项，指出来问是不是它
                                ? '（'.$srcName.'上没有叫「'.$m['name'].'」的项，有「'.implode('」「', (array) $m['src_near']).'」，名字不一样没自动对上；是这一项的话跟我说「'.$dstName.'的'.($m['near'] ?? $m['name']).'从'.$srcName.'的'.((array) $m['src_near'])[0].'带」）'
                                : '（'.$srcName.'上没有「'.$m['name'].'」这一项，没东西可带）')
                            : (($m['typed'] ?? false) ? '的「'.$m['near'].'」（两边填法不一样，比如一边手填文字、一边是选择，平台带不过去；要带的话跟我说「把'.$dstName.'的'.$m['near'].'改成和'.$srcName.'一样的填法」）'
                            : ($m['near'] !== null ? '的「'.$m['near'].'」'.(DocRules::same((string) $m['near'], (string) $m['name']) ? '（这次没自动对上）' : '（名字不一样，这次没自动对上）') : '（'.$dstName.'里没有对应的一项）'))))))), $miss))
                        .'。生成后这几项要手填'
                        .($fixable !== [] ? '；要带的话跟我说「'.$dstName.'的'.($fixable[0]['near'] ?? $fixable[0]['name']).'从'.$srcName.'的'.$fixable[0]['name'].'带」' : '').'。';
                }
                // 复测 F16（HK16 · B-G2）：必填、本该从来源带的项没带上（「关联寄养单」），草稿模式平台不拦，要照实说
                $named = array_column($miss, 'name');
                $req = array_values(array_filter(DocRuleCarry::requiredUncarried($bp, $rule), static fn (array $r): bool => ! in_array($r['name'], $named, true)));
                if ($req !== []) {
                    $dstName = DocRules::formName($bp, (string) $rule['target']);
                    $srcName = DocRules::formName($bp, (string) $rule['source']);
                    $out[] = '「'.mb_substr((string) ($wish['sentence'] ?? $wish['said']), 0, 40).'」：'.$dstName.'上必填的「'.implode('」「', array_column($req, 'name')).'」这次没带上'
                        .(array_filter($req, static fn (array $r): bool => $r['back']) !== [] ? '（选回'.$srcName.'的那一项平台生成时填不了，生成的单子在「上查下查」里能看到来源）' : '')
                        .'，生成的草稿要收到的人补上才提交得了。';
                }
                // 复测 F22（HK22 · G-5）：其余必填、生成时没有来源的项（原收货单号、冲减金额…）也照实说，免得提交时才发现卡必填
                $approverLabels = array_values(\App\Domain\Generation\Followthrough\ApproverFields::ids($bp, (string) $rule['target']));
                // 只在这句话说了要带东西过去时才列（「把盘点门店和批号带过去」）；没提带什么的句子不翻这本账
                $saysCarry = preg_match('/带过去|带到|带进|带上|带入|带出|带着|一起带|自动带|填过去|抄过去/u', (string) ($wish['sentence'] ?? $wish['said'] ?? '')) === 1;
                $rest = ! $saysCarry ? [] : array_values(array_diff(DocRules::fillLater($bp, $rule), $named, array_column($req, 'name'), $approverLabels, array_map('strval', array_filter(array_column($miss, 'near')))));
                if ($rest !== []) {
                    $dstName = DocRules::formName($bp, (string) $rule['target']);
                    $out[] = '「'.mb_substr((string) ($wish['sentence'] ?? $wish['said']), 0, 40).'」：'.$dstName.'上必填的「'.implode('」「', array_slice($rest, 0, 6)).'」'.(count($rest) > 6 ? '等 '.count($rest).' 项' : '')
                        .'生成时没有来源，草稿里空着，收到的人补上才提交得了'.($approverLabels !== [] ? '；审批人「'.implode('」「', $approverLabels).'」也由他选（不从来源带，免得自己审自己）' : '').'。';
                } elseif ($saysCarry && $approverLabels !== [] && $miss === []) {
                    $dstName = DocRules::formName($bp, (string) $rule['target']);
                    $out[] = '「'.mb_substr((string) ($wish['sentence'] ?? $wish['said']), 0, 40).'」：'.$dstName.'的审批人「'.implode('」「', $approverLabels).'」生成时不带值（带了会变成申请人自己审自己），由提交的人选。';
                }
                // 复测 F16（HK16 · G-A5）：事件 / 计划类日期确实填了生成时刻的，照实说
                $dstFields = \App\Domain\Generation\DocRules\DocRuleFields::byId($bp->fields((string) $rule['target']));
                $nowDates = [];
                foreach ((array) ($rule['mappings'] ?? []) as $m) {
                    $l = (string) ($dstFields[(string) ($m['target'] ?? '')]['label'] ?? '');
                    if (is_array($m) && ($m['source']['kind'] ?? '') === 'now' && $l !== '' && \App\Domain\Generation\DocRules\DocRuleMapper::isEventDate($l)) {
                        $nowDates[] = $l;
                    }
                }
                if ($nowDates !== []) {
                    $out[] = '「'.mb_substr((string) ($wish['sentence'] ?? $wish['said']), 0, 40).'」：生成的单子上「'.implode('」「', $nowDates).'」填的是生成那一刻的时间，不是实际的日子，收到的人要改成实际日期。';
                }
                if (($rule['trigger'] ?? '') === 'manual' && preg_match('/自动/u', $wish['said']) === 1) {
                    $src = DocRules::formName($bp, (string) $rule['source']);
                    $out[] = '「'.mb_substr($wish['said'], 0, 40).'」：已配上（'.$src.' → '.DocRules::formName($bp, (string) $rule['target'])
                        .($rule['conditions'] !== [] ? '，有生成条件' : '').'），但'.$src.'不走审批，平台没法自动触发，目前要在'.$src.'列表上勾选后点「生成」。要自动的话，可以给'.$src.'加一步审批（审批通过就自动生成）。';
                }

                continue;
            }
            $said = mb_substr($wish['said'], 0, 40);
            // 复测 F21（HK21 · G-2）：不是条件的事、是两张单带不过去任何一项——照实说原因
            $blocker = $wish['from'] !== null && $wish['to'] !== null ? \App\Domain\Generation\DocRules\DocRuleInference::blocker($bp, $wish['from'], $wish['to']) : null;
            $out[] = $blocker !== null
                ? '「'.$said.'」：这次没配上自动生成：'.$blocker.'。要配的话跟我说「'.DocRules::formName($bp, $wish['to']).'的 A 从'.DocRules::formName($bp, $wish['from']).'的 B 带」，我来配。'
                : ($wish['from'] !== null && $wish['to'] !== null
                ? (($ph23 = \App\Domain\Generation\DocRules\RuleCondition::phrase((string) $wish['said'])) === null
                    ? '「'.$said.'」：这次没配上自动生成。可以跟我说「'.DocRules::formName($bp, $wish['from'])
                        // 复测 F21（HK21 · G-2）：话里没说条件（「批下来以后要出配送单」），不拿「发现异常」举例
                        .(DocRules::isFlow($bp, (string) $wish['from']) ? '审批通过后' : '提交后')
                        .'，自动生成'.DocRules::formName($bp, $wish['to']).'草稿」，我来配。'
                    // 复测 F23（HK23 · G-4）：话里有条件的，用客户自己的条件举例（不再冒出不相干的「发现异常」）；来源单不走审批的照实说只能手工生成
                    : '「'.$said.'」：这次没配上自动生成。可以跟我说「'.$ph23.'的，'.(DocRules::isFlow($bp, (string) $wish['from']) ? '审批通过后' : '').'生成'.DocRules::formName($bp, $wish['to']).'草稿」，我来配'
                        .(DocRules::isFlow($bp, (string) $wish['from']) ? '。' : '（'.DocRules::formName($bp, $wish['from']).'不走审批，平台没法自动触发，配好后要在'.DocRules::formName($bp, $wish['from']).'列表上勾选后点「生成」）。'))
                : ($wish['to'] !== null
                    // 复测 F17（HK17 · S-B1）：要生成的单有了、来源单在这套系统里对不上（目录里没建那张），照实说缺的是哪一头
                    // 复测 F18（HK18 · G-A1）：理由说准——是这句话里没认出来源单（不一定是系统里没有）；话里有条件小句的，条件也要一起说清楚
                    ? '「'.$said.'」：要生成的「'.DocRules::formName($bp, $wish['to']).'」建了，但这句话里我没认准是从哪张单生成的，这次没配'
                        .(($ph = \App\Domain\Generation\DocRules\RuleCondition::phrase((string) $wish['said'])) !== null ? '（生成条件「'.$ph.'」也要落到那张单的某一项上）' : '')
                        .'。告诉我「X 单里 Y 选 Z 的，自动生成'.DocRules::formName($bp, $wish['to']).'」，X 单还没建的话先说「加上 X 单」，我来配。'
                    : '「'.$said.'」：没认准是从哪张单据生成哪张，这次没配。告诉我「X 提交后自动生成 Y」就能配上。'));
        }

        // 复测 F17（HK17 · S-B1）：像是要「一张单做完生成另一张」、但规则和模型兜底都没认准的句子——照实问，不静默漏掉
        foreach (preg_split('/[。；;！!？?\n]+/u', $intent) ?: [] as $sentence) {
            $sentence = trim($sentence);
            if ($sentence === '' || ! \App\Domain\Generation\DocRules\RuleTrigger::loose($sentence)
                || \App\Domain\Requirements\RequirementParser::ruleIntent(str_replace(['，', ','], '', $sentence))
                || DocRuleAnswers::wishes($bp, [$sentence]) !== [] || SaidParse::judgedNone($bp, $sentence)) {
                continue;
            }
            $out[] = '「'.mb_substr($sentence, 0, 40).'」：这句像是要一张单做完后生成另一张，我没认准是从哪张生成哪张、什么情况下生成，这次没配。'
                .'请跟我说「X 满足什么条件时，自动生成一张 Y，把 A 和 B 带过去」，我来配。';
        }

        // 复测 F20（HK20 · S-4）总兜底：句子里有「生成 / 开 / 出 / 建」+ 目录里某张表的名字，去这张表的规则却没建、上面也没说到——必须列出来，绝不静默
        $formNames = [];
        foreach ($bp->formColumns() as $c) {
            if (trim((string) ($c['name'] ?? '')) !== '') {
                $formNames[(string) $c['key']] = trim((string) $c['name']);
            }
        }
        $toldTargets = [];
        foreach (DocRuleAnswers::wishes($bp, [$intent, ...$adopted]) as $w) {
            if ($w['to'] !== null) {
                $toldTargets[(string) $w['to']] = true;
            }
        }
        foreach (DocRules::all($bp) as $r) {
            $toldTargets[(string) ($r['target'] ?? '')] = true;
        }
        $toldSentences = implode("\n", $out);
        foreach (preg_split('/[。；;！!？?\n]+/u', $intent) ?: [] as $sentence) {
            $sentence = trim($sentence);
            if ($sentence === '' || str_contains($toldSentences, mb_substr($sentence, 0, 40))) {
                continue;
            }
            foreach ($formNames as $key => $name) {
                $alt = \App\Domain\Generation\DocRules\RuleTrigger::nameAlt([$name]);
                // 复测 F22（HK22 · S6，P2 兜底在核对侧）：去这张表的规则已经有、却没条件，话里又有来源单的选项值（「差评的必须生成返洗单」）——
                // 认不认得出规则愿望都要报「条件没配上」，不能因为「已经有这对规则」就不出声
                $bare = null;
                if ($alt !== '' && isset($toldTargets[$key])) {
                    foreach (DocRules::all($bp) as $r) {
                        if ((string) ($r['target'] ?? '') === $key && (array) ($r['conditions'] ?? []) === []
                            && \App\Domain\Generation\DocRules\RuleCondition::valuesIn($bp, (string) ($r['source'] ?? ''), $sentence) !== []) {
                            $bare = $r;
                            break;
                        }
                    }
                }
                if ($alt === '' || (isset($toldTargets[$key]) && $bare === null)
                    || preg_match('/(?:生成|新建|创建|新开|开|出|建|补|派|弄|搞|整|做)\s*(?:一张|一份|一个|一条|张|份|个|条)?\s*'.$alt.'/u', $sentence, $hit, PREG_OFFSET_CAPTURE) !== 1
                    || preg_match('/(?:不用|不要|不需要|无需|先不|不必|别)\s*(?:自动|再|直接)?\s*(?:给|帮)?\s*$/u', substr($sentence, 0, (int) $hit[0][1])) === 1) {
                    continue;
                }
                if ($bare !== null) {
                    $out[] = '「'.mb_substr($sentence, 0, 40).'」：「'.DocRules::formName($bp, (string) $bare['source']).' → '.$name.'」这条规则配上了，但话里的条件没配上，现在勾哪张'
                        .DocRules::formName($bp, (string) $bare['source']).'都能生成'.$name.'。请跟我说清楚条件，我来补上。';
                    $toldTargets[$key] = true;

                    continue;
                }
                $out[] = '「'.mb_substr($sentence, 0, 40).'」：这句里说到要生成「'.$name.'」，这次没有配上自动生成「'.$name.'」的规则。'
                    .'如果是要某张单满足条件后自动生成，请跟我说「X 单里 Y 选 Z 的，自动生成'.$name.'」，我来配；只是手工填'.$name.'的话可以不管这条。';
                $toldTargets[$key] = true;
            }
        }

        // 2. 审批要谁确认、按多少分档
        $flows = array_values($bp->approvalFlows());
        // 复测 F11 · 阻塞②：角色按通用职务后缀认（「门店店长」「财务经理」），金额 / 数量档位（超过 3000 元）也要和审批分支对上；
        // 只有蓝本里确定找不到时才列（认不准的不列，宁可漏判，不冤枉）
        // 复测 F15（HK15 · S-B1）：目录限了表数、把客户点名要的单据放进了「可以继续加」（这次没建）——
        // 那张单上的要求（「退费一万元以内财务主管批」）一条也没做到，要照实说，不能因为认不出单据就不提
        $trimmed = self::trimmedForms($bp, $intent);
        $trimmedSaid = [];
        foreach (ApprovalWish::wishes($intent) as $wish) {
            $c = ApprovalWish::check($bp, $wish, [], false, true);
            $gone = self::trimmedFor($trimmed, (string) $wish['said'].'|'.(string) ($wish['context'] ?? ''));
            if ($gone !== null && self::inRule($ruleSentences, (string) $gone['clause'])) {
                $gone = null;
            }
            if ($gone !== null && $c['status'] !== 'ok') {
                if (! isset($trimmedSaid[$gone['name']])) {
                    $trimmedSaid[$gone['name']] = true;
                    $out[] = self::trimmedLine($gone);
                }

                continue;
            }
            // 复测 F17（HK17 · G-A1）：门槛没认准的不判满足，照实问客户（宁可问，不假装做到，也不静默漏掉）
            if (($c['tier_unsure'] ?? false) === true) {
                $role = (string) (((array) $wish['roles'])[0] ?? '');
                $out[] = '「'.mb_substr((string) $wish['said'], 0, 40).'」：这句里的金额门槛我没认准，审批里的「'.$role.'」这一步还没按金额分档，不能算做到了。'
                    .'请跟我说清楚边界，比如「超过 10000 元要'.$role.'审批，10000 元以内不用'.$role.'」，我按这个配。';

                continue;
            }
            // 复测 F18（原则 P1 后半）：审批人在流程里，但只在按金额分的其中一档，这句没说金额——证明不了说的单子都走到他，照实问
            if (($c['tier_partial'] ?? false) === true) {
                $out[] = '「'.mb_substr((string) $wish['said'], 0, 40).'」：'.$c['why'].'。请跟我说清楚是多少钱以上（或以下）要这一步，比如「超过 '.self::exampleAmount($bp, $c['form'] ?? null).' 元要'.(string) (((array) $wish['roles'])[0] ?? '').'审批」，我按这个配。';

                continue;
            }
            // 复测 F21（HK21 · B-G1）：按金额分档的要求，审批人名字只对上一部分——这一档配没配对核不出来，照实说，不静默
            if ($c['status'] === 'unsure' && ($wish['number'] ?? null) !== null && (string) ($c['why'] ?? '') === '角色名只对上了一部分') {
                $role = (string) (((array) $wish['roles'])[0] ?? '');
                $out[] = '「'.mb_substr((string) $wish['said'], 0, 40).'」：审批人「'.$role.'」和流程里的审批人名字只对上了一部分，这一档配没配对我核不准，先不算做到。'
                    .'请看一眼这一档的审批人，不对的话跟我说「'.ApprovalWish::describe($wish).'」，我按这个改。';

                continue;
            }
            // 复测 F22（HK22 · S1）：主语点的单据认不准是哪张——不拿别的单上的审批顶，照实问
            if ($c['status'] === 'unsure' && ($c['ask_form'] ?? []) !== []) {
                $out[] = '「'.mb_substr((string) $wish['said'], 0, 40).'」：'.$c['why'].'，这条审批要求先不算做到。请跟我说是哪张单，比如「'.((array) $c['ask_form'])[0].'：'.ApprovalWish::describe($wish).'」，我按这个配。';

                continue;
            }
            if ($c['status'] !== 'unmet') {
                continue;
            }
            // 复测 F17：「…就行」这一档多了别人——提示怎么说才对（不是再加一步）
            $out[] = '「'.ApprovalWish::describe($wish).'」：'.$c['why'].'。'.(str_contains((string) $c['why'], '还要过「')
                ? '可以说「'.ApprovalWish::describe($wish).'，不用别人批」，我把多出来的那一步从这一档去掉。'
                // 复测 F23（HK23 · G-8）：只是正好等于门槛的那一张归错了档——提示改边界，不是再加一步
                : (str_contains((string) $c['why'], '走的是另一档')
                    ? '可以说「分档边界改成：'.ApprovalWish::describe($wish).'」，我按这个改。'
                    : self::approvalHint($bp, $wish, $c['form'])));
        }
        foreach ($trimmed as $gone) {
            if (self::inRule($ruleSentences, (string) $gone['clause'])) {
                continue;
            }
            if (! isset($trimmedSaid[$gone['name']])) {
                $trimmedSaid[$gone['name']] = true;
                $out[] = self::trimmedLine($gone);
            }
        }
        foreach (ApprovalAnswers::roles($adopted) as ['role' => $role, 'said' => $said]) {
            $i = ApprovalAnswers::flowFor($bp, $flows, $said);
            if ($i === null || ApprovalAnswers::covered($flows[$i], $role)) {
                continue;
            }
            $steps = array_map(static fn (array $n): string => (string) ($n['name'] ?? ''), $flows[$i]['flow']['nodes'] ?? []);
            $form = (string) ($flows[$i]['form_name'] ?? '');
            $out[] = '「'.mb_substr($said, 0, 30).'」：「'.$form.'」的审批里还没有「'.$role.'」这一步'.($steps !== [] ? '（现在是 '.implode(' → ', $steps).'）' : '').'。可以说「'.$form.'第一步改成'.$role.'确认」。';
        }

        // 3. 要看的「X 率」、到期提醒：在报表、看板、聚合页、表单的项里都找不到
        $haystack = json_encode([$bp->dataFlows(), $bp->dashboards(), $bp->get('aggregate_pages', []), array_map(static fn (array $c): array => array_column($bp->fields((string) $c['key']), 'label'), $bp->formColumns()),
            array_map(static fn (array $c): string => (string) ($c['name'] ?? ''), array_filter($bp->columns(), static fn (array $c): bool => ! in_array($c['node_type'] ?? '', ['group'], true)))], JSON_UNESCAPED_UNICODE) ?: '';
        // 报表 / 看板 / 聚合页的名字（到期预警要落在这里，表单里有个「到期日」不算做了提醒）
        $reports = json_encode([array_map(static fn ($f): string => is_array($f) ? (string) ($f['name'] ?? $f['title'] ?? '') : '', $bp->dataFlows()),
            array_map(static fn (array $c): string => (string) ($c['name'] ?? ''), array_filter($bp->columns(), static fn (array $c): bool => in_array($c['node_type'] ?? '', ['aggregate', 'dashboard'], true))),
            $bp->dashboards()], JSON_UNESCAPED_UNICODE) ?: '';
        $text = implode("\n", [$intent, ...$adopted]);
        $rates = [];
        if (preg_match_all('/[\x{4e00}-\x{9fa5}]{1,6}率/u', $text, $m) > 0) {
            foreach ($m[0] as $term) {
                $term = (string) preg_replace('/^.*(?:的|和|、|看|及|与|算|查|统计)/u', '', $term);
                if (mb_strlen($term) < 3 || in_array(mb_substr($term, -2), self::RATE_STOP, true) || isset($rates[$term])) {
                    continue;
                }
                $rates[$term] = true;
                if (! str_contains($haystack, $term) && ! str_contains($haystack, mb_substr($term, -3)) && ! self::rateCovered($term, $haystack)) {
                    $out[] = '您提到要看「'.$term.'」：这次的报表和看板里还没有这个数。可以说「驾驶舱加一个'.$term.'」，我来加（要有能算它的数据，缺的话我会先说缺什么）。';
                }
            }
        }
        // 复测 F6 · G4：「留样快到期要提醒」—— 要看的是「留样」的到期预警。以前只要整套系统哪里有「到期」两个字（营业执照有效期、计量到期）就算做了
        // 复测 F7 · G4：「快超期要提醒」「超时前提醒」也算
        if (preg_match_all('/([\x{4e00}-\x{9fa5}]{0,6}?)(?:快|将要|即将)?(?:到期|临期|过期|逾期|超期|超时)[^，,。；;]{0,6}(?:提醒|预警|提示|通知)|提醒[^，,。；;]{0,8}(?:到期|保养|校准|送检|超期)/u', $text, $hits, PREG_SET_ORDER) > 0) {
            foreach ($hits as $hit) {
                $subject = trim((string) preg_replace('/^.*(?:的|和|、|要|把|让|在|等)/u', '', (string) ($hit[1] ?? '')));
                // 复测 F13（HK13 一般 6）：「30天内快过期的药要预警」——前面截到的是「天内」（期限，不是那件东西）；东西在后面「过期的药」
                $subject = trim((string) preg_replace('/^(?:\d+|[一二两三四五六七八九十百]+)?\s*(?:个)?(?:天|日|周|个月|月)?(?:内|以内|之内)$|^(?:内|以内|之内)$/u', '', $subject));
                if ($subject === '' && preg_match('/(?:到期|临期|过期|逾期|超期)(?:了)?的([\x{4e00}-\x{9fa5}]{1,6}?)(?:要|就|需要|需|得|请|时|也|都)/u', $hit[0], $after) === 1) {
                    $subject = $after[1];
                }
                // 引原话用整个小句（「30天内快过期的药要预警」），不要截在数字后面
                $quote = trim($hit[0]);
                foreach (preg_split('/[，,。；;\n]/u', $text) ?: [] as $clause) {
                    if (str_contains($clause, $quote)) {
                        $quote = trim($clause);
                        break;
                    }
                }
                // 复测 F13 · 核对层加固（✓ 要锚定）：说不出是什么东西的到期预警，只认报表 / 看板组件的名字里真有预警，
                // 不拿看板 JSON 里随便一个「近效期预警天数」填写项充数
                $warned = $subject !== '' && mb_strlen($subject) >= 2
                    ? self::warnedIn($subject, $reports)
                    : preg_match('/(?:到期|临期|逾期|过期|超期|效期)[^"]{0,10}(?:预警|提醒|清单)|预警/u', self::reportNames($bp)) === 1;
                if (mb_strlen($subject) < 2) {
                    $subject = '';
                }
                // 复测 F11 · 原则③：点了期限（「到期前30天」），预警报表的天数也要对上；报表上确实写着别的天数才算没对上
                if ($warned && $subject !== '' && preg_match('/(?:前|提前)\s*(\d+)\s*天|(\d+)\s*天(?:前|内|以内)/u', $hit[0], $dm) === 1) {
                    $want = (int) (($dm[1] ?? '') !== '' ? $dm[1] : $dm[2]);
                    $windows = self::windows($bp, mb_substr($subject, 0, 2));
                    if ($windows !== [] && ! in_array($want, $windows, true)) {
                        $out[] = '您说「'.trim($hit[0]).'」：「'.$subject.'」的到期预警按 '.implode(' / ', array_unique($windows)).' 天算，不是您说的 '.$want.' 天。可以说「'.$subject.'到期预警改成提前'.$want.'天」。';
                    }
                }
                if (! $warned) {
                    $out[] = '您说「'.mb_substr($quote, 0, 40).'」：这次没有做'.($subject !== '' ? '「'.$subject.'」的' : '').'到期预警。平台不会主动推送提醒；能做的是一张到期预警报表（列出快到期的），放在看板上看。要的话说「加一张'.($subject !== '' ? $subject : '').'到期预警报表」。';
                }
            }
        }

        // 复测 F13（HK13 轻微 12）：「近效期标记」= IF([剩余效期（天）]<30,…)，而「剩余效期（天）」是手填数字——不会随日子变，标记跟着失真。
        // 平台的 TODAY() 只在保存时算一次（TODAY 原则），表单里做不成「每天自动变」；照实说，并指到预警报表
        if (preg_match('/到期|过期|临期|效期/u', $text) === 1) {
            $out = [...$out, ...self::manualDayFlags($bp)];
        }

        // 复测 F8 · G4：「审批要手写签名」—— 审批节点里没开手写签名、表单里也没签名项，照实列出
        // 复测 F11 自测（会话 79）：不跨行（以前把「车主签字后归档\n从客户车」拼成一句）；打印出来在纸上签的不算
        // 复测 F16（HK16 · B-G3）：「两千以下护士长签字就行」是审批（批了就行），不是手写签名——审批语境的签字跳过，找下一处
        $sig = null;
        if (preg_match_all('/[^，,。；;\n]{0,12}(?:手写签名|签名|签字)[^，,。；;\n]{0,8}/u', $text, $sigs) > 0) {
            foreach ($sigs[0] as $one) {
                if (! ApprovalWish::approvalSign($one)) {
                    $sig = [$one];
                    break;
                }
            }
        }
        if ($sig !== null && preg_match('/不需要|不用|无需|不要/u', $sig[0]) !== 1
            && ! \App\Domain\CapabilityFit\FitService::paperSignature($text)) {
            $signed = false;
            foreach ($flows as $flow) {
                foreach ($flow['flow']['nodes'] ?? [] as $node) {
                    $signed = $signed || ($node['signature']['enabled'] ?? false) === true;
                }
            }
            $signed = $signed || preg_match('/签名|签字/u', json_encode(array_map(static fn (array $c): array => array_column($bp->fields((string) $c['key']), 'label'), $bp->formColumns()), JSON_UNESCAPED_UNICODE) ?: '') === 1;
            if (! $signed) {
                $out[] = '「'.mb_substr(trim($sig[0]), 0, 30).'」：审批里还没开手写签名。可以说「X单的审批第一步要手写签名」。';
            }
        }

        // 复测 F8 · G4：「超过 2 天没修好的报修单要提醒客服主管」—— 超时没办完要提醒，也要有那张单子的超时预警报表
        if (preg_match_all('/超过\s*(?:\d+|[一二两三四五六七八九十半]+)\s*(?:个)?(?:天|小时|工作日|日|周)[^，,。；;]{0,10}?(?:没|未|还没|仍未|仍没)[^，,。；;]{0,16}?(?:提醒|通知|预警|催办|催)[^，,。；;]{0,10}/u', $text, $late, PREG_SET_ORDER) > 0) {
            foreach ($late as $hit) {
                $subject = preg_match('/的([\x{4e00}-\x{9fa5}]{2,8}?)(?:要|就|需要|需|得|请)/u', $hit[0], $sm) === 1 ? $sm[1] : '';
                $head = $subject !== '' ? preg_quote(mb_substr($subject, 0, 2), '/') : '';
                $late = $head !== ''
                    ? '/'.$head.'[^"]{0,12}(?:超时|超期|逾期|预警|未完成|未处理|未修|到期)|(?:超时|超期|逾期|预警|未完成|未处理|到期)[^"]{0,12}'.$head.'/u'
                    : '/超时|超期|逾期/u';
                // 只认按日期算的预警报表（数据工厂 / 聚合页 / 看板的名字）；看板里按人手填的「是否超时」筛一下不算「超过 2 天自动出来」
                $names = json_encode([array_map(static fn ($f): string => is_array($f) ? (string) ($f['name'] ?? '') : '', $bp->dataFlows()),
                    array_map(static fn (array $c): string => (string) ($c['name'] ?? ''), array_filter($bp->columns(), static fn (array $c): bool => in_array($c['node_type'] ?? '', ['aggregate', 'dashboard'], true)))], JSON_UNESCAPED_UNICODE) ?: '';
                if (preg_match($late, $names) !== 1) {
                    $widget = preg_match($late, $reports) === 1 ? '（看板里有按「是否超时」筛的明细，但那一项要人手填，不会按天数自动算）' : '';
                    $out[] = '您说「'.mb_substr(trim($hit[0]), 0, 40).'」：这次没有做'.($subject !== '' ? '「'.$subject.'」的' : '').'超时预警'.$widget.'。平台不会主动推送提醒；能做的是一张超时预警报表（按日期自动算、逐条列出超过期限还没办完的），放在看板上看。要的话说「加一张'.$subject.'超时预警报表」。';
                }
            }
        }

        // 复测 F8 · G4：「报修要按小区和故障类型统计」—— 每个维度都要在某张报表 / 看板图里真的按它分组（只能按它筛选不算）
        foreach (self::statWishes($text) as [$said, $dims]) {
            $missing = array_values(array_filter($dims, static fn (string $d): bool => ! self::groupedBy($bp, $d)));
            if ($missing !== []) {
                $out[] = '您说「'.mb_substr($said, 0, 40).'」：这次的报表和看板里还没有按「'.implode('」「', $missing).'」分的统计。可以说「加一张按'.implode('和', $missing).'统计的报表」，我来加。';
            }
        }

        // 复测 F22（HK22 · 审批不可绕过）：生成规则给审批人带值、审批人不必填 / 默认本人、关联带出审批人——照实说，不算做到
        foreach (ApprovalGuard::lines($bp, '', null, true) as $line) {
            $out[] = $line;
        }

        return array_values(array_unique($out));
    }

    /**
     * 复测 F12（会话 82）：「特种设备和压力容器定期检验到期提醒」，目录里明明有「特种设备检验到期预警」，
     * 只拿「容器」两个字去找，就说成「没做容器定期检验的到期预警」。原则①（不冤枉）：
     * 到期 / 预警报表的名字里，和说的事有一样的实词（「检验」「证书」「体检」…）就算做了，认不准也不判没做。
     */
    public static function warnedIn(string $subject, string $reports): bool
    {
        $subject = (string) preg_replace('/[^\x{4e00}-\x{9fa5}A-Za-z0-9]/u', '', $subject);
        if (mb_strlen($subject) < 2) {
            return preg_match('/到期|预警|临期|逾期|过期|超期/u', $reports) === 1;
        }
        $head = preg_quote(mb_substr($subject, 0, 2), '/');
        if (preg_match('/'.$head.'[^"]{0,12}(?:到期|预警|临期|逾期|过期|超期)|(?:到期|预警|临期|逾期|过期|超期)[^"]{0,12}'.$head.'/u', $reports) === 1) {
            return true;
        }
        if (preg_match_all('/"([^"]*(?:到期|预警|临期|逾期|过期|超期)[^"]*)"/u', $reports, $m) < 1) {
            return false;
        }
        $stop = ['定期', '到期', '提醒', '预警', '临期', '逾期', '过期', '超期', '期检', '器定', '快到', '要提', '前提'];
        for ($i = 0; $i + 1 < mb_strlen($subject); $i++) {
            $pair = mb_substr($subject, $i, 2);
            if (in_array($pair, $stop, true)) {
                continue;
            }
            foreach ($m[1] as $name) {
                if (str_contains((string) $name, $pair)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * 名字里带这个词的到期 / 预警报表，筛选里「剩余天数 <= N」的 N（一张报表都读不出天数就返回空：认不准，不核）。
     *
     * @return list<int>
     */
    private static function windows(Blueprint $bp, string $head): array
    {
        $out = [];
        foreach ($bp->dataFlows() as $flow) {
            if (! is_array($flow) || ! str_contains((string) ($flow['name'] ?? ''), $head) || preg_match('/到期|预警|临期|逾期|过期|超期/u', (string) ($flow['name'] ?? '')) !== 1) {
                continue;
            }
            foreach ((array) ($flow['data']['nodes'] ?? []) as $node) {
                if (! is_array($node) || ($node['type'] ?? '') !== 'row_filter') {
                    continue;
                }
                foreach ((array) ($node['config']['row_filter_conditions'] ?? []) as $c) {
                    $name = (string) ($c['fieldName'] ?? $c['fieldCode'] ?? '');
                    if (is_array($c) && preg_match('/剩余|天数|距/u', $name) === 1 && in_array(trim((string) ($c['operator'] ?? '')), ['<=', '<'], true) && is_numeric($c['value'] ?? null)) {
                        $out[] = (int) $c['value'];
                    }
                }
            }
        }

        return $out;
    }

    /**
     * 复测 F15（HK15 · S-B1）：客户第一句里说到、但目录这次没建的单据（表数限制下放进了「可以继续加」的，或目录里去掉了的）。
     * 认法：单据全名出现在原话里；或去掉「申请 / 单 / 表 / 记录 / 登记 / 档案」后的词出现在某一小句里，
     * 而那一小句里没有任何一张已建单据的全名（「教练每次带练要填练车记录」说的是练车记录，不算要「教练档案」）。
     * $stems=false 只认全名（能力匹配表里模型写的需求点用）。
     *
     * @return list<array{name: string, clause: string}>
     */
    public static function trimmedForms(Blueprint $bp, string $intent, bool $stems = true): array
    {
        $existing = [];
        foreach ($bp->formColumns() as $c) {
            $existing[] = (string) ($c['name'] ?? '');
        }
        $names = [];
        foreach ((array) ($bp->get('later') ?? []) as $module) {
            foreach (is_array($module) ? (array) ($module['forms'] ?? []) : [] as $f) {
                if (is_array($f) && trim((string) ($f['name'] ?? '')) !== '') {
                    $names[trim((string) $f['name'])] = 'later';
                }
            }
        }
        foreach ((array) $bp->get('outline_removed', []) as $r) {
            if (is_array($r) && trim((string) ($r['name'] ?? '')) !== '') {
                $names[trim((string) $r['name'])] ??= 'removed';
            }
        }
        $clauses = array_values(array_filter(array_map('trim', preg_split('/[，,。；;！!
]+/u', $intent) ?: []), static fn (string $c): bool => $c !== ''));
        $out = [];
        foreach ($names as $name => $why) {
            if (in_array($name, $existing, true)) {
                continue;
            }
            $stem = (string) preg_replace('/(?:申请单|申请|单据|单|表|记录|登记|档案|台账)$/u', '', $name);
            // 复测 F22（HK22 · S4）：已建的表名只是前面多一个修饰词（「效期盘点单」⊃「盘点单」）——就是这张，不算没建
            $tail = mb_substr($name, mb_strlen($stem));
            if (array_filter($existing, static fn (string $e): bool => $e !== '' && (str_ends_with($e, $name)
                || (mb_strlen($stem) >= 2 && $tail !== '' && str_ends_with($e, $tail) && str_contains(mb_substr($e, 0, mb_strlen($e) - mb_strlen($tail)), $stem)))) !== []) {
                continue;
            }
            foreach ($clauses as $clause) {
                // 复测 F16（HK16 · S-A1）：小句里已经有现存单据的全名（「会员档案记姓名、会员卡类型…」），说的是那张表，
                // 全名、词干两种认法都不算；表名后面紧跟字段后缀的（「会员卡类型」「会员卡编号」）是字段名，不是这张表
                if (array_filter($existing, static fn (string $e): bool => $e !== '' && str_contains($clause, $e)) !== []) {
                    continue;
                }
                $hit = self::mentionsForm($clause, $name)
                    // 目录里客户自己去掉的，只认全名（「司机档案先不要了」之后，「司机每天…」不是要它）
                    // 复测 F18：只按词干认的，这一小句要真在提要求（「我们开了一家宠物美容店」里的「宠物」不是在要「宠物档案」）
                    || ($stems && $why === 'later' && mb_strlen($stem) >= 2 && self::mentionsForm($clause, $stem)
                        && preg_match('/要|得|需|须|想|记|填|管|审|批|签字|签批|生成|开一|补一|统计|提醒|带|加|录|查|看|跟踪|登记/u', $clause) === 1);
                if ($hit) {
                    $out[] = ['name' => $name, 'clause' => $clause, 'why' => $why];
                    break;
                }
            }
        }

        return $out;
    }

    /** 字段名常见后缀：表名后面紧跟这些的，说的是某个字段（「会员卡类型」），不是这张表 */
    public const FIELD_SUFFIX = '类型|类别|种类|分类|编号|编码|号码|单号|卡号|号|日期|时间|时长|名称|名字|状态|金额|余额|数量|次数|天数|等级|级别|有效期|期限|照片|图片|附件|备注|说明|原因|结果|费用|价格|单价';

    /** 复测 F16（HK16 · S-A1）：$word 在小句里作为单据被提到（至少有一处后面不是字段后缀） */
    public static function mentionsForm(string $clause, string $word): bool
    {
        if ($word === '' || ! str_contains($clause, $word)) {
            return false;
        }
        $offset = 0;
        while (($p = mb_strpos($clause, $word, $offset)) !== false) {
            $rest = mb_substr($clause, $p + mb_strlen($word));
            if (preg_match('/^(?:'.self::FIELD_SUFFIX.')/u', $rest) !== 1) {
                return true;
            }
            $offset = $p + 1;
        }

        return false;
    }

    /** @param list<array{name: string, clause: string}> $trimmed */
    private static function trimmedFor(array $trimmed, string $said): ?array
    {
        foreach ($trimmed as $t) {
            foreach (explode('|', $said) as $s) {
                $s = trim($s);
                if ($s !== '' && (str_contains($t['clause'], $s) || str_contains($s, $t['clause']))) {
                    return $t;
                }
            }
        }

        return null;
    }

    /** 复测 F18：这一小句是不是已经认准两头单据的生成规则那句话的一部分 */
    private static function inRule(array $ruleSentences, string $clause): bool
    {
        foreach ($ruleSentences as $s) {
            if ($clause !== '' && str_contains((string) $s, $clause)) {
                return true;
            }
        }

        return false;
    }

    private static function trimmedLine(array $t): string
    {
        $where = ($t['why'] ?? '') === 'removed' ? '目录里去掉了' : '目录限了表数，放进了「可以继续加」';

        return '「'.mb_substr((string) $t['clause'], 0, 40).'」：要用的「'.$t['name'].'」这次没建（'.$where.'），这条要求这次没做到。要的话跟我说「加上'.$t['name'].'」，我再按您说的配。';
    }

    /** 没做到的审批要求，告诉客户怎么一句话补上 */
    private static function approvalHint(Blueprint $bp, array $wish, ?string $form): string
    {
        $name = $form !== null ? (string) ($bp->findColumn($form)['name'] ?? '') : '';
        $role = (string) (($wish['roles'] ?? [])[0] ?? '');
        $tier = ($wish['number'] ?? null) !== null ? ApprovalWish::opWord((string) $wish['op']).ApprovalWish::fmt((float) $wish['number']).(string) $wish['unit'] : '';
        if ($role === '' && $tier === '') {
            return '';
        }

        return '可以说「'.($name !== '' ? $name : 'X单').($tier !== '' ? $tier.'的' : '').'加一步'.($role !== '' ? $role : '审批').'审批」'
            .($role !== '' ? '（单子上会加一个「'.$role.'」人员项，由填单的人选）' : '').'。';
    }

    /**
     * 「按小区和故障类型统计」「按小区、按月汇总」：[原话, 维度]。年月日这类时间维度不核对（趋势图都有）。
     *
     * @return list<array{0: string, 1: list<string>}>
     */
    public static function statWishes(string $text): array
    {
        $out = [];
        $word = '[\x{4e00}-\x{9fa5}]{1,6}?';

        if (preg_match_all('/按\s*('.$word.')((?:\s*(?:和|、|及|与|跟|,|，)\s*(?:按)?\s*'.$word.'){0,3})\s*(?:来|进行|做|分别|都)?\s*(?:统计|分析|汇总|分类统计|出报表|排行|排名)/u', $text, $hits, PREG_SET_ORDER) === 0) {
            return [];
        }
        foreach ($hits as $hit) {
            $dims = [$hit[1], ...(preg_split('/\s*(?:和|、|及|与|跟|,|，)\s*(?:按)?\s*/u', trim((string) $hit[2])) ?: [])];
            // 复测 F13（HK13 阻塞⑤）：「按等级月度统计」「按类型按月统计」「按科室月度统计」——复合维度拆开：时间那一截（月度 / 按月 / 月份…）
            // 和「时间」一样不单独核，剩下的「等级」「类型」「科室」才是要核的维度
            $dims = array_map(static function (string $d): string {
                $d = trim($d);
                for ($i = 0; $i < 3; $i++) {
                    $d = (string) preg_replace('/(?:(?:按|每)?(?:月度|月份|年度|季度|周度|日期|时间)|(?:按|每)(?:月|年|季|周|天|日))$/u', '', $d);
                    $d = (string) preg_replace('/^(?:按|每)?(?:月度|月份|年度|季度|每月|每年|每季|每周|每天)(?:的)?/u', '', $d);
                    $d = (string) preg_replace('/按$/u', '', $d);
                }

                return trim($d);
            }, $dims);
            $dims = array_values(array_unique(array_filter($dims, static fn (string $d): bool => mb_strlen($d) >= 1 && preg_match('/^(?:年|月|季|季度|周|天|日|月份|年度|时间|日期|每月|每天|每周)$/u', $d) !== 1)));
            if ($dims !== []) {
                $out[] = [trim($hit[0]), $dims];
            }
        }

        return $out;
    }

    /** 蓝本里有没有按这个维度分组的统计：看板图（不算筛选、指标卡）的维度，或报表聚合的分组字段 */
    public static function groupedBy(Blueprint $bp, string $dim): bool
    {
        $labels = [];
        foreach ($bp->dashboards() as $board) {
            foreach ((array) ($board['widgets'] ?? []) as $w) {
                if (is_array($w) && ! in_array($w['kind'] ?? '', ['filter', 'metric', 'text'], true) && isset($w['dimension']['label'])) {
                    $labels[] = (string) $w['dimension']['label'];
                }
            }
        }
        foreach ($bp->dataFlows() as $flow) {
            foreach ((array) ($flow['data']['nodes'] ?? []) as $node) {
                if (is_array($node) && ($node['type'] ?? '') === 'aggregate') {
                    foreach ((array) ($node['config']['groupFields'] ?? []) as $g) {
                        $labels[] = (string) ($g['fieldName'] ?? $g['fieldCode'] ?? '');
                    }
                }
            }
        }
        foreach ($labels as $label) {
            if ($label !== '' && (str_contains($label, $dim) || str_contains($dim, $label))) {
                return true;
            }
        }
        // 复测 F13（HK13 阻塞⑤）：报表 / 看板 / 聚合页的名字里完整写着「按等级…统计」「等级分布」，也算有这个维度（认不准不冤枉）
        if (mb_strlen($dim) >= 2) {
            $names = [];
            foreach ($bp->dataFlows() as $flow) {
                $names[] = is_array($flow) ? (string) ($flow['name'] ?? '') : '';
            }
            foreach ($bp->columns() as $c) {
                if (in_array($c['node_type'] ?? '', ['aggregate', 'dashboard', 'report'], true)) {
                    $names[] = (string) ($c['name'] ?? '');
                }
            }
            foreach ($bp->dashboards() as $board) {
                foreach ((array) ($board['widgets'] ?? []) as $w) {
                    $names[] = is_array($w) ? (string) ($w['title'] ?? '') : '';
                }
            }
            // 名字按同样的说法拆维度（「隐患按等级月度统计」→ 等级），或「X分布 / 占比 / 排行」；
            // 「小区按运营状态和所属部门统计」是小区的统计、不是按小区分，不算
            foreach ($names as $n) {
                if ($n === '') {
                    continue;
                }
                foreach (self::statWishes($n) as [, $dims]) {
                    foreach ($dims as $d) {
                        if ($d === $dim || (mb_strlen($d) >= 2 && (str_ends_with($d, $dim) || str_ends_with($dim, $d)))) {
                            return true;
                        }
                    }
                }
                if (preg_match('/'.preg_quote($dim, '/').'(?:分布|占比|排行|排名|对比)/u', $n) === 1) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * 「验收合格率」和已有的「来料批首次接收率」是一回事：合格率 / 接收率 / 通过率 / 达标率 算同一类，
     * 前面的业务词按同一组认（验收 = 来料 = 进料 = 进货 = 入厂 = 收货）。
     */
    private static function rateCovered(string $term, string $haystack): bool
    {
        if (preg_match('/(合格|接收|通过|达标|一次通过|首次接收)率$/u', $term) !== 1) {
            return false;
        }
        $groups = [
            ['验收', '来料', '进料', '进货', '入厂', '收货', '供应商', 'IQC'],
            ['出货', '成品', '终检', '出厂', 'OQC'],
            ['过程', '巡检', '首件', '工序', 'IPQC'],
            ['检验', '质检', '抽检'],
        ];
        $prefix = (string) preg_replace('/(?:一次|首次|批)?(合格|接收|通过|达标)率$/u', '', $term);
        $words = [$prefix];
        foreach ($groups as $g) {
            foreach ($g as $w) {
                if ($prefix !== '' && str_contains($prefix, $w)) {
                    $words = $g;
                    break 2;
                }
            }
        }
        foreach ($words as $w) {
            if ($w !== '' && preg_match('/'.preg_quote($w, '/').'[^"]{0,10}(?:合格|接收|通过|达标)率/u', $haystack) === 1) {
                return true;
            }
        }

        return $prefix === '' && preg_match('/(?:合格|接收|通过|达标)率/u', $haystack) === 1;
    }

    /**
     * 复测 F10 · G4：生成完那一句的「还没做到」、能力匹配摘要、状态行三处用同一份清单——
     * 这次的原话（Followthrough::unmet）+ 能力匹配表里标了「这次还没做」的，按意思去重（措辞不同的同一件事只留一条）。
     *
     * @param  list<string>  $unmet  Followthrough::unmet 列出的
     * @param  list<string>  $pending  能力匹配表里「这次还没做」的那几条（FitService::pendingLinesFrom）
     * @return list<string>
     */
    public static function combined(array $unmet, array $pending): array
    {
        // 复测 F17（会话 97 自检）：门槛没认准、已经在问客户的那个角色，能力匹配表里模型改写过的同一件事（「达到三千元由生产主管审批」）不再列一遍——
        // 客户没那样说过，列出来既重复、又像是替客户定了边界
        $asking = [];
        foreach ($unmet as $line) {
            if (str_contains((string) $line, '金额门槛我没认准') && preg_match('/「([^」]+)」/u', (string) $line, $m) === 1) {
                array_push($asking, ...ApprovalWish::rolesIn($m[1]));
            }
        }
        if ($asking !== []) {
            $pending = array_values(array_filter($pending, static function ($line) use ($asking): bool {
                $head = preg_match('/「([^」]+)」/u', (string) $line, $m) === 1 ? $m[1] : (string) $line;

                return array_intersect(ApprovalWish::rolesIn($head), $asking) === [];
            }));
        }

        return self::dedupe([...$unmet, ...$pending]);
    }

    /**
     * 按意思去重：「配件领用超过500元要车间主管审批」和「配件领用金额超过500元需车间主管审批」是一条。
     * 取每条开头「」里说的那件事，去掉虚词、统一近义说法后比两两的字对重合度；数字不一样的不算同一条。
     *
     * @param  list<string>  $lines
     * @return list<string>
     */
    public static function dedupe(array $lines): array
    {
        $out = [];
        $keys = [];
        foreach ($lines as $line) {
            $line = (string) $line;
            $key = self::gist($line);
            $dup = false;
            foreach ($keys as $k) {
                // 复测 F15（HK15 · S-A1）：意思像还不够——同一单据 + 同一角色 / 同一对象 + 同一档位才是一条。
                // 「不超过五千由车队长审批」和「…超过的要运营总监审批」原话重合多、数字相同，以前被当成一条吞掉了后半句
                if ((self::sameGist($k, $key) || self::sameExpiry($k, $key)) && self::sameFacets($k, $key)) {
                    $dup = true;
                    break;
                }
            }
            if (! $dup) {
                $out[] = $line;
                $keys[] = $key;
            }
        }

        return $out;
    }

    /** @return array{text: string, digits: string} */
    private static function gist(string $line): array
    {
        $point = preg_match('/「([^」]{2,})」/u', $line, $m) === 1 ? $m[1] : $line;
        $point = strtr($point, ['未' => '没', '车辆' => '车', '需要' => '要', '需' => '要', '时候' => '', '金额' => '', '的' => '', '时' => '', '了' => '', '就' => '', '得' => '']);
        $point = (string) preg_replace('/[^\x{4e00}-\x{9fa5}A-Za-z0-9]/u', '', $point);
        preg_match_all('/\d+/', $point, $d);

        return ['text' => $point, 'digits' => implode(',', $d[0])] + self::facets($line);
    }

    /**
     * 复测 F15（HK15 · S-A1）：一条「还没做到」具体说的是谁 / 什么 / 哪一档。
     *  - roles：后面「」里点到的审批角色（「…审批里没有「运营总监」这一步」）；没有就取开头那句原话里的角色；
     *  - tiers：开头那句原话里的金额档位（承接前半句的「超过的」也算，方向取反），如 lte:5000、gt:5000；
     *  - objects：后面「」里点到的其余短名字（单据、填写项），不含数字、建议原话这种长句。
     *
     * @return array{roles: list<string>, tiers: list<string>, objects: list<string>}
     */
    private static function facets(string $line): array
    {
        preg_match_all('/「([^」]{1,})」/u', $line, $m);
        $quoted = $m[1];
        $point = (string) array_shift($quoted);
        $roles = [];
        $objects = [];
        foreach ($quoted as $q) {
            $q = trim($q);
            if (ApprovalWish::isRole($q)) {
                $roles[$q] = true;
            } elseif (mb_strlen($q) >= 2 && mb_strlen($q) <= 12 && preg_match('/[0-9０-９]/u', $q) !== 1) {
                $objects[$q] = true;
            }
        }
        $tiers = [];
        $pointRoles = [];
        try {
            foreach (ApprovalWish::wishes($point) as $w) {
                if (($w['number'] ?? null) !== null) {
                    $tiers[(string) $w['op'].':'.ApprovalWish::fmt((float) $w['number'])] = true;
                }
                foreach ((array) ($w['roles'] ?? []) as $r) {
                    $pointRoles[(string) $r] = true;
                }
            }
        } catch (\Throwable) {
        }
        if ($roles === []) {
            $roles = $pointRoles;
        }
        $keys = static function (array $set): array {
            $k = array_map('strval', array_keys($set));
            sort($k);

            return $k;
        };

        return ['roles' => $keys($roles), 'tiers' => $keys($tiers), 'objects' => $keys($objects)];
    }

    /** 两边都点了角色 / 档位 / 对象的，必须完全一样才算同一件事（一边没点的不拦：原话一条、能力匹配一条照样合并） */
    private static function sameFacets(array $a, array $b): bool
    {
        foreach (['roles', 'tiers', 'objects'] as $f) {
            $x = (array) ($a[$f] ?? []);
            $y = (array) ($b[$f] ?? []);
            if ($x !== [] && $y !== [] && $x !== $y) {
                return false;
            }
        }

        return true;
    }

    /** 复测 F13（HK13 一般 6）：都是「N 天内快到期 / 过期要预警」、天数一样——同一件事（原话一条、能力匹配表一条） */
    private static function sameExpiry(array $a, array $b): bool
    {
        $re = '/(?:到期|过期|临期).*(?:预警|提醒)/u';

        return $a['digits'] !== '' && $a['digits'] === $b['digits'] && preg_match($re, $a['text']) === 1 && preg_match($re, $b['text']) === 1;
    }

    private static function sameGist(array $a, array $b): bool
    {
        if ($a['text'] === $b['text']) {
            return true;
        }
        if ($a['digits'] !== $b['digits']) {
            return false;
        }
        $bi = static function (string $s): array {
            $out = [];
            $n = mb_strlen($s);
            for ($i = 0; $i + 1 < $n; $i++) {
                $out[mb_substr($s, $i, 2)] = true;
            }

            return $out;
        };
        $x = $bi($a['text']);
        $y = $bi($b['text']);
        if ($x === [] || $y === []) {
            return false;
        }
        $common = count(array_intersect_key($x, $y));

        return 2 * $common / (count($x) + count($y)) >= 0.6;
    }

    /** 报表、聚合页、看板和看板组件的名字（JSON 串，每个名字带引号） */
    private static function reportNames(Blueprint $bp): string
    {
        $names = array_map(static fn ($f): string => is_array($f) ? (string) ($f['name'] ?? $f['title'] ?? '') : '', $bp->dataFlows());
        foreach ($bp->columns() as $c) {
            if (in_array($c['node_type'] ?? '', ['aggregate', 'dashboard'], true)) {
                $names[] = (string) ($c['name'] ?? '');
            }
        }
        foreach ($bp->dashboards() as $board) {
            $names[] = (string) ($board['name'] ?? '');
            foreach ((array) ($board['widgets'] ?? []) as $w) {
                $names[] = is_array($w) ? (string) ($w['title'] ?? '') : '';
            }
        }

        return json_encode(array_values(array_filter($names)), JSON_UNESCAPED_UNICODE) ?: '';
    }

    /** @return list<string> 公式引用了手填的「剩余…天」的那几项 */
    public static function manualDayFlags(Blueprint $bp): array
    {
        $out = [];
        foreach ($bp->formColumns() as $c) {
            $fields = $bp->fields((string) ($c['key'] ?? ''));
            $manual = [];
            foreach ($fields as $f) {
                $label = (string) ($f['label'] ?? '');
                if (($f['type'] ?? '') === 'number' && preg_match('/剩余.{0,6}(?:天|日)|剩余天数|距.{0,6}(?:天|日)/u', $label) === 1
                    && \App\Domain\Generation\Modify\FormulaChain::formulaOf($f) === '') {
                    $manual[] = $label;
                }
            }
            foreach ($fields as $f) {
                $formula = \App\Domain\Generation\Modify\FormulaChain::formulaOf($f);
                foreach ($manual as $m) {
                    if ($formula !== '' && str_contains($formula, $m)) {
                        $out[] = '「'.($c['name'] ?? '').'」的「'.($f['label'] ?? '').'」按手填的「'.$m.'」算，不会随日子自动变（平台的 TODAY() 只在保存时算一次）；'
                            .'要看快到期的，用按「有效期 / 到期日」自动算的到期预警报表，可以说「加一张到期预警报表」。';
                        break;
                    }
                }
            }
        }

        return array_values(array_unique($out));
    }

    /** 接在生成回复后面 */
    /**
     * 复测 F14（HK14 · N2）：产物阶段按业务推断出来、没有建的生成规则建议（artifact_notes 里 doc_rules.suggest）。
     *
     * @return list<string>
     */
    public static function suggestions(Blueprint $bp): array
    {
        $out = [];
        foreach ((array) $bp->get('artifact_notes', []) as $n) {
            if (is_array($n) && ($n['code'] ?? '') === 'doc_rules.suggest' && is_string($n['message'] ?? null)) {
                $out[] = $n['message'];
            }
        }

        return array_values(array_unique($out));
    }

    /** 建议单独一段：说清是推断的、没有配，等客户一句话 */
    public static function appendSuggestions(string $reply, Blueprint $bp): string
    {
        $lines = self::suggestions($bp);
        if ($lines === [] || str_contains($reply, '按业务可以再配')) {
            return $reply;
        }

        return rtrim($reply)."\n\n按业务可以再配的自动生成（您没说过，这次没有配，要的话跟我说一句）：\n- ".implode("\n- ", array_slice($lines, 0, 5));
    }

    public static function append(string $reply, array $unmet): string
    {
        // 复测 F6 · G4：同一条回复里只出现一次
        if ($unmet === [] || str_contains($reply, '这次还没做到')) {
            return $reply;
        }

        return rtrim($reply)."\n\n下面这几样您提过或选过，这次还没做到（不影响发布，补上要再跟我说一句）：\n- ".implode("\n- ", array_slice($unmet, 0, 8));
    }
    /** 复测 F19（HK19）：追问示例里的金额用这张单子审批已经分档的那个数（没有就用 10000），不用和客户说的不相干的数 */
    private static function exampleAmount(Blueprint $bp, ?string $form): string
    {
        $walk = static function (array $nodes) use (&$walk): ?float {
            foreach ($nodes as $n) {
                foreach ((array) ($n['branches'] ?? []) as $b) {
                    foreach ((array) ($b['condition']['rules'] ?? []) as $r) {
                        if (is_array($r) && is_numeric($r['value'] ?? null) && (float) $r['value'] >= 100) {
                            return (float) $r['value'];
                        }
                    }
                    if (($v = $walk((array) ($b['children'] ?? []))) !== null) {
                        return $v;
                    }
                }
            }

            return null;
        };
        foreach (array_filter($bp->approvalFlows(), 'is_array') as $c) {
            if ($form !== null && (string) ($c['__columnKey'] ?? $c['form_key'] ?? '') !== $form) {
                continue;
            }
            if (($v = $walk(is_array($c['flow']['nodes'] ?? null) ? $c['flow']['nodes'] : [])) !== null) {
                return rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.');
            }
        }

        return '10000';
    }
}
