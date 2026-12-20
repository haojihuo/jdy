<?php

namespace App\Domain\Generation\DocRules;

use App\Domain\Generation\Blueprint\Blueprint;

/**
 * 蓝图里的一条规则 → docgen-service「新建 / 保存规则」接口要的内容（POST/PUT /api/v1/docgen/rules）。
 *
 * 字段一律用字段 id（蓝图里的 fld_N 原样落库，平台规则也按 id 认）；栏目按地址簿换成平台的 column_id，
 * 系统号就是发布出来的这套系统。蓝图里没有的设置（按规则表匹配、并单）不写：AI 管的规则只用「一条生成一张 / 按明细一行一张」。
 */
final class DocRulePayload
{
    /**
     * @param  array<string, mixed>  $rule
     * @param  array<string, mixed>  $idMap  地址簿（columns：栏目 key → column_id）
     * @return array<string, mixed>|null  栏目还没有平台编号时为 null
     */
    public static function build(Blueprint $bp, array $rule, int $appId, array $idMap): ?array
    {
        $rule = DocRules::normalize($bp, $rule);
        // 复测 F22（HK22 · S2，审批不可绕过）：写进平台前最后一道——往目标单审批人员项里带值的对应一律不写
        $rule = DocRules::dropApproverMappings($bp, $rule)[0];
        $columns = is_array($idMap['columns'] ?? null) ? $idMap['columns'] : [];
        $sourceColumn = (int) ($columns[$rule['source']] ?? 0);
        $targetColumn = (int) ($columns[$rule['target']] ?? 0);

        if ($appId <= 0 || $sourceColumn <= 0 || $targetColumn <= 0) {
            return null;
        }

        $auto = $rule['trigger'] !== 'manual';

        return [
            'name' => $rule['name'],
            'source_system_id' => $appId,
            'source_column_id' => $sourceColumn,
            'target_system_id' => $appId,
            'target_column_id' => $targetColumn,
            'split_mode' => $rule['split'],
            'source_subform_id' => $rule['split'] === 'row' ? (string) $rule['row_subform'] : null,
            'config' => [
                'mappings' => array_map(static fn (array $m): array => ['target' => (string) $m['target'], 'source' => $m['source']], $rule['mappings']),
                'lookups' => [],
                'subforms' => array_map(static fn (array $s): array => [
                    'target' => (string) $s['target'],
                    'source' => (string) $s['source'],
                    'columns' => array_map(static fn (array $c): array => ['target' => (string) $c['target'], 'source' => (string) $c['source']], $s['columns']),
                ], $rule['subforms']),
                // 自动生成的规则不再在列表上放「生成」按钮（和平台上手工配的自动规则一样）；手工的才放
                'manual' => ['enabled' => ! $auto],
                'auto' => ['enabled' => $auto, 'on' => $rule['trigger'] === 'rejected' ? 'rejected' : 'approved'],
                'conditions' => $rule['conditions'],
                'require' => [],
                // 手工的以点「生成」的人的名义建；自动的没有这个人：以来源里必填的负责人 / 责任人建，没有就以来源单据的创建人建
                // （生成的单据 created_by = 他，草稿出现在他的草稿箱里）
                'actor' => ! $auto
                    ? ['mode' => 'trigger', 'user_id' => 0, 'field' => null]
                    : (($rule['actor'] ?? null) !== null
                        ? ['mode' => 'field', 'user_id' => 0, 'field' => (string) $rule['actor']]
                        : ['mode' => 'source_creator', 'user_id' => 0, 'field' => null]),
                'submit_mode' => $rule['submit_mode'],
                'max_items' => 50,
                'lock_target' => false,
                'require_target_create' => false,
                'writebacks' => array_map(static fn (array $w): array => [
                    'key' => (string) $w['key'],
                    'on' => (string) $w['on'],
                    'to' => ['kind' => 'source'],
                    'conditions' => [],
                    'sets' => $w['sets'],
                ], $rule['writebacks']),
            ],
        ];
    }

    /** 和平台上读回来的规则比：内容一样就不用再存一版（平台每存一次版本号加一） @param array<string, mixed> $payload @param array<string, mixed> $remote */
    public static function sameAs(array $payload, array $remote): bool
    {
        $pick = static fn (array $r): array => [
            (string) ($r['name'] ?? ''), (string) ($r['split_mode'] ?? ''), (string) ($r['source_subform_id'] ?? ''),
            $r['config']['mappings'] ?? [], $r['config']['subforms'] ?? [], $r['config']['conditions'] ?? [],
            (bool) ($r['config']['auto']['enabled'] ?? false), (string) ($r['config']['auto']['on'] ?? ''),
            (string) ($r['config']['submit_mode'] ?? ''),
            (string) ($r['config']['actor']['mode'] ?? ''), (string) ($r['config']['actor']['field'] ?? ''),
        ];

        return json_encode($pick($payload)) === json_encode($pick($remote));
    }
}
