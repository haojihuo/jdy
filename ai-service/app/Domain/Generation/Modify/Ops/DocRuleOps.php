<?php

namespace App\Domain\Generation\Modify\Ops;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\DocRules\DocRules;
use App\Domain\Generation\DocRules\DocRuleWish;
use App\Domain\Generation\Modify\BlueprintPatcher;
use App\Domain\Generation\Modify\PatchRejectedException;

/**
 * R2 单据生成规则（平台「表单 → 生成规则」）：对话里加、改、删「一张单做完自动生成另一张」。
 *  - set_doc_rule：「整改完了自动生成复查单」「把巡检单的门店和问题描述带过去」「只有不合格的才生成」；
 *    同一对单据已经有规则就在它上面改（只改说到的那几样），没有就新建；其余同名 / 同义的项自动对上。
 *  - remove_doc_rule：「不要自动生成复查单了」。
 * 落到字段上的那一套在 DocRules\DocRuleWish；补丁器改完以后统一由 DocRules::settle 对齐。
 */
final class DocRuleOps
{
    public const OPS = ['set_doc_rule', 'remove_doc_rule'];

    /** F5（HK5 H5）：生成规则里没带成的项（进「没做到的」） */
    public const SKIPPED = 'modify.doc_rule_skipped';

    /** 写进 ModifyOps 输出格式的那一段 */
    public const SPEC = <<<'SPEC'
    // ---- 单据生成规则（R2：一张单做完自动生成另一张，平台「表单 → 生成规则」）----
    // 「整改完了自动生成复查单」「巡检不合格自动出整改单」「采购审批通过生成入库单」：formKey 是来源单据，to 是要生成的单据（key 或名字）
    //   when：approved 来源审批通过后自动（默认）| rejected 审批被退回后自动 | manual 在来源列表上勾选后点「生成」
    //         平台只在审批流程结束时自动生成：来源不走审批时程序会改成 manual 并照实告诉用户，不用为此先 convert_to_flow，除非用户要求
    //   only_if：只在满足条件时生成，field 用来源主表的项，选项值照抄选项：[{ "field": "巡检结果", "op": "eq", "value": "不合格" }]
    //            op：eq / ne / empty / not_empty，数字还有 gt / gte / lt / lte；给空数组 [] 表示去掉条件
    //            几条条件之间是「并且」。同一项「是 A 或 B 都算」：给这一项写几条 eq，程序会改写成平台能执行的「其中之一」；说明时写「是 A 或 B」，不要写成「是 A 并且是 B」
    //   carry：要带过去的项（其余同名 / 同义的项程序自动对上，不用一一列）：{ "from": "来源项", "to": "目标项" }；只写 from 表示目标里同名那一项（目标没有会照来源的类型新建）；
    //          { "to": "整改状态", "value": "待整改" } 填固定值；{ "to": "下发时间", "now": true } 填生成时间；from 写来源的明细名 = 整张明细带过去
    //          （目标没有同样的明细时程序照来源的列新建一张，不用先 add_subform）
    //   类型要对得上：选择数据 / 成员 / 部门只能带进同类型的项（选择数据还要指向同一张单据），带不进手填文字；
    //          对不上的那一项、或来源明细里的一项（没写 per_row）程序会跳过并照实告诉用户，其余照配，所以不要乱配对凑数
    //          目标那一项是手填文字、来源是选择数据时：同一批 ops 里先 update_field（set: type=select_data、relation.targetFormKey 指向同一张单据）把目标改过来，再 carry
    //   no_carry：目标里不要自动带的项名；per_row："明细名" 表示来源明细每一行生成一张（如每个不合格项一张整改单），false 取消
    //   submit："draft" 生成草稿由收到的人补完再提交（默认）| "submit" 直接提交（目标必填项都要有来源）
    //   writeback：生成后（on: generated）或目标审批通过 / 退回后（on: approved / rejected）改来源单据的项：[{ "field": "整改进度", "value": "已下发", "on": "generated" }]，value 可写 "@now" 或 { "from": "目标项" }
    //   平台要求生成出来的单据必填项都有值：程序会先给默认值（当天、来源的负责人 / 发起人、状态「待…」、表单默认值）；
    //   还缺的会告诉用户。用户说了从哪带、填什么就写进 carry；用户亲口说「××可以先空着 / 不用必填」才写 allow_blank: ["××"]（把目标的必填改成选填），
    //   不要自己加 allow_blank
    //   只改说到的那几样：已有的规则只写要改的键
    { "op": "set_doc_rule", "formKey": "frm_inspect", "to": "整改单", "when": "approved", "only_if": [ { "field": "巡检结果", "op": "eq", "value": "不合格" } ], "carry": [ { "from": "门店名称" }, { "from": "检查项目明细" } ] },
    // 「不要自动生成复查单了」：formKey 来源，to 目标
    { "op": "remove_doc_rule", "formKey": "frm_rectify", "to": "复查单" },
SPEC;

    public static function apply(BlueprintPatcher $p, Blueprint $blueprint, string $name, array $op): Blueprint
    {
        return match ($name) {
            'set_doc_rule' => self::set($p, $blueprint, $op),
            'remove_doc_rule' => self::remove($p, $blueprint, $op),
        };
    }

    private static function set(BlueprintPatcher $p, Blueprint $blueprint, array $op): Blueprint
    {
        [$source, $column] = $p->opsRequireForm($blueprint, $op);
        $target = self::target($blueprint, $op, $source);
        $existing = DocRules::between($blueprint, $source, $target);
        $rule = DocRules::normalize($blueprint, $existing ?? [
            'source' => $source,
            'target' => $target,
            'trigger' => DocRules::isFlow($blueprint, $source) ? 'approved' : 'manual',
            'wanted_auto' => true,
            // 默认生成草稿：要人写的必填项留给收到草稿的人补齐再提交（客户说「直接提交」才 submit）
            'submit_mode' => 'draft',
            'origin' => 'chat',
            'reason' => '对话里要求的',
        ]);

        $addField = static function (Blueprint $bp, string $formKey, array $spec) use ($p): array {
            [$fields, $added] = $p->opsAddFields($bp->fields($formKey), [$spec]);

            return [$p->opsPutFields($bp, $formKey, $fields), $added[0]];
        };

        [$blueprint, $rule, $notes, $skipped] = DocRuleWish::apply($blueprint, $rule, $op, $addField);
        $rule['origin'] = $existing !== null ? $rule['origin'] : 'chat';
        $rule['__touched'] = true;

        $rules = DocRules::all($blueprint);
        $replaced = false;
        foreach ($rules as $i => $one) {
            if (($one['source'] ?? '') === $source && ($one['target'] ?? '') === $target) {
                $rules[$i] = $rule;
                $replaced = true;
            }
        }
        if (! $replaced) {
            $rules[] = $rule;
        }

        foreach ($notes as $note) {
            $p->opsNote('info', 'modify.doc_rule', $note);
        }
        foreach ($skipped as $note) {
            $p->opsNote('warning', self::SKIPPED, $note);
        }
        $p->opsNote('info', 'modify.doc_rule_set', ($existing === null ? '加了自动生成单据：' : '改了自动生成单据：').DocRules::formName($blueprint, $source).' → '.DocRules::formName($blueprint, $target).'。');

        return DocRules::put($blueprint, $rules);
    }

    private static function remove(BlueprintPatcher $p, Blueprint $blueprint, array $op): Blueprint
    {
        $key = trim((string) ($op['key'] ?? ''));
        $rules = DocRules::all($blueprint);

        if ($key === '') {
            [$source] = $p->opsRequireForm($blueprint, $op);
            $toRef = trim((string) ($op['to'] ?? ''));
            $target = $toRef === '' ? '' : self::target($blueprint, $op, $source);
            $hit = array_values(array_filter($rules, static fn (array $r): bool => ($r['source'] ?? '') === $source && ($target === '' || ($r['target'] ?? '') === $target)));
            if ($hit === []) {
                throw PatchRejectedException::of(
                    '「'.DocRules::formName($blueprint, $source).'」没有自动生成'.($target !== '' ? '「'.DocRules::formName($blueprint, $target).'」' : '别的单据').'的规则，不用删。',
                    self::listHint($blueprint),
                );
            }
            if (count($hit) > 1) {
                throw PatchRejectedException::of('「'.DocRules::formName($blueprint, $source).'」会自动生成好几张单据，要删哪一条？', '写上 to（要生成的那张单据）。'.self::listHint($blueprint));
            }
            $key = (string) ($hit[0]['key'] ?? '');
        }

        $left = array_values(array_filter($rules, static fn (array $r): bool => ($r['key'] ?? '') !== $key));
        if (count($left) === count($rules)) {
            throw PatchRejectedException::of('没有这条自动生成规则。', self::listHint($blueprint));
        }
        $gone = array_values(array_filter($rules, static fn (array $r): bool => ($r['key'] ?? '') === $key))[0];
        $p->opsNote('info', 'modify.doc_rule_removed', '去掉了自动生成单据：'.DocRules::formName($blueprint, (string) $gone['source']).' → '.DocRules::formName($blueprint, (string) $gone['target']).'。');

        return DocRules::put($blueprint, $left);
    }

    /** 目标单据：key 或名字（一字不差或去掉空格标点后一样） */
    private static function target(Blueprint $blueprint, array $op, string $source): string
    {
        $ref = \App\Support\Text::trim((string) ($op['to'] ?? $op['targetFormKey'] ?? ''), " 「」\"'");
        if ($ref === '') {
            throw PatchRejectedException::of('set_doc_rule 没说要生成哪张单据。', 'to 写要生成的单据（key 或名字）。');
        }
        if ($blueprint->isFormColumn($ref)) {
            $key = $ref;
        } else {
            $key = '';
            foreach ($blueprint->formColumns() as $column) {
                if (DocRules::same((string) ($column['name'] ?? ''), $ref)) {
                    $key = (string) $column['key'];
                    break;
                }
            }
        }
        if ($key === '') {
            throw PatchRejectedException::of(
                "系统里没有「{$ref}」这张单据。",
                '要生成一张新单据就先 add_form 建它（同一批里写在前面）；现有单据：'.implode('、', array_map(static fn (array $c): string => (string) $c['name'], array_slice($blueprint->formColumns(), 0, 30))).'。',
            );
        }
        if ($key === $source) {
            throw PatchRejectedException::of('来源单据和要生成的单据是同一张。', '自动生成要在两张不同的单据之间。');
        }

        return $key;
    }

    private static function listHint(Blueprint $blueprint): string
    {
        $lines = array_map(static fn (array $r): string => ($r['source'] ?? '').' → '.($r['target'] ?? ''), DocRules::all($blueprint));

        return $lines === [] ? '系统里现在没有自动生成单据的规则。' : '现有的：'.implode('；', $lines).'。';
    }
}
