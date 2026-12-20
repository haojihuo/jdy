<?php

namespace App\Publish\Sync;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\DocRules\DocRuleCheck;
use App\Domain\Generation\DocRules\DocRulePayload;
use App\Publish\DocgenClient;
use App\Publish\ImportFailure;

/**
 * R2 单据生成规则的同步动作（原子同步的 SyncExecutor / SyncRollback 和老同步 BlueprintSyncer 共用一份）。
 * 地址簿 doc_rules：规则 key => {id, enabled}。
 */
final class DocRuleSync
{
    /**
     * 执行一步（create / update / delete）。$touch 拿到平台编号就先记上（写到一半失败也知道撤哪条）。
     *
     * @param  array<string, mixed>  $step
     * @param  array<string, mixed>  $current
     * @param  array<string, mixed>  $map
     * @param  (callable(int): void)|null  $touch
     * @return array{platform_id: int, inverse: array<string, mixed>, patch: array{set?: array, unset?: array}, change: string}
     *
     * @throws ImportFailure
     */
    public static function run(DocgenClient $docgen, array $step, array $current, int $appId, array $map, ?callable $touch = null): array
    {
        $key = (string) $step['object_key'];
        $label = (string) $step['label'];

        if ($step['action'] === 'delete') {
            $ruleId = (int) ($step['rule_id'] ?? 0);
            $docgen->delete($key, $ruleId);

            return ['platform_id' => $ruleId, 'inverse' => [], 'patch' => ['unset' => [['doc_rules', $key]]], 'change' => '不再自动生成单据「'.$label.'」'];
        }

        $rule = SyncSteps::docRulesByKey($current)[$key] ?? null;
        $bp = new Blueprint($current);
        $problems = is_array($rule) ? DocRuleCheck::problems($bp, $rule) : ['蓝图里找不到这条规则'];
        $payload = $problems === [] ? DocRulePayload::build($bp, $rule, $appId, $map) : null;

        if ($payload === null) {
            throw new ImportFailure('doc_rules', $key, '单据生成规则「'.$label.'」写不进平台：'.($problems !== [] ? implode('；', $problems) : '用到的单据在平台上还没有编号'));
        }

        if ($step['action'] === 'update') {
            $ruleId = (int) ($step['rule_id'] ?? 0);
            if ($touch !== null) {
                $touch($ruleId);
            }
            $docgen->update($key, $ruleId, $payload);
            $docgen->enable($key, $ruleId);

            return [
                'platform_id' => $ruleId,
                'inverse' => [],
                'patch' => ['set' => [['doc_rules', $key, ['id' => $ruleId, 'enabled' => true]]]],
                'change' => '更新自动生成单据「'.$label.'」',
            ];
        }

        $ruleId = $docgen->create($key, $payload);
        if ($touch !== null) {
            $touch($ruleId);
        }
        $docgen->enable($key, $ruleId);

        return [
            'platform_id' => $ruleId,
            'inverse' => ['new_id' => $ruleId],
            'patch' => ['set' => [['doc_rules', $key, ['id' => $ruleId, 'enabled' => true]]]],
            'change' => '新增自动生成单据「'.$label.'」',
        ];
    }

    /**
     * 退回：
     *   delete_doc_rule  这一趟建的 → 删掉；
     *   restore_doc_rule 这一趟改的 → 照上次落库蓝图里的样子再存一次（上次没有这条就停用它）；
     *   recreate_doc_rule 这一趟删的 → 照上次落库蓝图重建并启用（平台删了的找不回来，只能另建一条）。
     *
     * @param  array<string, mixed>  $inv
     * @param  array<string, mixed>  $published
     * @param  array<string, mixed>  $map
     * @return array{0: array{set?: array, unset?: array}, 1: int|null}
     *
     * @throws ImportFailure
     */
    public static function undo(DocgenClient $docgen, string $op, string $key, int $newId, array $inv, array $published, int $appId, array $map): array
    {
        $old = SyncSteps::docRulesByKey($published)[$key] ?? null;
        $payload = is_array($old) ? DocRulePayload::build(new Blueprint($published), $old, $appId, $map) : null;

        switch ($op) {
            case 'delete_doc_rule':
                if ($newId > 0) {
                    $docgen->delete($key, $newId);
                }

                return [[], $newId];

            case 'restore_doc_rule':
                $ruleId = (int) ($inv['rule_id'] ?? 0) ?: $newId;
                if ($payload === null) {
                    $docgen->disable($key, $ruleId);

                    return [['set' => [['doc_rules', $key, ['id' => $ruleId, 'enabled' => false]]]], $ruleId];
                }
                $docgen->update($key, $ruleId, $payload);
                $docgen->enable($key, $ruleId);

                return [[], $ruleId];

            case 'recreate_doc_rule':
                if ($payload === null) {
                    throw new ImportFailure('doc_rules', $key, '上次落库的蓝图里找不到这条单据生成规则的旧内容，没法重建。');
                }
                $id = $docgen->create($key, $payload);
                $docgen->enable($key, $id);

                return [['set' => [['doc_rules', $key, ['id' => $id, 'enabled' => true]]]], $id];
        }

        return [[], null];
    }

    /**
     * 这家企业此刻写不了生成规则（套餐、权限、服务没接上）时，把规则步骤拿掉，返回给人看的提醒。
     * 规则是挂件：写不了不该拦住整趟同步，下次能写时地址簿里没有编号的会再建。
     *
     * @param  array<int, array<string, mixed>>  $steps
     * @return array{0: array<int, array<string, mixed>>, 1: string|null}
     */
    public static function dropIfUnavailable(array $steps, DocgenClient $docgen, int $appId): array
    {
        $has = array_filter($steps, static fn (array $s): bool => ($s['kind'] ?? '') === 'doc_rule') !== [];
        if (! $has) {
            return [$steps, null];
        }
        $why = $docgen->unavailable($appId);
        if ($why === null) {
            return [$steps, null];
        }

        return [array_values(array_filter($steps, static fn (array $s): bool => ($s['kind'] ?? '') !== 'doc_rule')), $why];
    }
}
