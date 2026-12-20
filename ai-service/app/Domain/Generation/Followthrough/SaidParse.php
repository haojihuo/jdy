<?php

namespace App\Domain\Generation\Followthrough;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\DocRules\RuleTrigger;
use App\Domain\Requirements\RequirementParser;

/**
 * 复测 F17（HK17）：说法识别的模型兜底。
 *
 * 规则先认（ApprovalWish 的门槛、RuleTrigger / ruleIntent 的生成说法）。规则认不出、但句子明显像——
 *  - 审批：点了审批的人、话里有金额，门槛却没认出来（「过一万得站长点头」这类新说法）；
 *  - 生成规则：有「开 / 补 / 出 / 建…一张…单」或「…跟过去 / 带过去」（RuleTrigger::loose）——
 * 才在**已有的追问（需求澄清）调用**里顺带让模型做一次结构化抽取（不单独多调一次模型；没有可疑句子时提示词一个字都不加）。
 * 模型给回的结构化结果换成程序认得的标准说法（「超过 10000 元的要站长审批」「…的，自动生成一张返工单，把…带过去」），
 * 只在后面这些地方替换原话里的那一句：审批补档（NamedApprovals）、生成规则（DocRuleStage）、完成回复（Followthrough）、能力匹配（FitService）。
 * 客户的原话（intent_text）本身不改。模型也抽不出（kind = none 或没给）：审批判「认不准」、生成规则照实问客户，不假装做到、不静默漏掉。
 *
 * 成本：只在有可疑句子时，追问调用的输入多约 250–400 token、输出多约 60–150 token（≈0.3–0.8 点，按 deepseek-chat 计；上限 6 句）。
 */
final class SaidParse
{
    public const KEY = 'said_parse';

    private const MAX = 6;

    /** 说不清是数的哪一边 */
    private const FUZZY = '/[0-9一二两三四五六七八九十百千万]\s*(?:块|元|块钱)?\s*(?:上下|左右|前后|出头|附近)|(?:差不多|大概|大约|约莫|估计)\s*[0-9一二两三四五六七八九十百千万]/u';

    /**
     * 规则认不准、要模型帮着抽的句子。
     *
     * @return list<array{said: string, kind: string}>
     */
    public static function suspects(string $intent): array
    {
        $out = [];
        $seen = [];
        foreach (ApprovalWish::wishes($intent) as $w) {
            if (($w['tier_unsure'] ?? false) === true) {
                $said = trim((string) $w['said']);
                if ($said !== '' && ! isset($seen[$said])) {
                    $seen[$said] = true;
                    $out[] = ['said' => $said, 'kind' => 'approval'];
                }
            }
        }
        foreach (preg_split('/[。；;！!？?\n]+/u', $intent) ?: [] as $sentence) {
            $sentence = trim($sentence);
            if ($sentence === '' || mb_strlen($sentence) > 120 || isset($seen[$sentence])) {
                continue;
            }
            if (RuleTrigger::loose($sentence) && ! RequirementParser::ruleIntent(str_replace(['，', ','], '', $sentence))) {
                $seen[$sentence] = true;
                $out[] = ['said' => $sentence, 'kind' => 'rule'];
            }
        }

        return array_slice($out, 0, self::MAX);
    }

    /** 追问调用的 user 提示词末尾加的一段；没有可疑句子时是空串（提示词不变） */
    public static function promptSection(string $intent): string
    {
        $suspects = self::suspects($intent);
        if ($suspects === []) {
            return '';
        }
        $lines = [];
        foreach ($suspects as $i => $s) {
            $lines[] = ($i + 1).'. 「'.$s['said'].'」';
        }

        return "\n\n【顺带一件事：下面几句程序没认准】\n".implode("\n", $lines)."\n"
            .'这几句可能是「按金额分档的审批」或「一张单做完后生成另一张」。请在输出 JSON 顶层多加一个字段 said_parse（数组，每句一项），只按客户原话抽，客户没说的不要补，认不准就给 kind="none"，不要猜：'."\n"
            .'{"said":"原句（一字不改）","kind":"approval|rule|none","form":"审批的是哪张单（客户的叫法）","tiers":[{"op":"gt|gte|lt|lte","number":10000,"unit":"元","role":"站长"}],'
            .'"from":"来源单（客户的叫法）","condition":"什么情况下生成（客户原话，如「质检不合格」）","to":"要生成的单","carry":["要带过去的项"]}'."\n"
            .'op：超过 = gt，达到 / 满 = gte，低于 = lt，不超过 / 以内 = lte；「过一万」= gt 10000。'
            .'客户没说清是数的哪一边（「三千上下」「一万左右」「差不多五千」「大几千」「小几百」「三五千」）就给 kind="none"，我们回头问他。';
    }

    /**
     * 追问调用的结果里取出 said_parse，整理成干净的结构（存进蓝本）。
     *
     * @return list<array<string, mixed>>
     */
    public static function normalize(mixed $raw, string $intent): array
    {
        if (! is_array($raw)) {
            return [];
        }
        $asked = array_column(self::suspects($intent), 'said');
        $out = [];
        foreach (array_slice(array_values(array_filter($raw, 'is_array')), 0, self::MAX) as $r) {
            $said = trim((string) ($r['said'] ?? ''));
            $kind = (string) ($r['kind'] ?? 'none');
            // 只认问过的那几句（模型自己多抽的不要），而且原句要真在客户的话里
            if ($said === '' || ! in_array($said, $asked, true) || ! str_contains($intent, $said)) {
                continue;
            }
            $item = ['said' => $said, 'kind' => in_array($kind, ['approval', 'rule'], true) ? $kind : 'none'];
            if ($item['kind'] === 'approval') {
                $tiers = [];
                foreach (array_slice(array_values(array_filter((array) ($r['tiers'] ?? []), 'is_array')), 0, 4) as $t) {
                    $op = (string) ($t['op'] ?? '');
                    $n = is_numeric($t['number'] ?? null) ? (float) $t['number'] : null;
                    $role = self::clean((string) ($t['role'] ?? ''), 12);
                    // 角色要像审批的人，数要在原话里说得通（防模型编数）
                    if (in_array($op, ['gt', 'gte', 'lt', 'lte'], true) && $n !== null && $n > 0 && ApprovalWish::isRole($role) && str_contains($said, mb_substr($role, -2))) {
                        $tiers[] = ['op' => $op, 'number' => $n, 'unit' => self::clean((string) ($t['unit'] ?? ''), 4), 'role' => $role];
                    }
                }
                if ($tiers === []) {
                    $item['kind'] = 'none';
                } else {
                    $item['form'] = self::clean((string) ($r['form'] ?? ''), 20);
                    $item['tiers'] = $tiers;
                }
            } elseif ($item['kind'] === 'rule') {
                $to = self::clean((string) ($r['to'] ?? ''), 20);
                if ($to === '' || ! str_contains($said, mb_substr($to, 0, 2))) {
                    $item['kind'] = 'none';
                } else {
                    $item['from'] = self::clean((string) ($r['from'] ?? ''), 20);
                    $item['condition'] = self::clean((string) ($r['condition'] ?? ''), 30);
                    $item['to'] = $to;
                    $item['carry'] = array_values(array_filter(array_map(static fn ($c): string => self::clean((string) $c, 12), array_slice((array) ($r['carry'] ?? []), 0, 8)), static fn (string $c): bool => mb_strlen($c) >= 2 && str_contains($said, $c)));
                }
            }
            $out[] = $item;
        }

        return $out;
    }

    /** 程序认得的标准说法；认不出的返回 null */
    public static function canonical(array $item): ?string
    {
        // 客户没说清是哪一边（「三千上下」「一万左右」）：模型猜了也不用，回头问客户
        // 复测 F18（原则 P1）：「大几千」「小几百」「三五千」「五千多」也说不清边界
        if (($item['kind'] ?? '') === 'approval' && (preg_match(self::FUZZY, (string) ($item['said'] ?? '')) === 1 || ApprovalWish::vague((string) ($item['said'] ?? '')))) {
            return null;
        }
        if (($item['kind'] ?? '') === 'approval' && ($item['tiers'] ?? []) !== []) {
            $parts = [];
            foreach ((array) $item['tiers'] as $t) {
                $word = match ((string) $t['op']) {
                    'gt' => '超过',
                    'gte' => '达到',
                    'lt' => '低于',
                    default => '不超过',
                };
                $unit = (string) ($t['unit'] ?? '');
                $parts[] = $word.ApprovalWish::fmt((float) $t['number']).($unit !== '' ? $unit : '元').'的要'.$t['role'].'审批';
            }

            return (string) ($item['form'] ?? '').implode('，', $parts);
        }
        if (($item['kind'] ?? '') === 'rule' && (string) ($item['to'] ?? '') !== '') {
            $carry = (array) ($item['carry'] ?? []);

            return (string) ($item['from'] ?? '').(string) ($item['condition'] ?? '').'的，自动生成一张'.$item['to']
                .($carry !== [] ? '，把'.implode('和', $carry).'带过去' : '');
        }

        return null;
    }

    /**
     * 给审批补档 / 生成规则 / 完成回复 / 能力匹配用的「原话」：模型抽准了的那几句换成标准说法，其余一字不动。
     */
    public static function intent(string $intent, Blueprint $bp): string
    {
        $intent = self::answeredTiers($intent, $bp);
        $items = $bp->get(self::KEY);
        if (! is_array($items) || $items === []) {
            return $intent;
        }
        foreach ($items as $item) {
            if (! is_array($item) || ($c = self::canonical($item)) === null) {
                continue;
            }
            $said = (string) ($item['said'] ?? '');
            if ($said !== '' && str_contains($intent, $said)) {
                $intent = str_replace($said, $c, $intent);
            }
        }

        return $intent;
    }

    /**
     * 复测 F18（原则 P1）：门槛没认准的那句（「洗护用品采购大几千的要店长审批」），客户已经在追问卡上选了边界
     * （「洗护用品采购单从多少金额开始需要店长审批？」→「超过三千元店长审批」）：按他选的那句认（「洗护用品采购超过三千元店长审批」）。
     * 只认题目 / 选项里说到了这张单（单据名的两个字）、点了同一个人、给出了「数值 + 方向」（或明说「所有…都要」）的那一题。
     */
    public static function answeredTiers(string $intent, Blueprint $bp): string
    {
        $answers = $bp->answers();
        $picked = [];
        foreach ($bp->questions() as $q) {
            $chosen = array_map('strval', (array) ($answers[(string) ($q['key'] ?? '')] ?? []));
            foreach (is_array($q['options'] ?? null) ? $q['options'] : [] as $o) {
                if (in_array((string) ($o['key'] ?? ''), $chosen, true) && trim((string) ($o['label'] ?? '')) !== '') {
                    $picked[] = [(string) ($q['title'] ?? ''), trim((string) $o['label'])];
                }
            }
            foreach ($chosen as $v) {
                if (str_starts_with($v, 'custom:')) {
                    $picked[] = [(string) ($q['title'] ?? ''), trim(mb_substr($v, 7))];
                }
            }
        }
        if ($picked === []) {
            return $intent;
        }
        foreach (ApprovalWish::wishes($intent) as $w) {
            if (($w['tier_unsure'] ?? false) !== true) {
                continue;
            }
            $said = (string) $w['said'];
            $prefix = (string) preg_replace('/^.*[，,]/u', '', (string) (preg_split(ApprovalWish::VAGUE, $said)[0] ?? ''));
            $prefix = (string) preg_replace('/[0-9一二两三四五六七八九十百千万]+\s*(?:块钱|块|元)?$/u', '', $prefix);
            $bigrams = [];
            $chars = mb_str_split((string) preg_replace('/[^\x{4e00}-\x{9fa5}]/u', '', $prefix));
            for ($i = 0; $i + 1 < count($chars); $i++) {
                $bigrams[] = $chars[$i].$chars[$i + 1];
            }
            foreach ($picked as [$title, $label]) {
                $about = array_filter($bigrams, static fn (string $b): bool => str_contains($title.$label, $b)) !== [];
                if (! $about || mb_strlen($prefix) < 2) {
                    continue;
                }
                $clear = ApprovalWish::wishes($prefix.$label);
                $ok = $clear !== [] && array_filter($clear, static fn (array $c): bool => ($c['tier_unsure'] ?? false) === true) === []
                    && array_intersect((array) $clear[0]['roles'], (array) $w['roles']) !== [];
                if ($ok && str_contains($intent, $said)) {
                    $intent = str_replace($said, $prefix.$label, $intent);
                    break;
                }
            }
        }

        // 复测 F19（HK19 · G-A1 / B-G1 / B-L1）：上面按整句拼的路子对不上时（「大单子得老板点头」没说金额——判的是分档不全，不是认不准；
        // 「几千块的小单子前台主管批了就行」卡上选的是「超过1万元由院长审批，1万元及以下由前台主管审批」），
        // 按人认：卡上选的那句拆成小句，哪一小句给同一个人定了「数值 + 方向」，就把客户这句换成那一小句。
        // 只认这一句所在的整句里已经在说分档（有别的带金额的审批要求，或这句本身认不准门槛），而且卡上的题目 / 答案说到了这张单（两个字对得上）
        $pieces = [];
        foreach ($picked as [$title, $label]) {
            foreach (preg_split('/[，,；;。]/u', $label) ?: [] as $piece) {
                $piece = trim((string) preg_replace('/^[^：:]*[：:]/u', '', trim($piece)));
                $cw = $piece !== '' ? ApprovalWish::wishes($piece) : [];
                if (count($cw) === 1 && $cw[0]['number'] !== null && ($cw[0]['tier_unsure'] ?? false) !== true && $cw[0]['roles'] !== []) {
                    $pieces[] = ['about' => $title.$label, 'text' => $piece, 'roles' => (array) $cw[0]['roles'], 'op' => (string) $cw[0]['op'], 'number' => (float) $cw[0]['number']];
                }
            }
        }
        if ($pieces !== []) {
            foreach (preg_split('/[。；;！!？?\n]+/u', $intent) ?: [] as $sentence) {
                $ws = ApprovalWish::wishes($sentence);
                $tiered = array_filter($ws, static fn (array $w): bool => $w['number'] !== null && ($w['tier_unsure'] ?? false) !== true) !== [];
                $chars = mb_str_split((string) preg_replace('/[^\x{4e00}-\x{9fa5}]/u', '', $sentence));
                foreach ($ws as $w) {
                    $unsure = ($w['tier_unsure'] ?? false) === true;
                    $bare = ! $unsure && $w['number'] === null && $tiered;
                    // 复测 F20（HK20 · G-4）：原话「过了五位数老板批」（> 10000），卡上选的是「五位数及以上老板批」（≥ 10000）——
                    // 同一个人、同一个数、同一个方向，只差等号：按卡上选的（客户后来点的）配，卡、流程、表单公式统一
                    $edge = ! $unsure && ! $bare && $w['number'] !== null && in_array((string) $w['op'], ['gt', 'gte', 'lt', 'lte'], true);
                    if ((! $unsure && ! $bare && ! $edge) || ! str_contains($intent, (string) $w['said'])) {
                        continue;
                    }
                    foreach ($pieces as $p) {
                        if ($edge && ! (abs($p['number'] - (float) $w['number']) < 0.0001 && $p['op'] !== (string) $w['op']
                            && in_array($p['op'], ['gt', 'gte'], true) === in_array((string) $w['op'], ['gt', 'gte'], true))) {
                            continue;
                        }
                        $about = false;
                        for ($i = 0; $i + 1 < count($chars) && ! $about; $i++) {
                            $bg = $chars[$i].$chars[$i + 1];
                            // 复测 F22：「长审」（店长审）这种半个人名 + 审字的也不算说到了这张单（「八千以内（含八千）店长审」被错套到洗护采购上）
                            $about = ! in_array($bg, array_map('strval', (array) $w['roles']), true) && str_contains($p['about'], $bg)
                                && preg_match('/审|批|签|万|千|以内|以上|超过|老板|单子|金额/u', $bg) !== 1;
                        }
                        if ($about && array_intersect($p['roles'], (array) $w['roles']) !== []) {
                            // 只换那一小句里说人和门槛的那段（逗号后面的），前半句主语留着
                            $said = (string) $w['said'];
                            $tail = (string) preg_replace('/^.*[，,]/u', '', $said);
                            $subject = $edge && ! str_contains($p['text'], (string) ($w['subject'] ?? '')) ? (string) ($w['subject'] ?? '') : '';
                            $intent = str_replace($said, mb_substr($said, 0, mb_strlen($said) - mb_strlen($tail)).$subject.$p['text'], $intent);
                            break;
                        }
                    }
                }
            }
        }

        return $intent;
    }

    /**
     * 完成回复里照实说：哪几句是按模型的理解做的（不是程序认准的），不对让客户直接改。
     */
    public static function appendReadings(string $text, Blueprint $bp): string
    {
        $lines = [];
        foreach ((array) $bp->get(self::KEY, []) as $item) {
            if (is_array($item) && ($c = self::canonical($item)) !== null) {
                $lines[] = '- 「'.(string) $item['said'].'」→ 按「'.$c.'」做的';
            }
        }
        if ($lines === []) {
            return $text;
        }

        return rtrim($text)."\n\n这几句我没完全认准，是按下面的理解做的，不对的话直接跟我说：\n".implode("\n", $lines);
    }

    /** 模型看过、判定不是审批 / 生成规则的那一句 */
    public static function judgedNone(Blueprint $bp, string $sentence): bool
    {
        foreach ((array) $bp->get(self::KEY, []) as $item) {
            if (is_array($item) && ($item['kind'] ?? '') === 'none' && (string) ($item['said'] ?? '') !== '' && str_contains($sentence, (string) $item['said'])) {
                return true;
            }
        }

        return false;
    }

    private static function clean(string $s, int $max): string
    {
        return mb_substr(trim((string) preg_replace('/[「」“”"\'\s]+/u', '', $s)), 0, $max);
    }
}
