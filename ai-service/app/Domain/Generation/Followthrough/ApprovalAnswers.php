<?php

namespace App\Domain\Generation\Followthrough;

use App\Domain\Generation\Blueprint\Blueprint;

/**
 * 复测 F5 · G4：追问卡里采纳了「需要设备主管确认后维修单才算完成」，生成的审批第一步却是维修工本人。
 *
 * 只在把握很大时由程序改对：答案点了一个角色（XX主管 / 经理 / 负责人…）+ 审批单据上正好有一个叫这个名字的人员项
 * + 审批步骤里没有一步用到它 + 第一步本来就是「按表单里的人员项」审批 → 把第一步的审批人换成这一项、步骤名改成「XX确认」。
 * 其余情况不动，由 Followthrough 在生成回复里照实说。
 */
final class ApprovalAnswers
{
    /**
     * 采纳了的答案里点到的审批角色。
     *
     * @param  list<string>  $answers
     * @return list<array{role: string, said: string}>
     */
    public static function roles(array $answers): array
    {
        // 复测 F11 · 阻塞②：不再靠固定词表（「门店店长」「财务经理签批」抽不出、「部门经理和财务主管」抽成「理和财务主管」），
        // 改用通用职务后缀 + 边界词，见 ApprovalWish
        return ApprovalWish::roles($answers);
    }

    /** 审批流里有没有一步是这个角色（步骤名、按人员项的项名） */
    public static function covered(array $flow, string $role): bool
    {
        // 复测 F11：分支里的步骤也算（「超过3000元走门店店长」那一步在条件分支里）
        foreach (ApprovalWish::approvalNodes(is_array($flow['flow']['nodes'] ?? null) ? $flow['flow']['nodes'] : []) as $node) {
            $label = (string) ($node['approver']['memberFieldLabel'] ?? '');
            if (str_contains((string) ($node['name'] ?? ''), $role) || ($label !== '' && str_contains($label, $role))) {
                return true;
            }
        }

        return false;
    }

    /** 答案说的是哪张要审批的单据：只有一张就是它；多张时按名字在题目 / 答案里出现的认 */
    public static function flowFor(Blueprint $bp, array $flows, string $said): ?int
    {
        if (count($flows) === 1) {
            return array_key_first($flows);
        }
        $hit = [];
        foreach ($flows as $i => $flow) {
            $name = (string) ($flow['form_name'] ?? ($bp->findColumn((string) ($flow['__columnKey'] ?? ''))['name'] ?? ''));
            $stem = (string) preg_replace('/(单据|单|表|记录)$/u', '', $name);
            foreach ([$name, $stem, ...(preg_split('/与|和|及/u', $stem) ?: [])] as $v) {
                if (mb_strlen($v) >= 2 && str_contains($said, $v)) {
                    $hit[$i] = true;
                    break;
                }
            }
        }

        return count($hit) === 1 ? array_key_first($hit) : null;
    }

    /**
     * @param  list<array<string, mixed>>  $flows  ArtifactsService 展开好的审批流
     * @param  list<string>  $answers  采纳了的答案（题目：答案）
     * @return array{flows: list<array<string, mixed>>, fixed: list<string>}
     */
    public static function apply(Blueprint $bp, array $flows, array $answers): array
    {
        $fixed = [];
        foreach (self::roles($answers) as ['role' => $role, 'said' => $said]) {
            $i = self::flowFor($bp, $flows, $said);
            if ($i === null || self::covered($flows[$i], $role)) {
                continue;
            }
            $key = (string) ($flows[$i]['__columnKey'] ?? '');
            $people = array_values(array_filter($bp->fields($key), static fn (array $f): bool => in_array((string) ($f['type'] ?? ''), ['member_picker', 'member_multi'], true) && str_contains((string) ($f['label'] ?? ''), $role)));
            $first = $flows[$i]['flow']['nodes'][0] ?? null;
            if (count($people) !== 1 || ! is_array($first) || ($first['approver']['mode'] ?? '') !== 'memberField') {
                continue;
            }
            $field = $people[0];
            $was = (string) ($first['approver']['memberFieldLabel'] ?? '');
            $flows[$i]['flow']['nodes'][0]['approver']['memberFieldId'] = (string) $field['id'];
            $flows[$i]['flow']['nodes'][0]['approver']['memberFieldLabel'] = (string) $field['label'];
            $flows[$i]['flow']['nodes'][0]['approver']['memberFieldMulti'] = ($field['type'] ?? '') === 'member_multi';
            $flows[$i]['flow']['nodes'][0]['name'] = $role.'确认';
            if (isset($flows[$i]['params']) && is_array($flows[$i]['params']) && ($flows[$i]['params']['approverMode'] ?? '') === 'memberField') {
                $flows[$i]['params']['memberFieldKey'] = (string) ($field['code'] ?? $flows[$i]['params']['memberFieldKey'] ?? '');
            }
            $fixed[] = '按您选的「'.mb_substr($said, 0, 30).'」，「'.($flows[$i]['form_name'] ?? '').'」第一步审批改成表单里的「'.$field['label'].'」确认'.($was !== '' ? '（原来是「'.$was.'」）' : '').'。';
        }

        return ['flows' => $flows, 'fixed' => $fixed];
    }
}
