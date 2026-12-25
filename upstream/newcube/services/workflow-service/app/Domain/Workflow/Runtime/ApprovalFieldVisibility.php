<?php

namespace App\Domain\Workflow\Runtime;

/**
 * 审批节点的字段权限：算出查看人看不到 / 可以改哪些字段，并把看不到的值从表单数据里剪掉。
 *
 * 隐藏是数据层面的——接口不返回值，而不只是前端不渲染。
 * 可编辑同理，服务端要据此校验写入，不能只靠前端置灰。
 */
final class ApprovalFieldVisibility
{
    /**
     * 查看人在本实例适用的隐藏字段 id。
     *
     * @param  array<string, mixed>  $snapshot  实例的流程快照
     * @param  list<array<string, mixed>>  $myTasks  查看人在本实例上的任务
     * @return list<string>
     */
    public function hiddenFieldIds(array $snapshot, array $myTasks, int $taskId = 0): array
    {
        return $this->fieldIdsWith($snapshot, $myTasks, $taskId, 'hidden');
    }

    /**
     * 查看人在本实例可以直接改值的字段 id。
     *
     * 多任务并集时可编辑要取交集吗？不用——每个节点的可编辑集合是该节点的授权，
     * 查看人同时在两个节点有任务时，两边授权的字段他都该能改。
     *
     * @param  array<string, mixed>  $snapshot
     * @param  list<array<string, mixed>>  $myTasks
     * @return list<string>
     */
    public function editableFieldIds(array $snapshot, array $myTasks, int $taskId = 0): array
    {
        return $this->fieldIdsWith($snapshot, $myTasks, $taskId, 'editable');
    }

    /**
     * 取查看人所在节点上标记为指定权限的字段 id。
     *
     * 优先按其正在查看的任务定位节点；定位不到时取全部任务所在节点的并集。
     *
     * @param  array<string, mixed>  $snapshot
     * @param  list<array<string, mixed>>  $myTasks
     * @return list<string>
     */
    private function fieldIdsWith(array $snapshot, array $myTasks, int $taskId, string $permission): array
    {
        $nodeIds = [];
        foreach ($myTasks as $task) {
            if ($taskId > 0 && (int) ($task['id'] ?? 0) === $taskId) {
                $nodeIds = [(string) ($task['node_id'] ?? '')];
                break;
            }
            $nodeIds[] = (string) ($task['node_id'] ?? '');
        }

        $nodeIds = array_values(array_filter(array_unique($nodeIds), static fn (string $id): bool => $id !== ''));
        if ($nodeIds === []) {
            return [];
        }

        $found = [];
        $this->collect(
            is_array($snapshot['nodes'] ?? null) ? $snapshot['nodes'] : [],
            $nodeIds,
            $permission,
            $found
        );

        return array_keys($found);
    }

    /**
     * 从 form_data 中移除隐藏字段的值。
     *
     * form_data 的根键是字段 code，子表数据在根键（子表 code）与 _subforms（子表字段 id）各存一份，
     * 行内以列的 code 为键；而节点配的是字段 id，所以要靠启流时存下的 id→code 映射对上。
     * 拿不到映射（旧实例）时只能剪掉以字段 id 为键的那部分。
     *
     * @param  array<string, mixed>  $formData
     * @param  list<string>  $hiddenFieldIds
     * @param  array<string, string>  $fieldCodes  字段 id → code
     * @return array<string, mixed>
     */
    public function strip(array $formData, array $hiddenFieldIds, array $fieldCodes): array
    {
        if ($hiddenFieldIds === []) {
            return $formData;
        }

        $hasSubforms = is_array($formData['_subforms'] ?? null);
        $subforms = $hasSubforms ? $formData['_subforms'] : [];
        $hiddenCodes = [];

        foreach ($hiddenFieldIds as $fieldId) {
            unset($subforms[$fieldId]);
            unset($formData[$fieldId]); // jdy2-xb: strip by id
            $hiddenCodes[] = $fieldId;
            $code = trim((string) ($fieldCodes[$fieldId] ?? ''));
            if ($code !== '') {
                $hiddenCodes[] = $code;
                unset($formData[$code]);
            }
        }

        // 被隐藏的可能是子表里的某一列，两份子表数据都要逐行剔除
        foreach ($subforms as $subformId => $rows) {
            $subforms[$subformId] = $this->stripColumns($rows, $hiddenCodes);
            $subformCode = trim((string) ($fieldCodes[(string) $subformId] ?? ''));
            if ($subformCode !== '' && isset($formData[$subformCode])) {
                $formData[$subformCode] = $this->stripColumns($formData[$subformCode], $hiddenCodes);
            }
        }

        if ($hasSubforms) {
            $formData['_subforms'] = $subforms;
        }

        return $formData;
    }

    /**
     * 递归收集指定节点上标记为该权限的字段 id（条件分支的子链一并查找）。
     *
     * @param  array<int, mixed>  $nodes
     * @param  list<string>  $nodeIds
     * @param  array<string, true>  $found
     */
    private function collect(array $nodes, array $nodeIds, string $permission, array &$found): void
    {
        foreach ($nodes as $node) {
            if (! is_array($node)) {
                continue;
            }

            if (in_array((string) ($node['id'] ?? ''), $nodeIds, true)) {
                $this->collectFromNode($node, $permission, $found);
            }

            if (is_array($node['branches'] ?? null)) {
                foreach ($node['branches'] as $branch) {
                    if (is_array($branch) && is_array($branch['children'] ?? null)) {
                        $this->collect($branch['children'], $nodeIds, $permission, $found);
                    }
                }
            }
        }
    }

    /**
     * 流程保存时只落非默认项，默认是只读，所以快照里的 fields 就是被标成隐藏或可编辑的那些。
     * 早期数据里的 'visible' 等价于只读，两种权限都不会命中它。
     *
     * @param  array<string, mixed>  $node
     * @param  array<string, true>  $found
     */
    private function collectFromNode(array $node, string $permission, array &$found): void
    {
        if (! is_array($node['fields'] ?? null)) {
            return;
        }

        foreach ($node['fields'] as $perm) {
            if (is_array($perm) && ($perm['visibility'] ?? '') === $permission) {
                $fieldId = trim((string) ($perm['fieldId'] ?? ''));
                if ($fieldId !== '') {
                    $found[$fieldId] = true;
                }
            }
        }
    }

    /**
     * @param  list<string>  $hiddenCodes
     */
    private function stripColumns(mixed $rows, array $hiddenCodes): mixed
    {
        if ($hiddenCodes === [] || ! is_array($rows)) {
            return $rows;
        }

        foreach ($rows as $index => $row) {
            if (is_array($row)) {
                foreach ($hiddenCodes as $code) {
                    unset($row[$code]);
                }
                $rows[$index] = $row;
            }
        }

        return $rows;
    }
}
