<?php

namespace App\Domain\Generation\Modify;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\DocRules\DocRules;

/**
 * 复测 M4（会话 40）：客户说过「不要审批流程」，又要「X 不合格自动生成 Y」。
 * 平台只在审批结束时自动出单，模型就爱新建一张要审批的「确认单」来凑全自动，还标成推荐 —— 违背客户原话。
 *
 * 这里在方案试应用之前把它改回来（不靠模型听话）：
 *  - 拿掉为凑自动新建的要审批单据（add_form flow_form）以及挂在它上面的字段、版式、生成规则；
 *  - 主方案换成草稿生成规则：来源 X → 目标 Y，在 X 的列表上勾选（可一次勾多张）后点生成，生成的是草稿；
 *    规则已经有了就照实说已经有了（不出空方案）；
 *  - 问题里「要，新建确认单（推荐）」这类选项拿掉；要审批的路子只在说明里作为不推荐的备选提一句。
 * 客户这次自己说了要加审批 / 确认单，或答题时选了要，就不动。
 */
final class NoApprovalWish
{
    private const SAID = '/(?:不要|不用|别|无需|不需要|不走|去掉|免)(?:搞|弄|走|加|设)?(?:任何|什么)?(?:审批|审核)(?:流程|流)?/u';

    private const ASKS_APPROVAL = '/(?<![不别无免])(?:要|加|新建|建|增加|添加)(?:一?[张个道])?(?:要审批的|审批的?|走审批的?)?(?:确认单|复核单|审批(?:流程)?|审核)/u';

    public static function said(string $text): bool
    {
        return preg_match(self::SAID, $text) === 1;
    }

    /**
     * @param  string  $history  客户以前说过的（建系统时的原话、对话里锁定的要求）
     * @param  string  $now  这一次说的（指令 + 补充意见）
     * @param  array<string, string>  $answers  答过的题
     * @param  array<string, mixed>  $json  模型给的方案
     * @return array<string, mixed>
     */
    public static function hold(Blueprint $current, string $history, string $now, array $answers, array $json): array
    {
        if (! self::said($history."\n".$now) || self::asksApproval($now, $answers)) {
            return $json;
        }

        $ops = is_array($json['ops'] ?? null) ? array_values(array_filter($json['ops'], 'is_array')) : [];
        $newFlows = [];

        foreach ($ops as $op) {
            $key = (string) ($op['key'] ?? $op['formKey'] ?? '');
            if (($op['op'] ?? '') === 'add_form' && ($op['nodeType'] ?? '') === 'flow_form' && $key !== '' && ! $current->isFormColumn($key)) {
                $newFlows[$key] = trim((string) ($op['name'] ?? ''));
            }
        }

        $ruleFrom = array_flip(array_map(
            static fn (array $o): string => (string) ($o['formKey'] ?? ''),
            array_filter($ops, static fn (array $o): bool => ($o['op'] ?? '') === 'set_doc_rule'),
        ));
        // 只管「为了自动出单才建」的那种：新建的审批单据上挂着生成规则
        $newFlows = array_intersect_key($newFlows, $ruleFrom);

        if ($newFlows === []) {
            return $json;
        }

        $kept = [];
        $rules = [];
        $labels = [];

        foreach ($ops as $op) {
            $form = (string) ($op['formKey'] ?? '');
            $key = (string) ($op['key'] ?? '');

            if (($op['op'] ?? '') === 'add_form' && isset($newFlows[$key])) {
                continue;
            }
            if (isset($newFlows[$form])) {
                if (($op['op'] ?? '') === 'add_field' && is_array($op['field'] ?? null)) {
                    $labels[$form][(string) ($op['field']['key'] ?? '')] = $op['field'];
                }
                if (($op['op'] ?? '') === 'set_doc_rule') {
                    $rules[] = $op;
                }

                continue;
            }
            $kept[] = $op;
        }

        $done = [];
        $existing = [];

        foreach ($rules as $rule) {
            $target = trim((string) ($rule['to'] ?? $rule['targetFormKey'] ?? ''), ' ');
            $source = self::sourceOf($current, $labels[(string) $rule['formKey']] ?? []);

            if ($source === null || ! $current->isFormColumn($target)) {
                continue;
            }
            if (self::hasRule($current, $source, $target)) {
                $existing[] = DocRules::formName($current, $source).' → '.DocRules::formName($current, $target);

                continue;
            }

            $conditions = [];
            foreach (is_array($rule['only_if'] ?? null) ? $rule['only_if'] : [] as $c) {
                $label = trim((string) (($labels[(string) $rule['formKey']][(string) ($c['field'] ?? '')] ?? [])['label'] ?? ''));
                if (is_array($c) && $label !== '' && self::fieldByLabel($current, $source, $label) !== null) {
                    $conditions[] = ['field' => $label] + $c;
                }
            }

            $kept[] = array_filter([
                'op' => 'set_doc_rule',
                'formKey' => $source,
                'to' => $target,
                'when' => 'manual',
                'submit' => 'draft',
                'only_if' => $conditions === [] ? null : $conditions,
            ], static fn ($v): bool => $v !== null);
            $done[] = DocRules::formName($current, $source).' → '.DocRules::formName($current, $target);
        }

        $flowNames = implode('」「', array_filter($newFlows));
        $other = '要全自动只能另建一张要审批的「'.($flowNames !== '' ? $flowNames : '确认单').'」（平台只在审批结束时自动出单），这和您说过的「不要审批」相反，不推荐；真要的话跟我说「加一张要审批的确认单」。';

        if ($kept === [] && $existing !== []) {
            return [
                'nothing_doable' => true,
                'ops' => [],
                'analysis' => sprintf(
                    '您说过不要审批流程，所以不新建要审批的单据。「%s」的生成规则已经有了：在来源单据的列表上勾选（可以一次勾多张）后点「生成」，生成的是草稿，补齐了再提交。%s',
                    implode('」「', $existing),
                    $other,
                ),
            ];
        }

        $json['ops'] = $kept;
        $json['questions'] = array_values(array_filter(
            is_array($json['questions'] ?? null) ? $json['questions'] : [],
            static fn ($q): bool => ! is_array($q) || ! self::offersApproval($q, $newFlows),
        ));
        $items = array_values(array_filter(
            is_array($json['plan']['items'] ?? null) ? $json['plan']['items'] : [],
            static fn ($i): bool => is_array($i) && ! self::mentions(($i['title'] ?? '').($i['detail'] ?? ''), $newFlows) && ! preg_match('/审批通过|确认通过/u', (string) (($i['title'] ?? '').($i['detail'] ?? ''))),
        ));
        foreach ($done as $pair) {
            $items[] = ['title' => '按草稿生成规则出单：'.$pair, 'detail' => '不加审批：在来源单据列表上勾选（可一次勾多张）后点「生成」，生成的是草稿，补齐了再提交。'];
        }
        $json['plan'] = ['summary' => $done !== [] ? '不加审批，用草稿生成规则：'.implode('、', $done).'。' : (string) ($json['plan']['summary'] ?? '')] + (is_array($json['plan'] ?? null) ? $json['plan'] : []);
        $json['plan']['items'] = $items;
        $json['analysis'] = trim('您说过不要审批流程，所以主方案不新建要审批的单据，用草稿生成规则：在来源单据列表上勾选（可一次勾多张）后点「生成」，生成的是草稿。'.$other."\n\n".self::withoutFlowPitch(is_string($json['analysis'] ?? null) ? $json['analysis'] : '', $newFlows));

        return $json;
    }

    /** 这次自己说了要加审批 / 确认单，或者答题时挑了要的那一项 */
    private static function asksApproval(string $now, array $answers): bool
    {
        if (preg_match(self::ASKS_APPROVAL, $now) === 1 && ! self::said($now)) {
            return true;
        }

        foreach ($answers as $answer) {
            $a = is_array($answer) ? implode('、', array_map('strval', $answer)) : (string) $answer;
            if (preg_match('/^\s*要/u', $a) === 1 && preg_match('/审批|确认单|复核单/u', $a) === 1) {
                return true;
            }
        }

        return false;
    }

    /** 新建的审批单据上那个「选一条来源记录」的关联字段指向谁，谁就是原来的来源 */
    private static function sourceOf(Blueprint $current, array $fields): ?string
    {
        foreach ($fields as $field) {
            $ref = (string) (($field['relation'] ?? [])['targetFormKey'] ?? '');
            if ($ref !== '' && $current->isFormColumn($ref)) {
                return $ref;
            }
        }

        return null;
    }

    private static function hasRule(Blueprint $current, string $source, string $target): bool
    {
        foreach (DocRules::all($current) as $rule) {
            if ((string) ($rule['source'] ?? '') === $source && (string) ($rule['target'] ?? '') === $target) {
                return true;
            }
        }

        return false;
    }

    private static function fieldByLabel(Blueprint $current, string $form, string $label): ?array
    {
        foreach ($current->fields($form) as $f) {
            if (trim((string) ($f['label'] ?? '')) === $label) {
                return $f;
            }
        }

        return null;
    }

    private static function offersApproval(array $q, array $newFlows): bool
    {
        $text = (string) ($q['text'] ?? '').implode('', array_map(static fn ($o): string => is_array($o) ? (string) ($o['text'] ?? $o['label'] ?? '') : (string) $o, is_array($q['options'] ?? null) ? $q['options'] : []));

        return self::mentions($text, $newFlows) || preg_match('/新建.{0,8}(确认单|复核单|审批)/u', $text) === 1;
    }

    private static function mentions(string $text, array $newFlows): bool
    {
        foreach ($newFlows as $name) {
            if ($name !== '' && str_contains($text, $name)) {
                return true;
            }
        }

        return false;
    }

    /** 模型说明里推销确认单的那几句去掉，其余（现状、限制）留着 */
    private static function withoutFlowPitch(string $analysis, array $newFlows): string
    {
        $parts = preg_split('/(?<=[。！？])/u', $analysis) ?: [$analysis];

        return trim(implode('', array_filter($parts, static fn (string $s): bool => ! self::mentions($s, $newFlows) && preg_match('/替代办法|新建一张要审批/u', $s) !== 1)));
    }
}
