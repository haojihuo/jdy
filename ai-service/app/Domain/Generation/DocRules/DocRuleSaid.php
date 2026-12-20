<?php

namespace App\Domain\Generation\DocRules;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Modify\CapabilityGaps;

/**
 * 客户原话里的「X 完了自动生成 Y」：认出是哪两张单据。
 * 对话修改时模型没给 set_doc_rule 的兜底（ModifyService），计划模式的原型连线也用它。
 */
final class DocRuleSaid
{
    /**
     * 原话要了自动生成、这次改完却没有对应规则时，补的 set_doc_rule（认不出两张单据就不补）。
     *
     * @return list<array<string, mixed>>
     */
    public static function missingOps(Blueprint $after, string $said): array
    {
        if (trim($said) === '' || ! in_array(CapabilityGaps::AUTO_CREATE, CapabilityGaps::requested($said, CapabilityGaps::names($after)), true)) {
            return [];
        }
        $forms = [];
        foreach ($after->formColumns() as $c) {
            $forms[(string) $c['key']] = (string) ($c['name'] ?? '');
        }
        $clause = CapabilityGaps::clause(CapabilityGaps::AUTO_CREATE, $said, array_values($forms));
        [$from, $to] = $clause !== null ? self::ends($clause, $forms) : [null, null];

        if ($from === null || $to === null || DocRules::between($after, $from, $to) !== null) {
            return [];
        }

        return [['op' => 'set_doc_rule', 'formKey' => $from, 'to' => $to, 'when' => 'approved', 'because' => '用户原话：'.$clause]];
    }

    /**
     * 「整改完了自动生成复查单」：生成的那张（「生成」之后点到的单据名）、从哪张来（之前点到的，「整改」算整改单）。
     *
     * @param  array<string, string>  $forms  key => 名字
     * @return array{0: ?string, 1: ?string}
     */
    public static function ends(string $clause, array $forms): array
    {
        if (preg_match('/(生成|新建|新开|创建|产生|建|开|出|转)/u', $clause, $m, PREG_OFFSET_CAPTURE) !== 1) {
            return [null, null];
        }
        $cut = mb_strlen(substr($clause, 0, $m[0][1]));
        $head = mb_substr($clause, 0, $cut);
        $tail = mb_substr($clause, $cut);
        $to = null;
        $from = null;
        // 长名字先认（「隐患整改验收单」先于「整改单」）
        uasort($forms, static fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));
        // 复测 F19（HK19 · S-A5）：全名先认、谁在「开 / 生成」后面最靠前认谁；全名都没有才按简称认，简称要像单据名
        // （「施工项目」里的「施工」不是「施工单」——以前长度相同的「施工单」排在「返工单」前面，「开一张返工单，把车牌号和施工项目」认成了施工单）
        $best = null;
        foreach ($forms as $key => $name) {
            $at = $name !== '' ? mb_strpos($tail, $name) : false;
            if ($at !== false && ($best === null || $at < $best[1])) {
                $best = [(string) $key, $at];
            }
        }
        if ($best === null) {
            foreach ($forms as $key => $name) {
                $short = DocRuleFields::stem($name);
                if (mb_strlen($short) < 2) {
                    continue;
                }
                $at = preg_match('/'.preg_quote($short, '/').'(?:单|表|记录)|^.{0,6}?'.preg_quote($short, '/').'/u', $tail, $mm, PREG_OFFSET_CAPTURE) === 1 ? mb_strlen(substr($tail, 0, (int) $mm[0][1])) : false;
                if ($at !== false && ($best === null || $at < $best[1])) {
                    $best = [(string) $key, $at];
                }
            }
        }
        $to = $best[0] ?? null;
        foreach ($forms as $key => $name) {
            if ((string) $key === $to || $name === '') {
                continue;
            }
            $short = (string) preg_replace('/(单据|单|表)$/u', '', $name);
            if (mb_strpos($head, $name) !== false || (mb_strlen($short) >= 2 && mb_strpos($head, $short) !== false)) {
                $from = (string) $key;
                break;
            }
        }

        return [$from, $to];
    }
}
