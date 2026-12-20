<?php

namespace App\Domain\Org;

use App\Models\Tenant\IamUser;
use App\Models\Tenant\OrgDept;
use App\Models\Tenant\OrgMemberTransferLog;
use App\Models\Tenant\OrgMemberTransferLogItem;
use App\Models\Tenant\OrgUserDept;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class OrgTransferService
{
    public function __construct(
        private readonly UsersServiceClient $usersService
    ) {}

    public function recordBatchAdjust(
        int $companyId,
        int $iamUserId,
        int $userId,
        int $operatorUserId,
        DeptSyncResult $diff,
        array $snapshotBefore,
        array $snapshotAfter,
        ?string $reason = null,
        ?string $remark = null,
        ?Carbon $effectiveAt = null
    ): ?OrgMemberTransferLog {
        if (! $diff->hasChanges()) {
            return null;
        }

        $effectiveAt ??= now();

        return DB::connection(OrgMemberTransferLog::query()->getModel()->getConnectionName())
            ->transaction(function () use (
                $companyId,
                $iamUserId,
                $userId,
                $operatorUserId,
                $diff,
                $snapshotBefore,
                $snapshotAfter,
                $reason,
                $remark,
                $effectiveAt
            ): OrgMemberTransferLog {
                /** @var OrgMemberTransferLog $log */
                $log = OrgMemberTransferLog::query()->create([
                    'company_id' => $companyId,
                    'iam_user_id' => $iamUserId,
                    'user_id' => $userId,
                    'transfer_type' => $this->inferTransferType($diff),
                    'reason' => $reason !== null && trim($reason) !== '' ? trim($reason) : null,
                    'remark' => $remark !== null && trim($remark) !== '' ? trim($remark) : null,
                    'operated_by_user_id' => $operatorUserId,
                    'effective_at' => $effectiveAt,
                    'snapshot_before' => $snapshotBefore,
                    'snapshot_after' => $snapshotAfter,
                ]);

                $this->writeLogItems($companyId, $log, $diff);

                return $log->load('items');
            });
    }

    /**
     * @return array{
     *   items: list<array<string, mixed>>,
     *   total: int,
     *   page: int,
     *   page_size: int
     * }
     */
    public function listByMember(int $companyId, int $iamUserId, int $page, int $pageSize): array
    {
        $this->assertMemberExists($companyId, $iamUserId);

        $page = max(1, $page);
        $pageSize = max(1, min(100, $pageSize));

        /** @var LengthAwarePaginator $paginator */
        $paginator = OrgMemberTransferLog::query()
            ->with('items')
            ->where('company_id', $companyId)
            ->where('iam_user_id', $iamUserId)
            ->where('transfer_type', '!=', OrgMemberTransferLog::TYPE_ADD_DEPT)
            ->orderByDesc('effective_at')
            ->orderByDesc('id')
            ->paginate($pageSize, ['*'], 'page', $page);

        /** @var IamUser|null $iam */
        $iam = IamUser::query()
            ->where('company_id', $companyId)
            ->where('id', $iamUserId)
            ->first();

        $fallbackName = $iam !== null ? (string) $iam->display_name : null;
        $fallbackMobile = null;
        if ($iam !== null) {
            $profiles = $this->usersService->batchProfiles([(int) $iam->user_id], $companyId);
            $fallbackMobile = $profiles[(int) $iam->user_id]['mobile'] ?? null;
        }

        $items = [];
        foreach ($paginator->items() as $log) {
            /** @var OrgMemberTransferLog $log */
            $items[] = $this->formatLog($log, $companyId, $fallbackName, $fallbackMobile);
        }

        return [
            'items' => $items,
            'total' => (int) $paginator->total(),
            'page' => (int) $paginator->currentPage(),
            'page_size' => (int) $paginator->perPage(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function buildSnapshot(int $companyId, IamUser $iam): array
    {
        $links = OrgUserDept::query()
            ->where('company_id', $companyId)
            ->where('iam_user_id', $iam->id)
            ->orderByDesc('is_primary')
            ->orderBy('dept_id')
            ->get();

        $deptIds = $links->pluck('dept_id')->all();
        $deptNames = $deptIds === []
            ? []
            : OrgDept::query()
                ->where('company_id', $companyId)
                ->whereIn('id', $deptIds)
                ->pluck('name', 'id')
                ->all();

        return $this->buildSnapshotFromLinks($iam, $links, $deptNames);
    }

    public function inferTransferType(DeptSyncResult $diff): string
    {
        $hasAdded = $diff->added !== [];
        $hasRemoved = $diff->removed !== [];
        $hasUpdated = $diff->updated !== [];

        if ($hasAdded && ! $hasRemoved && ! $hasUpdated) {
            return OrgMemberTransferLog::TYPE_ADD_DEPT;
        }

        if ($hasRemoved && ! $hasAdded && ! $hasUpdated) {
            return OrgMemberTransferLog::TYPE_REMOVE_DEPT;
        }

        if ($hasUpdated && ! $hasAdded && ! $hasRemoved) {
            $onlyPrimary = true;
            $onlyHead = true;
            foreach ($diff->updated as $row) {
                if (! ($row['is_primary_changed'] ?? false)) {
                    $onlyPrimary = false;
                }
                if (! ($row['is_dept_head_changed'] ?? false)) {
                    $onlyHead = false;
                }
            }

            if ($onlyPrimary) {
                return OrgMemberTransferLog::TYPE_CHANGE_PRIMARY;
            }

            if ($onlyHead) {
                return OrgMemberTransferLog::TYPE_SET_HEAD;
            }
        }

        return OrgMemberTransferLog::TYPE_BATCH_ADJUST;
    }

    private function writeLogItems(int $companyId, OrgMemberTransferLog $log, DeptSyncResult $diff): void
    {
        $deptIds = array_merge(
            array_column($diff->added, 'dept_id'),
            array_column($diff->updated, 'dept_id')
        );
        $deptNames = $deptIds === []
            ? []
            : OrgDept::query()
                ->where('company_id', $companyId)
                ->whereIn('id', $deptIds)
                ->pluck('name', 'id')
                ->all();

        foreach ($diff->added as $row) {
            $deptId = (int) $row['dept_id'];
            OrgMemberTransferLogItem::query()->create([
                'transfer_log_id' => $log->id,
                'action' => OrgMemberTransferLogItem::ACTION_ADD,
                'dept_id' => $deptId,
                'dept_name' => (string) ($deptNames[$deptId] ?? ''),
                'is_dept_head' => (bool) ($row['is_dept_head'] ?? false),
                'is_primary' => (bool) ($row['is_primary'] ?? false),
            ]);
        }

        foreach ($diff->removed as $row) {
            OrgMemberTransferLogItem::query()->create([
                'transfer_log_id' => $log->id,
                'action' => OrgMemberTransferLogItem::ACTION_REMOVE,
                'dept_id' => (int) $row['dept_id'],
                'dept_name' => (string) ($row['dept_name'] ?? ''),
                'is_dept_head' => null,
                'is_primary' => null,
            ]);
        }

        foreach ($diff->updated as $row) {
            $deptId = (int) $row['dept_id'];
            $deptName = (string) ($deptNames[$deptId] ?? '');

            if ($row['is_primary_changed'] ?? false) {
                $link = OrgUserDept::query()
                    ->where('company_id', $companyId)
                    ->where('iam_user_id', $log->iam_user_id)
                    ->where('dept_id', $deptId)
                    ->first();

                $isPrimary = (bool) ($link?->is_primary ?? false);
                OrgMemberTransferLogItem::query()->create([
                    'transfer_log_id' => $log->id,
                    'action' => $isPrimary
                        ? OrgMemberTransferLogItem::ACTION_SET_PRIMARY
                        : OrgMemberTransferLogItem::ACTION_UNSET_PRIMARY,
                    'dept_id' => $deptId,
                    'dept_name' => $deptName,
                    'is_dept_head' => $link !== null ? (bool) $link->is_dept_head : null,
                    'is_primary' => $isPrimary,
                ]);
            }

            if ($row['is_dept_head_changed'] ?? false) {
                $link = OrgUserDept::query()
                    ->where('company_id', $companyId)
                    ->where('iam_user_id', $log->iam_user_id)
                    ->where('dept_id', $deptId)
                    ->first();

                $isDeptHead = (bool) ($link?->is_dept_head ?? false);
                OrgMemberTransferLogItem::query()->create([
                    'transfer_log_id' => $log->id,
                    'action' => $isDeptHead
                        ? OrgMemberTransferLogItem::ACTION_SET_HEAD
                        : OrgMemberTransferLogItem::ACTION_UNSET_HEAD,
                    'dept_id' => $deptId,
                    'dept_name' => $deptName,
                    'is_dept_head' => $isDeptHead,
                    'is_primary' => $link !== null ? (bool) $link->is_primary : null,
                ]);
            }
        }
    }

    /**
     * @param  Collection<int, OrgUserDept>  $links
     * @param  array<int, string>  $deptNames
     * @return array<string, mixed>
     */
    private function buildSnapshotFromLinks(IamUser $iam, Collection $links, array $deptNames): array
    {
        $departments = [];
        foreach ($links as $link) {
            $departments[] = [
                'dept_id' => (int) $link->dept_id,
                'dept_name' => (string) ($deptNames[(int) $link->dept_id] ?? ''),
                'is_primary' => (bool) $link->is_primary,
                'is_dept_head' => (bool) $link->is_dept_head,
            ];
        }

        usort($departments, static function (array $a, array $b): int {
            if ($a['is_primary'] !== $b['is_primary']) {
                return $a['is_primary'] ? -1 : 1;
            }

            return $a['dept_id'] <=> $b['dept_id'];
        });

        return [
            'departments' => $departments,
            'permission_level' => $iam->permission_level,
            'primary_dept_id' => $iam->primary_dept_id !== null ? (int) $iam->primary_dept_id : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function formatLog(
        OrgMemberTransferLog $log,
        int $companyId,
        ?string $fallbackName,
        ?string $fallbackMobile
    ): array {
        $items = [];
        foreach ($log->items as $item) {
            $items[] = [
                'id' => (int) $item->id,
                'action' => $item->action,
                'dept_id' => (int) $item->dept_id,
                'dept_name' => $item->dept_name,
                'is_dept_head' => $item->is_dept_head,
                'is_primary' => $item->is_primary,
            ];
        }

        return [
            'id' => (int) $log->id,
            'iam_user_id' => (int) $log->iam_user_id,
            'user_id' => (int) $log->user_id,
            'transfer_type' => $log->transfer_type,
            'reason' => $log->reason,
            'remark' => $log->remark,
            'operated_by_user_id' => (int) $log->operated_by_user_id,
            'effective_at' => $log->effective_at?->toIso8601String(),
            'created_at' => $log->created_at?->toIso8601String(),
            'snapshot_before' => $log->snapshot_before,
            'snapshot_after' => $log->snapshot_after,
            'display_row' => $this->buildDisplayRow($log, $companyId, $fallbackName, $fallbackMobile),
            'items' => $items,
        ];
    }

    /**
     * @return array{
     *   display_name: string,
     *   mobile: string|null,
     *   permission_level: string,
     *   department_path: string,
     *   operated_at: string|null
     * }
     */
    private function buildDisplayRow(
        OrgMemberTransferLog $log,
        int $companyId,
        ?string $fallbackName,
        ?string $fallbackMobile
    ): array {
        $snapshot = is_array($log->snapshot_after) && $log->snapshot_after !== []
            ? $log->snapshot_after
            : (is_array($log->snapshot_before) ? $log->snapshot_before : []);
        $primaryDeptId = $this->resolvePrimaryDeptIdFromSnapshot($snapshot);

        $departmentPath = '';
        if ($primaryDeptId !== null) {
            $departmentPath = $this->resolveDepartmentPath($companyId, $primaryDeptId);
        }
        if ($departmentPath === '') {
            $departmentPath = $this->resolveDepartmentLabelFromSnapshot($snapshot);
        }

        $operatedAt = $log->effective_at ?? $log->created_at;

        return [
            'display_name' => $fallbackName ?? '',
            'mobile' => $fallbackMobile,
            'permission_level' => (string) ($snapshot['permission_level'] ?? IamUser::PERMISSION_EMPLOYEE),
            'department_path' => $departmentPath,
            'operated_at' => $operatedAt?->toIso8601String(),
        ];
    }

    /**
     * @param  array<string, mixed>  $snapshot
     */
    private function resolvePrimaryDeptIdFromSnapshot(array $snapshot): ?int
    {
        if (isset($snapshot['primary_dept_id']) && $snapshot['primary_dept_id'] !== null) {
            return (int) $snapshot['primary_dept_id'];
        }

        foreach ($snapshot['departments'] ?? [] as $dept) {
            if (! is_array($dept)) {
                continue;
            }
            if (! empty($dept['is_primary'])) {
                return (int) $dept['dept_id'];
            }
        }

        $departments = $snapshot['departments'] ?? [];
        if ($departments !== [] && is_array($departments[0])) {
            return (int) ($departments[0]['dept_id'] ?? 0) ?: null;
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $snapshot
     */
    private function resolveDepartmentLabelFromSnapshot(array $snapshot): string
    {
        $names = [];
        foreach ($snapshot['departments'] ?? [] as $dept) {
            if (! is_array($dept)) {
                continue;
            }
            $name = trim((string) ($dept['dept_name'] ?? ''));
            if ($name !== '') {
                $names[] = $name;
            }
        }

        return implode(' / ', $names);
    }

    private function resolveDepartmentPath(int $companyId, int $deptId): string
    {
        /** @var OrgDept|null $dept */
        $dept = OrgDept::query()
            ->where('company_id', $companyId)
            ->where('id', $deptId)
            ->first();

        if ($dept === null) {
            return '';
        }

        $segments = array_values(array_filter(
            explode('/', trim((string) $dept->path, '/')),
            static fn (string $segment): bool => $segment !== ''
        ));

        if ($segments === []) {
            return (string) $dept->name;
        }

        $ids = array_map(static fn (string $segment): int => (int) $segment, $segments);
        $names = OrgDept::query()
            ->where('company_id', $companyId)
            ->whereIn('id', $ids)
            ->pluck('name', 'id')
            ->all();

        $parts = [];
        foreach ($ids as $id) {
            $parts[] = (string) ($names[$id] ?? $id);
        }

        return implode(' / ', $parts);
    }

    private function assertMemberExists(int $companyId, int $iamUserId): void
    {
        $exists = IamUser::query()
            ->where('company_id', $companyId)
            ->where('id', $iamUserId)
            ->exists();

        if (! $exists) {
            throw new OrgMemberNotFoundException("\u{6210}\u{5458}\u{4e0d}\u{5b58}\u{5728}");
        }
    }
}
