<?php

namespace App\Domain\Workflow\Runtime;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 审批人解析（member / initiator / memberField / deptLeader；role 未实现，走空人策略）。
 *
 * 待办按平台 user_id（网关 X-User-Id）过滤；历史流程可能误存 iam_user.id，
 * 因此在有租户连接时会把候选 id 规范为平台 user_id。
 */
final class ApproverResolver
{
    public function __construct(
        private readonly DeptLeaderResolver $deptLeaders = new DeptLeaderResolver,
    ) {}

    /**
     * @return list<int> platform user ids
     */
    public function resolve(
        array $sourceConfig,
        int $initiatorId,
        ApprovalFormValues $values,
        ?string $conn = null,
    ): array {
        $mode = (string) ($sourceConfig['mode'] ?? 'member');

        if ($mode === 'memberField') {
            return $this->fromMemberField($sourceConfig, $values, $conn);
        }

        $ids = match ($mode) {
            'member' => $this->fromMembers($sourceConfig['members'] ?? []),
            'initiator' => $initiatorId > 0 ? [$initiatorId] : [],
            'deptLeader' => $this->deptLeaders->resolve(
                $initiatorId,
                (int) ($sourceConfig['deptLeaderLevel'] ?? 1),
                $conn
            ),
            // 发起人的下属 / 指定部门的人；其余（含 role）照旧为空，交给 emptyPolicy
            default => \App\Jdy2\DownwardApprovers::resolveMode($mode, $sourceConfig, $initiatorId, $conn), // jdy2-r4: downward
        };

        return $this->normalizeToPlatformUserIds($ids, $conn);
    }

    /**
     * @param  list<mixed>  $members
     * @return list<int>
     */
    private function fromMembers(array $members): array
    {
        $ids = [];
        foreach ($members as $m) {
            if (is_array($m)) {
                // 优先平台 user_id；其次显式 iam_user_id；最后兼容历史只存 id
                if (isset($m['user_id']) && is_numeric($m['user_id']) && (int) $m['user_id'] > 0) {
                    $ids[] = (int) $m['user_id'];
                } elseif (isset($m['iam_user_id']) && is_numeric($m['iam_user_id']) && (int) $m['iam_user_id'] > 0) {
                    $ids[] = (int) $m['iam_user_id'];
                } elseif (isset($m['id']) && is_numeric($m['id']) && (int) $m['id'] > 0) {
                    $ids[] = (int) $m['id'];
                }
            } elseif (is_numeric($m) && (int) $m > 0) {
                $ids[] = (int) $m;
            }
        }

        return $ids;
    }

    /**
     * 成员字段里选的人，按字段内顺序返回平台 user_id（依次审批靠这个顺序轮转）。
     *
     * 表单的成员选择器存的 id 是 iam_user.id，不是平台 user_id。两套编号各自自增，
     * 同一个数常常分属两个人，所以这里不能走 {@see normalizeToPlatformUserIds} 那种
     * 「先当平台 id 认」的猜法，必须按 iam_user.id 换算；显式带 user_id 的才直接认。
     *
     * @return list<int>
     */
    private function fromMemberField(array $sourceConfig, ApprovalFormValues $values, ?string $conn): array
    {
        $fieldId = (string) ($sourceConfig['memberFieldId'] ?? '');
        if ($fieldId === '') {
            return [];
        }

        $raw = $values->get($fieldId);
        if ($raw === null || $raw === '') {
            return [];
        }

        // 成员单选存的是一个 {id,name}，多选是它的列表，历史数据可能只有裸 id
        $items = is_array($raw) && ! array_is_list($raw) ? [$raw] : (is_array($raw) ? $raw : [$raw]);

        $refs = [];
        foreach ($items as $item) {
            if (is_array($item)) {
                if (isset($item['user_id']) && is_numeric($item['user_id']) && (int) $item['user_id'] > 0) {
                    $refs[] = ['platform', (int) $item['user_id']];
                } elseif (isset($item['iam_user_id']) && is_numeric($item['iam_user_id']) && (int) $item['iam_user_id'] > 0) {
                    $refs[] = ['iam', (int) $item['iam_user_id']];
                } elseif (isset($item['id']) && is_numeric($item['id']) && (int) $item['id'] > 0) {
                    $refs[] = ['iam', (int) $item['id']];
                }
            } elseif (is_numeric($item) && (int) $item > 0) {
                $refs[] = ['iam', (int) $item];
            }
        }

        $iamIds = array_values(array_unique(array_map(
            static fn (array $ref): int => $ref[1],
            array_filter($refs, static fn (array $ref): bool => $ref[0] === 'iam')
        )));
        $platformByIam = $this->platformUserIdsByIamId($iamIds, $conn);

        $out = [];
        foreach ($refs as [$kind, $id]) {
            // 组织表里查不到的 iam id 原样保留：无租户连接或历史数据里存的就是平台 id
            $out[] = $kind === 'iam' ? ($platformByIam[$id] ?? $id) : $id;
        }

        return array_values(array_unique(array_filter($out, static fn (int $id): bool => $id > 0)));
    }

    /**
     * @param  list<int>  $iamIds
     * @return array<int, int>  iam_user.id → 平台 user_id
     */
    private function platformUserIdsByIamId(array $iamIds, ?string $conn): array
    {
        if ($iamIds === [] || $conn === null || $conn === '') {
            return [];
        }

        try {
            if (! Schema::connection($conn)->hasTable('iam_user')) {
                return [];
            }

            $rows = DB::connection($conn)->table('iam_user')
                ->whereIn('id', $iamIds)
                ->whereNull('deleted_at')
                ->get(['id', 'user_id']);
        } catch (\Throwable) {
            return [];
        }

        $map = [];
        foreach ($rows as $row) {
            if ((int) $row->user_id > 0) {
                $map[(int) $row->id] = (int) $row->user_id;
            }
        }

        return $map;
    }

    /**
     * 将候选 id（可能是平台 user_id 或 iam_user.id）规范为平台 user_id。
     *
     * @param  list<int>  $ids
     * @return list<int>
     */
    private function normalizeToPlatformUserIds(array $ids, ?string $conn): array
    {
        $ids = array_values(array_unique(array_filter($ids, static fn ($id) => (int) $id > 0)));
        if ($ids === [] || $conn === null || $conn === '') {
            return $ids;
        }

        try {
            if (! Schema::connection($conn)->hasTable('iam_user')) {
                return $ids;
            }

            $rows = DB::connection($conn)->table('iam_user')
                ->where(function ($q) use ($ids): void {
                    $q->whereIn('id', $ids)->orWhereIn('user_id', $ids);
                })
                ->whereNull('deleted_at')
                ->get(['id', 'user_id']);
        } catch (\Throwable) {
            return $ids;
        }

        $byIam = [];
        $platformSet = [];
        foreach ($rows as $row) {
            $iam = (int) $row->id;
            $platform = (int) $row->user_id;
            if ($platform <= 0) {
                continue;
            }
            $byIam[$iam] = $platform;
            $platformSet[$platform] = true;
        }

        $out = [];
        foreach ($ids as $id) {
            $id = (int) $id;
            if (isset($platformSet[$id])) {
                $out[] = $id;
            } elseif (isset($byIam[$id])) {
                $out[] = $byIam[$id];
            } else {
                $out[] = $id;
            }
        }

        return array_values(array_unique(array_filter($out, static fn ($id) => (int) $id > 0)));
    }
}
