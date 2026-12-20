<?php

namespace App\Domain\Generation\Plan;

/**
 * 会失效项（契约 43 · 4.2 invalid[]、4.3）：给每条会失效的边配人话和固定的处理选项。
 *
 * 选项固定三选 drop / manual / keep_source；user 端是审批分支条件、审批人、报表、看板时没有「改成手填」，
 * 审批的换成 retarget（换成按别的项判断 / 换人）。
 */
final class PlanInvalids
{
    public const CHOICES = ['drop', 'manual', 'keep_source', 'retarget'];

    /**
     * @param  list<array{edge: array, cause: array, previous_choice: ?string}>  $raw  PlanDiff 的 invalid
     * @param  callable(string): string  $formName
     * @param  callable(string, string): string  $fieldLabel  (form, fieldId) → 标签
     * @param  array<string, array>  $resolutions  本计划里已经选过的（item_id → {choice, at, by}）
     * @return list<array<string, mixed>>
     */
    public static function build(array $raw, callable $formName, callable $fieldLabel, array $resolutions = []): array
    {
        $out = [];
        foreach ($raw as $item) {
            $edge = $item['edge'];
            $id = 'inv_'.$edge['id'];
            $kind = (string) $edge['kind'];
            $uForm = (string) $edge['user']['form'];
            $uField = $edge['user']['field'] ?? null;
            $userName = $formName($uForm);
            $label = $uField !== null ? $fieldLabel($uForm, (string) $uField) : self::userThing($edge, $userName);
            $sourceThing = $item['cause']['item'] !== null
                ? $formName((string) $item['cause']['form']).'的「'.$fieldLabel((string) $item['cause']['form'], (string) $edge['target']['field']).'」'
                : $formName((string) $item['cause']['form']);
            $who = $uField !== null ? $userName.'的「'.$label.'」' : $label;
            $why = match ($kind) {
                'carry' => '它是从'.$formName((string) $edge['target']['form']).'带过来的，新单子会带不出东西',
                'select_data' => '它是从'.$formName((string) $edge['target']['form']).'里选的，那张单没了就选不了',
                'formula' => '它的自动计算用到了这一项，会算不出来',
                'approval_member' => '审批人是从这一项里取的，会找不到审批的人',
                'approval_condition' => '审批分支是按这一项判断的，会判断不了',
                'data_flow_source', 'data_flow_field' => '这张报表是按它统计的，会统计不出来',
                'dashboard' => '看板上的数字是按它算的，会显示不出来',
                default => '它用到了这一项',
            };
            $verb = $item['cause']['item'] !== null ? (str_contains($item['cause']['text'], '挪走') ? '挪走' : '删了') : '整张删了';

            $text = $sourceThing.$verb.'以后，'.$who.'会失效：'.$why.'。';
            if ($item['previous_choice'] !== null) {
                $text .= '上次选的「'.self::choiceLabel($kind, $item['previous_choice']).'」这版没做到。';
            }

            $res = $resolutions[$id] ?? null;
            $out[] = [
                'id' => $id,
                'form' => $uForm,
                'item' => $uField !== null ? $uForm.':'.$uField : null,
                'label' => $label,
                'edge_kind' => $kind,
                'cause' => ['form' => $item['cause']['form'], 'item' => $item['cause']['item'], 'text' => $item['cause']['text']],
                'text' => $text,
                'options' => self::options($kind, $who, $sourceThing),
                'resolved' => is_array($res) ? ['choice' => (string) ($res['choice'] ?? ''), 'at' => $res['at'] ?? null] : null,
                'previous_choice' => $item['previous_choice'],
                'source' => (string) ($edge['source'] ?? 'blueprint'),
            ];
        }

        return $out;
    }

    /** @return list<array{key: string, label: string, recommended: bool, effect: string}> */
    public static function options(string $kind, string $who, string $source): array
    {
        $o = static fn (string $key, string $label, bool $rec, string $effect): array => compact('key', 'label') + ['recommended' => $rec, 'effect' => $effect];
        $keep = $o('keep_source', $source !== '' ? $source.'不删了' : '源头不删了', false, $source.'保留，两边都不变');

        return match ($kind) {
            'carry' => [
                $o('drop', '一起删掉', true, $who.'也删掉，已带过来的内容不再显示'),
                $o('manual', '留着，改成手填', false, '不再自动带，改成手写，已有内容保留'),
                $keep,
            ],
            'select_data' => [
                $o('drop', '一起删掉', true, $who.'也删掉'),
                $o('manual', '留着，改成手填', false, '不再从那张单里选，改成手写一行字'),
                $keep,
            ],
            'formula' => [
                $o('drop', '一起删掉', false, $who.'也删掉'),
                $o('manual', '留着，改成手填', true, '不再自动计算，改成手填，已有内容保留'),
                $keep,
            ],
            'approval_member' => [
                $o('drop', '这一步改成上级审批', true, '审批人不再从单子上取，改由提交人的直属上级审批'),
                $o('retarget', '换成按别的人员项取', false, '从单子上另一个选人的项里取审批人'),
                $keep,
            ],
            'approval_condition' => [
                $o('drop', '去掉这个判断条件', true, '这个分支不再按它判断'),
                $o('retarget', '换成按别的项判断', false, '换成按单子上另一项来分支'),
                $keep,
            ],
            default => [
                $o('drop', '一起删掉', true, $who.'也删掉'),
                $keep,
            ],
        };
    }

    public static function choiceLabel(string $kind, string $choice): string
    {
        if ($choice === 'keep_source') {
            return '源头不删了';
        }
        foreach (self::options($kind, '', '') as $opt) {
            if ($opt['key'] === $choice) {
                return $opt['label'];
            }
        }

        return match ($choice) {
            'keep_source' => '源头不删了',
            'manual' => '改成手填',
            'retarget' => '换成别的',
            default => '一起删掉',
        };
    }

    private static function userThing(array $edge, string $userName): string
    {
        return match ((string) $edge['kind']) {
            'approval_member', 'approval_condition' => $userName.'的审批设置',
            'data_flow_source', 'data_flow_field' => '报表「'.$userName.'」',
            'dashboard' => '看板「'.$userName.'」',
            default => $userName,
        };
    }
}
