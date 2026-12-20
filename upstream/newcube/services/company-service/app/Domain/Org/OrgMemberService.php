<?php

namespace App\Domain\Org;

use App\Models\Company;
use App\Models\Tenant\IamUser;
use App\Models\Tenant\OrgDept;
use App\Models\Tenant\OrgMemberTransferLog;
use App\Models\Tenant\OrgUserDept;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class OrgMemberService
{
    public function __construct(
        private readonly OrgDeptService $orgDepts,
        private readonly UsersServiceClient $usersService,
        private readonly OrgTransferService $orgTransfers,
        private readonly CompanyRoleQuotaService $roleQuotas,
    ) {}

    /**
     * @return array{
     *   items: list<array<string, mixed>>,
     *   total: int,
     *   page: int,
     *   page_size: int
     * }
     */
    public function paginate(
        int $companyId,
        ?int $deptId,
        ?string $keyword,
        ?string $permissionLevel,
        int $page,
        int $pageSize,
        bool $manageFields = true
    ): array {
        $page = max(1, $page);
        $pageSize = max(1, min(100, $pageSize));

        $q = $this->buildMembersQuery($companyId, $deptId, $keyword, $permissionLevel, $manageFields);

        /** @var LengthAwarePaginator $paginator */
        $paginator = $q->orderByDesc('id')->paginate($pageSize, ['*'], 'page', $page);

        $iamUsers = collect($paginator->items());
        $items = $this->buildListItems($companyId, $iamUsers, $manageFields);

        return [
            'items' => $items,
            'total' => (int) $paginator->total(),
            'page' => (int) $paginator->currentPage(),
            'page_size' => (int) $paginator->perPage(),
        ];
    }

    /**
     * 导出用全量列表（不分页，带上限）。
     *
     * @return list<array<string, mixed>>
     */
    public function listForExport(
        int $companyId,
        ?int $deptId,
        ?string $keyword,
        ?string $permissionLevel,
        int $limit = 5000
    ): array {
        $limit = max(1, min(5000, $limit));

        $q = $this->buildMembersQuery($companyId, $deptId, $keyword, $permissionLevel);

        /** @var Collection<int, IamUser> $iamUsers */
        $iamUsers = $q->orderByDesc('id')->limit($limit)->get();

        return $this->buildListItems($companyId, $iamUsers);
    }

    /**
     * 成员 KPI 统计（全量，与列表相同筛选条件）。
     *
     * @return array{
     *   total: int,
     *   active_count: int,
     *   frozen_count: int,
     *   wechat_bound_count: int,
     *   role_counts: array{super_admin: int, admin: int, employee: int}
     * }
     */
    public function stats(
        int $companyId,
        ?int $deptId,
        ?string $keyword,
        ?string $permissionLevel
    ): array {
        $query = $this->buildMembersQuery($companyId, $deptId, $keyword, $permissionLevel);

        $total = (int) (clone $query)->count();

        $roleCounts = [
            IamUser::PERMISSION_SUPER_ADMIN => 0,
            IamUser::PERMISSION_ADMIN => 0,
            IamUser::PERMISSION_EMPLOYEE => 0,
        ];

        $roleRows = (clone $query)
            ->select('permission_level', DB::raw('COUNT(*) as aggregate_count'))
            ->groupBy('permission_level')
            ->get();

        foreach ($roleRows as $row) {
            $level = (string) $row->permission_level;
            if (array_key_exists($level, $roleCounts)) {
                $roleCounts[$level] = (int) $row->aggregate_count;
            } else {
                $roleCounts[IamUser::PERMISSION_EMPLOYEE] += (int) $row->aggregate_count;
            }
        }

        $userIds = (clone $query)
            ->pluck('user_id')
            ->map(static fn ($id) => (int) $id)
            ->filter(static fn (int $id) => $id > 0)
            ->unique()
            ->values()
            ->all();

        $activeCount = 0;
        $frozenCount = 0;
        $wechatBoundCount = 0;

        if ($userIds !== []) {
            $profiles = $this->usersService->batchProfiles($userIds, $companyId);
            foreach ($userIds as $userId) {
                $profile = $profiles[$userId] ?? null;
                $memberStatus = is_array($profile) ? ($profile['member_status'] ?? null) : null;
                if ($memberStatus === 'frozen') {
                    $frozenCount++;
                } else {
                    $activeCount++;
                }

                if (is_array($profile) && ! empty($profile['wechat_bound'])) {
                    $wechatBoundCount++;
                }
            }
        }

        return [
            'total' => $total,
            'active_count' => $activeCount,
            'frozen_count' => $frozenCount,
            'wechat_bound_count' => $wechatBoundCount,
            'role_counts' => [
                'super_admin' => $roleCounts[IamUser::PERMISSION_SUPER_ADMIN],
                'admin' => $roleCounts[IamUser::PERMISSION_ADMIN],
                'employee' => $roleCounts[IamUser::PERMISSION_EMPLOYEE],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function findDetail(int $companyId, int $iamUserId, bool $manageFields = true): array
    {
        $iam = $this->findIamUser($companyId, $iamUserId);
        $items = $this->buildListItems($companyId, collect([$iam]), $manageFields);

        return $items[0] ?? $this->formatMember(
            $iam,
            [],
            [],
            null,
            false,
            $manageFields ? $this->resolveCreatorUserId($companyId) : 0,
            $manageFields
        );
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function create(int $companyId, int $operatorUserId, array $data): array
    {
        $mobile = trim((string) $data['mobile']);
        $displayName = trim((string) $data['display_name']);
        $platformUser = $this->usersService->lookupByMobile($mobile, $companyId);
        if ($platformUser === null) {
            $platformUser = $this->usersService->provisionByMobile(
                $mobile,
                $companyId,
                $displayName,
                $operatorUserId
            );
        }
        if ($platformUser === null) {
            throw new OrgMemberConflictException("\u{65E0}\u{6CD5}\u{4E3A}\u{8BE5}\u{624B}\u{673A}\u{53F7}\u{521B}\u{5EFA}\u{5E73}\u{53F0}\u{8D26}\u{53F7}");
        }

        $userId = (int) $platformUser['id'];
        $prepared = $this->prepareMemberWrite($companyId, $userId, $data);
        $this->usersService->ensureCompanyMembership($userId, $companyId, $prepared['permission_level']);
        $iam = $this->storeMemberRecord($companyId, $operatorUserId, $userId, $data, $prepared);

        return $this->findDetail($companyId, (int) $iam->id);
    }

    /**
     * Local checks shared by single create and import. Does not call users-service.
     *
     * @param  array<string, mixed>  $data
     * @return array{
     *   existing_iam: IamUser|null,
     *   employee_no: string,
     *   departments: list<array{dept_id: int, is_dept_head: bool}>,
     *   primary_dept_id: int,
     *   permission_level: string
     * }
     */
    public function prepareMemberWrite(int $companyId, int $userId, array $data): array
    {
        $existingIam = IamUser::withTrashed()
            ->where('company_id', $companyId)
            ->where('user_id', $userId)
            ->first();

        if ($existingIam !== null && ! $existingIam->trashed()) {
            throw new OrgMemberConflictException("\u{8BE5}\u{7528}\u{6237}\u{5DF2}\u{662F}\u{672C}\u{4F01}\u{4E1A}\u{6210}\u{5458}");
        }

        $employeeNo = isset($data['employee_no']) ? trim((string) $data['employee_no']) : '';
        $this->assertEmployeeNoAvailable($companyId, $employeeNo, $existingIam?->id);

        $departments = $this->resolveDepartmentsPayload($data);
        $primaryDeptId = $this->resolvePrimaryDeptId($data, $departments);
        $this->assertDepartmentsValid($companyId, $departments, $primaryDeptId);

        $permissionLevel = (string) $data['permission_level'];
        $this->assertValidPermissionLevel($permissionLevel);

        return [
            'existing_iam' => $existingIam,
            'employee_no' => $employeeNo,
            'departments' => $departments,
            'primary_dept_id' => $primaryDeptId,
            'permission_level' => $permissionLevel,
        ];
    }

    /**
     * Import write after users-service work. Skips findDetail.
     *
     * @param  array<string, mixed>  $data
     */
    public function persistImportedMember(int $companyId, int $operatorUserId, int $userId, array $data): void
    {
        $prepared = $this->prepareMemberWrite($companyId, $userId, $data);
        $this->storeMemberRecord($companyId, $operatorUserId, $userId, $data, $prepared);
    }

    /**
     * One query for existing members, employee numbers, and departments.
     * Does not write and does not check seat quota.
     *
     * @param  list<array{row: int, mobile: string, user_id: int, payload: array<string, mixed>}>  $rows
     * @return array{
     *   accepted: list<array{row: int, mobile: string, user_id: int, payload: array<string, mixed>}>,
     *   errors: list<array{row: int, mobile: string, message: string}>
     * }
     */
    public function screenImportRows(int $companyId, array $rows): array
    {
        if ($rows === []) {
            return ['accepted' => [], 'errors' => []];
        }

        $userIds = [];
        $employeeNos = [];
        $deptIds = [];
        foreach ($rows as $row) {
            $userIds[] = (int) $row['user_id'];
            $employeeNo = isset($row['payload']['employee_no']) ? trim((string) $row['payload']['employee_no']) : '';
            if ($employeeNo !== '') {
                $employeeNos[$employeeNo] = $employeeNo;
            }
            $deptId = (int) ($row['payload']['dept_id'] ?? 0);
            if ($deptId > 0) {
                $deptIds[$deptId] = $deptId;
            }
        }

        $existing = IamUser::withTrashed()
            ->where('company_id', $companyId)
            ->whereIn('user_id', $userIds)
            ->get()
            ->keyBy(fn (IamUser $iam): int => (int) $iam->user_id);

        $takenNos = $employeeNos === []
            ? []
            : array_fill_keys(
                IamUser::query()
                    ->where('company_id', $companyId)
                    ->whereIn('employee_no', array_values($employeeNos))
                    ->pluck('employee_no')
                    ->all(),
                true
            );

        $validDepts = $deptIds === []
            ? []
            : array_fill_keys(
                OrgDept::query()
                    ->where('company_id', $companyId)
                    ->whereIn('id', array_values($deptIds))
                    ->pluck('id')
                    ->map(static fn ($id): int => (int) $id)
                    ->all(),
                true
            );

        $accepted = [];
        $errors = [];
        $seenNos = [];
        foreach ($rows as $row) {
            $mobile = (string) ($row['mobile'] ?? '');
            $rowNo = (int) $row['row'];
            $iam = $existing->get((int) $row['user_id']);
            if ($iam !== null && ! $iam->trashed()) {
                $errors[] = [
                    'row' => $rowNo,
                    'mobile' => $mobile,
                    'message' => "\u{8BE5}\u{7528}\u{6237}\u{5DF2}\u{662F}\u{672C}\u{4F01}\u{4E1A}\u{6210}\u{5458}",
                ];

                continue;
            }

            $level = (string) ($row['payload']['permission_level'] ?? '');
            if (! in_array($level, [
                IamUser::PERMISSION_SUPER_ADMIN,
                IamUser::PERMISSION_ADMIN,
                IamUser::PERMISSION_EMPLOYEE,
            ], true)) {
                $errors[] = [
                    'row' => $rowNo,
                    'mobile' => $mobile,
                    'message' => "\u{89D2}\u{8272}\u{6743}\u{9650}\u{65E0}\u{6548}",
                ];

                continue;
            }

            $deptId = (int) ($row['payload']['dept_id'] ?? 0);
            if ($deptId <= 0) {
                $errors[] = [
                    'row' => $rowNo,
                    'mobile' => $mobile,
                    'message' => "\u{5FC5}\u{987B}\u{6307}\u{5B9A}\u{90E8}\u{95E8}",
                ];

                continue;
            }
            if (! isset($validDepts[$deptId])) {
                $errors[] = [
                    'row' => $rowNo,
                    'mobile' => $mobile,
                    'message' => "\u{90E8}\u{95E8}\u{4E0D}\u{5B58}\u{5728}\u{FF1A}".$deptId,
                ];

                continue;
            }

            $employeeNo = isset($row['payload']['employee_no']) ? trim((string) $row['payload']['employee_no']) : '';
            if ($employeeNo !== '' && (isset($takenNos[$employeeNo]) || isset($seenNos[$employeeNo]))) {
                $errors[] = [
                    'row' => $rowNo,
                    'mobile' => $mobile,
                    'message' => "\u{5DE5}\u{53F7}\u{5728}\u{672C}\u{4F01}\u{4E1A}\u{5DF2}\u{5B58}\u{5728}",
                ];

                continue;
            }
            if ($employeeNo !== '') {
                $seenNos[$employeeNo] = true;
            }

            $accepted[] = $row;
        }

        return ['accepted' => $accepted, 'errors' => $errors];
    }

    /**
     * Seat check once per role, then one transaction for iam_user and department rows.
     *
     * @param  list<array{row: int, mobile: string, user_id: int, payload: array<string, mixed>}>  $rows
     * @return array{saved: int, errors: list<array{row: int, mobile: string, message: string}>}
     */
    public function persistImportedMembers(int $companyId, int $operatorUserId, array $rows): array
    {
        if ($rows === []) {
            return ['saved' => 0, 'errors' => []];
        }

        $connection = IamUser::query()->getModel()->getConnectionName();

        try {
            $written = DB::connection($connection)->transaction(function () use ($companyId, $operatorUserId, $rows): array {
                $grouped = [];
                foreach ($rows as $row) {
                    $grouped[(string) ($row['payload']['permission_level'] ?? '')][] = $row;
                }

                $accepted = [];
                $errors = [];
                foreach ($grouped as $level => $group) {
                    try {
                        $budget = $this->roleQuotas->importSeatBudget($companyId, $level);
                    } catch (OrgMemberQuotaExceededException|OrgMemberConflictException|\RuntimeException $e) {
                        foreach ($group as $row) {
                            $errors[] = [
                                'row' => (int) $row['row'],
                                'mobile' => (string) $row['mobile'],
                                'message' => $e->getMessage(),
                            ];
                        }

                        continue;
                    }

                    if ($budget === null || count($group) <= $budget['remaining']) {
                        foreach ($group as $row) {
                            $accepted[] = $row;
                        }

                        continue;
                    }

                    $keep = array_slice($group, 0, $budget['remaining']);
                    $overflow = array_slice($group, $budget['remaining']);
                    foreach ($keep as $row) {
                        $accepted[] = $row;
                    }
                    $message = $this->roleQuotas->exceededRoleMessage($level, $budget['limit']);
                    foreach ($overflow as $row) {
                        $errors[] = [
                            'row' => (int) $row['row'],
                            'mobile' => (string) $row['mobile'],
                            'message' => $message,
                        ];
                    }
                }

                if ($accepted === []) {
                    return ['written' => [], 'errors' => $errors];
                }

                $userIds = array_map(static fn (array $row): int => (int) $row['user_id'], $accepted);
                $trashed = IamUser::withTrashed()
                    ->where('company_id', $companyId)
                    ->whereIn('user_id', $userIds)
                    ->get()
                    ->keyBy(fn (IamUser $iam): int => (int) $iam->user_id);

                $now = now();
                $inserts = [];
                $restores = [];
                foreach ($accepted as $row) {
                    $iam = $trashed->get((int) $row['user_id']);
                    if ($iam !== null && $iam->trashed()) {
                        $restores[] = ['iam' => $iam, 'row' => $row];

                        continue;
                    }
                    $payload = $row['payload'];
                    $employeeNo = isset($payload['employee_no']) ? trim((string) $payload['employee_no']) : '';
                    $email = isset($payload['email']) ? trim((string) $payload['email']) : '';
                    $inserts[] = [
                        'company_id' => $companyId,
                        'user_id' => (int) $row['user_id'],
                        'employee_no' => $employeeNo !== '' ? $employeeNo : null,
                        'display_name' => trim((string) ($payload['display_name'] ?? '')),
                        'email' => $email !== '' ? $email : null,
                        'permission_level' => (string) $payload['permission_level'],
                        'primary_dept_id' => (int) $payload['dept_id'],
                        'employment_status' => IamUser::EMPLOYMENT_ACTIVE,
                        'created_by' => $operatorUserId,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }

                if ($inserts !== []) {
                    IamUser::query()->insert($inserts);
                }

                $created = $inserts === []
                    ? collect()
                    : IamUser::query()
                        ->where('company_id', $companyId)
                        ->whereIn('user_id', array_column($inserts, 'user_id'))
                        ->get()
                        ->keyBy(fn (IamUser $iam): int => (int) $iam->user_id);

                $deptRows = [];
                $writtenRows = [];
                foreach ($accepted as $row) {
                    $iam = $created->get((int) $row['user_id']);
                    if ($iam === null) {
                        continue;
                    }
                    $deptId = (int) $row['payload']['dept_id'];
                    $deptRows[] = [
                        'company_id' => $companyId,
                        'iam_user_id' => (int) $iam->id,
                        'dept_id' => $deptId,
                        'is_primary' => true,
                        'is_dept_head' => (bool) ($row['payload']['is_dept_head'] ?? false),
                        'joined_at' => $now,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                    $writtenRows[] = ['iam' => $iam, 'row' => $row];
                }

                foreach ($restores as $restore) {
                    $iam = $this->restoreImportedMember($companyId, $operatorUserId, $restore['iam'], $restore['row'], $now);
                    $writtenRows[] = ['iam' => $iam, 'row' => $restore['row']];
                }

                if ($deptRows !== []) {
                    OrgUserDept::query()->insert($deptRows);
                }

                return ['written' => $writtenRows, 'errors' => $errors];
            });
        } catch (\Throwable $e) {
            Log::warning('org.member.import_batch_write_failed', [
                'company_id' => $companyId,
                'error' => $e->getMessage(),
            ]);
            $errors = [];
            foreach ($rows as $row) {
                $errors[] = [
                    'row' => (int) $row['row'],
                    'mobile' => (string) $row['mobile'],
                    'message' => "\u{5BFC}\u{5165}\u{5931}\u{8D25}\u{FF1A}".$e->getMessage(),
                ];
            }

            return ['saved' => 0, 'errors' => $errors];
        }

        foreach ($written['written'] as $item) {
            try {
                $this->recordImportedTransfer($companyId, $operatorUserId, $item['iam'], $item['row']);
            } catch (\Throwable $e) {
                Log::warning('org.member.import_transfer_failed', [
                    'company_id' => $companyId,
                    'user_id' => (int) $item['row']['user_id'],
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return [
            'saved' => count($written['written']),
            'errors' => $written['errors'],
        ];
    }

    /**
     * @param  array{row: int, mobile: string, user_id: int, payload: array<string, mixed>}  $row
     */
    private function restoreImportedMember(
        int $companyId,
        int $operatorUserId,
        IamUser $iam,
        array $row,
        Carbon $now
    ): IamUser {
        $payload = $row['payload'];
        $employeeNo = isset($payload['employee_no']) ? trim((string) $payload['employee_no']) : '';
        $email = isset($payload['email']) ? trim((string) $payload['email']) : '';
        $deptId = (int) $payload['dept_id'];

        $iam->restore();
        OrgUserDept::query()
            ->where('company_id', $companyId)
            ->where('iam_user_id', $iam->id)
            ->delete();
        $iam->forceFill([
            'employee_no' => $employeeNo !== '' ? $employeeNo : null,
            'display_name' => trim((string) ($payload['display_name'] ?? '')),
            'email' => $email !== '' ? $email : null,
            'permission_level' => (string) $payload['permission_level'],
            'primary_dept_id' => $deptId,
            'employment_status' => IamUser::EMPLOYMENT_ACTIVE,
            'created_by' => $operatorUserId,
        ])->save();

        OrgUserDept::query()->create([
            'company_id' => $companyId,
            'iam_user_id' => (int) $iam->id,
            'dept_id' => $deptId,
            'is_primary' => true,
            'is_dept_head' => (bool) ($payload['is_dept_head'] ?? false),
            'joined_at' => $now,
        ]);

        return $iam->fresh() ?? $iam;
    }

    /**
     * @param  array{row: int, mobile: string, user_id: int, payload: array<string, mixed>}  $row
     */
    private function recordImportedTransfer(int $companyId, int $operatorUserId, IamUser $iam, array $row): void
    {
        $payload = $row['payload'];
        $deptId = (int) $payload['dept_id'];
        $isHead = (bool) ($payload['is_dept_head'] ?? false);
        $level = (string) $payload['permission_level'];
        $this->orgTransfers->recordBatchAdjust(
            $companyId,
            (int) $iam->id,
            (int) $row['user_id'],
            $operatorUserId,
            new DeptSyncResult([[
                'dept_id' => $deptId,
                'is_dept_head' => $isHead,
                'is_primary' => true,
            ]], [], []),
            [
                'departments' => [],
                'permission_level' => $level,
                'primary_dept_id' => null,
            ],
            $this->orgTransfers->buildSnapshot($companyId, $iam)
        );
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array{
     *   existing_iam: IamUser|null,
     *   employee_no: string,
     *   departments: list<array{dept_id: int, is_dept_head: bool}>,
     *   primary_dept_id: int,
     *   permission_level: string
     * }  $prepared
     */
    private function storeMemberRecord(
        int $companyId,
        int $operatorUserId,
        int $userId,
        array $data,
        array $prepared
    ): IamUser {
        $employeeNo = $prepared['employee_no'];
        $departments = $prepared['departments'];
        $primaryDeptId = $prepared['primary_dept_id'];
        $permissionLevel = $prepared['permission_level'];
        $existingIam = $prepared['existing_iam'];

        /** @var IamUser $iam */
        $iam = DB::connection(IamUser::query()->getModel()->getConnectionName())->transaction(function () use (
            $companyId,
            $userId,
            $data,
            $employeeNo,
            $departments,
            $primaryDeptId,
            $permissionLevel,
            $operatorUserId,
            $existingIam
        ): IamUser {
            // Soft-deleted restore still consumes a new seat for the target role.
            $this->roleQuotas->assertCanOccupyRole($companyId, $permissionLevel);

            if ($existingIam !== null && $existingIam->trashed()) {
                $existingIam->restore();
                OrgUserDept::query()
                    ->where('company_id', $companyId)
                    ->where('iam_user_id', $existingIam->id)
                    ->delete();

                $existingIam->forceFill([
                    'employee_no' => $employeeNo !== '' ? $employeeNo : null,
                    'display_name' => trim((string) $data['display_name']),
                    'email' => isset($data['email']) ? trim((string) $data['email']) : null,
                    'permission_level' => $permissionLevel,
                    'primary_dept_id' => $primaryDeptId,
                    'employment_status' => IamUser::EMPLOYMENT_ACTIVE,
                    'created_by' => $operatorUserId,
                ])->save();

                $this->applyDepartmentRows($companyId, (int) $existingIam->id, $departments, $primaryDeptId);

                return $existingIam->fresh() ?? $existingIam;
            }

            /** @var IamUser $iamUser */
            $iamUser = IamUser::query()->create([
                'company_id' => $companyId,
                'user_id' => $userId,
                'employee_no' => $employeeNo !== '' ? $employeeNo : null,
                'display_name' => trim((string) $data['display_name']),
                'email' => isset($data['email']) ? trim((string) $data['email']) : null,
                'permission_level' => $permissionLevel,
                'primary_dept_id' => $primaryDeptId,
                'employment_status' => IamUser::EMPLOYMENT_ACTIVE,
                'created_by' => $operatorUserId,
            ]);

            $this->applyDepartmentRows($companyId, (int) $iamUser->id, $departments, $primaryDeptId);

            return $iamUser;
        });

        $iam->refresh();
        $added = [];
        foreach ($departments as $row) {
            $deptId = (int) $row['dept_id'];
            $added[] = [
                'dept_id' => $deptId,
                'is_dept_head' => (bool) $row['is_dept_head'],
                'is_primary' => $deptId === $primaryDeptId,
            ];
        }
        $this->orgTransfers->recordBatchAdjust(
            $companyId,
            (int) $iam->id,
            $userId,
            $operatorUserId,
            new DeptSyncResult($added, [], []),
            [
                'departments' => [],
                'permission_level' => $permissionLevel,
                'primary_dept_id' => null,
            ],
            $this->orgTransfers->buildSnapshot($companyId, $iam),
            isset($data['transfer_reason']) ? (string) $data['transfer_reason'] : null,
            isset($data['transfer_remark']) ? (string) $data['transfer_remark'] : null,
            isset($data['effective_at']) ? Carbon::parse((string) $data['effective_at']) : null
        );

        return $iam;
    }

    /**
     * @param  array<string, mixed>  $patch
     * @return array<string, mixed>
     */
    public function update(int $companyId, int $iamUserId, array $patch, int $operatorUserId): array
    {
        $transferReason = array_key_exists('transfer_reason', $patch) ? (string) $patch['transfer_reason'] : null;
        $transferRemark = array_key_exists('transfer_remark', $patch) ? (string) $patch['transfer_remark'] : null;
        $effectiveAt = array_key_exists('effective_at', $patch) && $patch['effective_at'] !== null
            ? Carbon::parse((string) $patch['effective_at'])
            : null;
        unset($patch['transfer_reason'], $patch['transfer_remark'], $patch['effective_at']);

        $iam = $this->findIamUser($companyId, $iamUserId);
        $snapshotBefore = $this->orgTransfers->buildSnapshot($companyId, $iam);
        $deptDiff = new DeptSyncResult();

        if (array_key_exists('mobile', $patch)) {
            $mobile = trim((string) $patch['mobile']);
            if ($mobile === '') {
                throw new OrgMemberConflictException("\u{624B}\u{673A}\u{53F7}\u{4E0D}\u{80FD}\u{4E3A}\u{7A7A}");
            }
            $this->usersService->updateUserMobile(
                (int) $iam->user_id,
                $mobile,
                $companyId,
                $operatorUserId
            );
            unset($patch['mobile']);
        }

        if (array_key_exists('member_status', $patch)) {
            $memberStatus = trim((string) $patch['member_status']);
            if (! in_array($memberStatus, ['active', 'frozen'], true)) {
                throw new OrgMemberConflictException("\u{8D26}\u{53F7}\u{72B6}\u{6001}\u{5FC5}\u{987B}\u{4E3A}\u{6B63}\u{5E38}\u{6216}\u{51BB}\u{7ED3}");
            }
            $this->usersService->updateMemberStatus(
                (int) $iam->user_id,
                $memberStatus,
                $companyId,
                $operatorUserId
            );
            unset($patch['member_status']);
        }

        DB::connection(IamUser::query()->getModel()->getConnectionName())->transaction(function () use (
            $companyId,
            $iam,
            $patch,
            &$deptDiff
        ): void {
            if (array_key_exists('display_name', $patch)) {
                $name = trim((string) $patch['display_name']);
                if ($name === '') {
                    throw new OrgMemberConflictException("\u{59D3}\u{540D}\u{4E0D}\u{80FD}\u{4E3A}\u{7A7A}");
                }
                $iam->display_name = $name;
            }

            if (array_key_exists('email', $patch)) {
                $iam->email = $patch['email'] !== null ? trim((string) $patch['email']) : null;
            }

            if (array_key_exists('avatar_file_id', $patch)) {
                $iam->avatar_file_id = $patch['avatar_file_id'] !== null ? (int) $patch['avatar_file_id'] : null;
            }

            if (array_key_exists('employee_no', $patch)) {
                $employeeNo = trim((string) ($patch['employee_no'] ?? ''));
                if ($employeeNo !== ($iam->employee_no ?? '')) {
                    $this->assertEmployeeNoAvailable($companyId, $employeeNo, (int) $iam->id);
                    $iam->employee_no = $employeeNo !== '' ? $employeeNo : null;
                }
            }

            if (array_key_exists('permission_level', $patch)) {
                $nextLevel = (string) $patch['permission_level'];
                $this->assertValidPermissionLevel($nextLevel);
                $currentLevel = (string) $iam->permission_level;
                if ($nextLevel !== $currentLevel) {
                    // Exclude self so "same seat" demotions/promotions don't double-count.
                    $this->roleQuotas->assertCanOccupyRole($companyId, $nextLevel, (int) $iam->id);
                }
                $iam->permission_level = $nextLevel;
            }

            if (array_key_exists('departments', $patch)) {
                $departments = $this->normalizeDepartmentsList($patch['departments']);
                $primaryDeptId = array_key_exists('primary_dept_id', $patch)
                    ? (int) $patch['primary_dept_id']
                    : (int) $iam->primary_dept_id;

                $this->assertDepartmentsValid($companyId, $departments, $primaryDeptId);
                $deptDiff = $this->syncDepartments($companyId, (int) $iam->id, $departments, $primaryDeptId);
                $iam->primary_dept_id = $primaryDeptId;
            } elseif (array_key_exists('primary_dept_id', $patch)) {
                $primaryDeptId = (int) $patch['primary_dept_id'];
                $this->assertPrimaryInExistingLinks($companyId, (int) $iam->id, $primaryDeptId);
                $deptDiff = $this->setPrimaryDepartment($companyId, (int) $iam->id, $primaryDeptId);
                $iam->primary_dept_id = $primaryDeptId;
            }

            $iam->save();
        });

        $iam->refresh();

        if (array_key_exists('permission_level', $patch)) {
            $this->usersService->syncPermissionLevel(
                (int) $iam->user_id,
                $companyId,
                (string) $iam->permission_level
            );
        }

        $this->orgTransfers->recordBatchAdjust(
            $companyId,
            $iamUserId,
            (int) $iam->user_id,
            $operatorUserId,
            $deptDiff,
            $snapshotBefore,
            $this->orgTransfers->buildSnapshot($companyId, $iam),
            $transferReason,
            $transferRemark,
            $effectiveAt
        );

        return $this->findDetail($companyId, $iamUserId);
    }

    public function remove(int $companyId, int $iamUserId): void
    {
        $iam = $this->findIamUser($companyId, $iamUserId);

        $creatorUserId = $this->resolveCreatorUserId($companyId);
        if ($creatorUserId > 0 && (int) $iam->user_id === $creatorUserId) {
            throw new OrgMemberConflictException("\u{4f01}\u{4e1a}\u{521b}\u{5efa}\u{4eba}\u{4e0d}\u{53ef}\u{5220}\u{9664}\u{ff0c}\u{8bf7}\u{5148}\u{8f6c}\u{8ba9}\u{521b}\u{5efa}\u{4eba}");
        }

        DB::connection(IamUser::query()->getModel()->getConnectionName())->transaction(function () use ($companyId, $iam): void {
            OrgUserDept::query()
                ->where('company_id', $companyId)
                ->where('iam_user_id', $iam->id)
                ->delete();

            $iam->delete();
        });
    }

    /**
     * @param  list<array{dept_id: int, is_dept_head: bool}>  $departments
     */
    public function syncDepartments(
        int $companyId,
        int $iamUserId,
        array $departments,
        int $primaryDeptId
    ): DeptSyncResult {
        $existing = OrgUserDept::query()
            ->where('company_id', $companyId)
            ->where('iam_user_id', $iamUserId)
            ->get()
            ->keyBy('dept_id');

        $desired = [];
        foreach ($departments as $row) {
            $desired[(int) $row['dept_id']] = [
                'dept_id' => (int) $row['dept_id'],
                'is_dept_head' => (bool) ($row['is_dept_head'] ?? false),
            ];
        }

        $deptNames = OrgDept::query()
            ->where('company_id', $companyId)
            ->whereIn('id', array_keys($desired))
            ->pluck('name', 'id')
            ->all();

        $added = [];
        $removed = [];
        $updated = [];

        foreach ($existing as $deptId => $link) {
            if (! isset($desired[$deptId])) {
                $link->delete();
                $removed[] = [
                    'dept_id' => (int) $deptId,
                    'dept_name' => (string) OrgDept::query()->find($deptId)?->name,
                ];
            }
        }

        foreach ($desired as $deptId => $row) {
            /** @var OrgUserDept|null $link */
            $link = $existing->get($deptId);
            $isPrimary = $deptId === $primaryDeptId;

            if ($link === null) {
                OrgUserDept::query()->create([
                    'company_id' => $companyId,
                    'iam_user_id' => $iamUserId,
                    'dept_id' => $deptId,
                    'is_primary' => $isPrimary,
                    'is_dept_head' => $row['is_dept_head'],
                    'joined_at' => now(),
                ]);
                $added[] = [
                    'dept_id' => $deptId,
                    'is_dept_head' => $row['is_dept_head'],
                    'is_primary' => $isPrimary,
                ];
            } else {
                $headChanged = (bool) $link->is_dept_head !== $row['is_dept_head'];
                $primaryChanged = (bool) $link->is_primary !== $isPrimary;
                if ($headChanged || $primaryChanged) {
                    $link->forceFill([
                        'is_dept_head' => $row['is_dept_head'],
                        'is_primary' => $isPrimary,
                    ])->save();
                    $updated[] = [
                        'dept_id' => $deptId,
                        'is_dept_head_changed' => $headChanged,
                        'is_primary_changed' => $primaryChanged,
                    ];
                }
            }
        }

        $this->enforceSinglePrimary($companyId, $iamUserId, $primaryDeptId);

        return new DeptSyncResult($added, $removed, $updated);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<array{dept_id: int, is_dept_head: bool}>
     */
    private function resolveDepartmentsPayload(array $data): array
    {
        if (isset($data['departments']) && is_array($data['departments'])) {
            return $this->normalizeDepartmentsList($data['departments']);
        }

        if (isset($data['dept_id'])) {
            return [[
                'dept_id' => (int) $data['dept_id'],
                'is_dept_head' => (bool) ($data['is_dept_head'] ?? false),
            ]];
        }

        throw new OrgMemberConflictException("\u{5fc5}\u{987b}\u{6307}\u{5b9a}\u{90e8}\u{95e8}");
    }

    /**
     * @param  list<array{dept_id: int, is_dept_head: bool}>  $departments
     */
    private function resolvePrimaryDeptId(array $data, array $departments): int
    {
        if (isset($data['primary_dept_id'])) {
            return (int) $data['primary_dept_id'];
        }

        if (count($departments) === 1) {
            return (int) $departments[0]['dept_id'];
        }

        throw new OrgMemberConflictException("\u{9009}\u{62e9}\u{591a}\u{4e2a}\u{90e8}\u{95e8}\u{65f6}\u{5fc5}\u{987b}\u{6307}\u{5b9a}\u{4e3b}\u{90e8}\u{95e8}");
    }

    /**
     * @param  mixed  $raw
     * @return list<array{dept_id: int, is_dept_head: bool}>
     */
    private function normalizeDepartmentsList(mixed $raw): array
    {
        if (! is_array($raw) || $raw === []) {
            throw new OrgMemberConflictException("\u{90e8}\u{95e8}\u{5217}\u{8868}\u{4e0d}\u{80fd}\u{4e3a}\u{7a7a}");
        }

        $normalized = [];
        $seen = [];
        foreach ($raw as $row) {
            if (! is_array($row) || ! isset($row['dept_id'])) {
                throw new OrgMemberConflictException("\u{90e8}\u{95e8}\u{5217}\u{8868}\u{9879}\u{65e0}\u{6548}");
            }
            $deptId = (int) $row['dept_id'];
            if ($deptId <= 0) {
                throw new OrgMemberConflictException("\u{90e8}\u{95e8}\u{5217}\u{8868}\u{4e2d}\u{7684}\u{90e8}\u{95e8} ID \u{65e0}\u{6548}");
            }
            if (isset($seen[$deptId])) {
                throw new OrgMemberConflictException("\u{90e8}\u{95e8}\u{5217}\u{8868}\u{4e2d}\u{5b58}\u{5728}\u{91cd}\u{590d}\u{90e8}\u{95e8}");
            }
            $seen[$deptId] = true;
            $normalized[] = [
                'dept_id' => $deptId,
                'is_dept_head' => (bool) ($row['is_dept_head'] ?? false),
            ];
        }

        return $normalized;
    }

    /**
     * @param  list<array{dept_id: int, is_dept_head: bool}>  $departments
     */
    private function assertDepartmentsValid(int $companyId, array $departments, int $primaryDeptId): void
    {
        if ($departments === []) {
            throw new OrgMemberConflictException("\u{81f3}\u{5c11}\u{9700}\u{8981}\u{4e00}\u{4e2a}\u{90e8}\u{95e8}");
        }

        $deptIds = array_column($departments, 'dept_id');
        if (! in_array($primaryDeptId, $deptIds, true)) {
            throw new OrgMemberConflictException("\u{4e3b}\u{90e8}\u{95e8}\u{5fc5}\u{987b}\u{5305}\u{542b}\u{5728}\u{90e8}\u{95e8}\u{5217}\u{8868}\u{4e2d}");
        }

        foreach ($deptIds as $deptId) {
            if ($this->orgDepts->find($companyId, $deptId) === null) {
                throw new OrgDeptNotFoundException("\u{90E8}\u{95E8}\u{4E0D}\u{5B58}\u{5728}\u{FF1A}".$deptId);
            }
        }
    }

    private function assertPrimaryInExistingLinks(int $companyId, int $iamUserId, int $primaryDeptId): void
    {
        $exists = OrgUserDept::query()
            ->where('company_id', $companyId)
            ->where('iam_user_id', $iamUserId)
            ->where('dept_id', $primaryDeptId)
            ->exists();

        if (! $exists) {
            throw new OrgMemberConflictException("\u{4e3b}\u{90e8}\u{95e8}\u{5fc5}\u{987b}\u{662f}\u{5df2}\u{52a0}\u{5165}\u{7684}\u{90e8}\u{95e8}");
        }
    }

    /**
     * @param  list<array{dept_id: int, is_dept_head: bool}>  $departments
     */
    private function applyDepartmentRows(
        int $companyId,
        int $iamUserId,
        array $departments,
        int $primaryDeptId
    ): void {
        foreach ($departments as $row) {
            $deptId = (int) $row['dept_id'];
            OrgUserDept::query()->create([
                'company_id' => $companyId,
                'iam_user_id' => $iamUserId,
                'dept_id' => $deptId,
                'is_primary' => $deptId === $primaryDeptId,
                'is_dept_head' => (bool) $row['is_dept_head'],
                'joined_at' => now(),
            ]);
        }

        $this->enforceSinglePrimary($companyId, $iamUserId, $primaryDeptId);
    }

    private function setPrimaryDepartment(int $companyId, int $iamUserId, int $primaryDeptId): DeptSyncResult
    {
        $links = OrgUserDept::query()
            ->where('company_id', $companyId)
            ->where('iam_user_id', $iamUserId)
            ->get();

        $updated = [];
        foreach ($links as $link) {
            $shouldBePrimary = (int) $link->dept_id === $primaryDeptId;
            if ((bool) $link->is_primary !== $shouldBePrimary) {
                $updated[] = [
                    'dept_id' => (int) $link->dept_id,
                    'is_dept_head_changed' => false,
                    'is_primary_changed' => true,
                ];
            }
        }

        if ($updated === []) {
            return new DeptSyncResult();
        }

        $this->enforceSinglePrimary($companyId, $iamUserId, $primaryDeptId);

        return new DeptSyncResult([], [], $updated);
    }

    private function enforceSinglePrimary(int $companyId, int $iamUserId, int $primaryDeptId): void
    {
        OrgUserDept::query()
            ->where('company_id', $companyId)
            ->where('iam_user_id', $iamUserId)
            ->update(['is_primary' => false]);

        OrgUserDept::query()
            ->where('company_id', $companyId)
            ->where('iam_user_id', $iamUserId)
            ->where('dept_id', $primaryDeptId)
            ->update(['is_primary' => true]);
    }

    private function assertEmployeeNoAvailable(int $companyId, string $employeeNo, ?int $excludeIamUserId = null): void
    {
        if ($employeeNo === '') {
            return;
        }

        $q = IamUser::query()
            ->where('company_id', $companyId)
            ->where('employee_no', $employeeNo);

        if ($excludeIamUserId !== null) {
            $q->where('id', '!=', $excludeIamUserId);
        }

        if ($q->exists()) {
            throw new OrgMemberConflictException("\u{5DE5}\u{53F7}\u{5728}\u{672C}\u{4F01}\u{4E1A}\u{5DF2}\u{5B58}\u{5728}");
        }
    }

    private function findIamUser(int $companyId, int $iamUserId): IamUser
    {
        /** @var IamUser|null $iam */
        $iam = IamUser::query()
            ->where('company_id', $companyId)
            ->where('id', $iamUserId)
            ->first();

        if ($iam === null) {
            throw new OrgMemberNotFoundException("\u{6210}\u{5458}\u{4E0D}\u{5B58}\u{5728}");
        }

        return $iam;
    }

    private function assertValidPermissionLevel(string $level): void
    {
        if (! in_array($level, [
            IamUser::PERMISSION_SUPER_ADMIN,
            IamUser::PERMISSION_ADMIN,
            IamUser::PERMISSION_EMPLOYEE,
        ], true)) {
            throw new OrgMemberConflictException("\u{89D2}\u{8272}\u{6743}\u{9650}\u{65E0}\u{6548}");
        }
    }

    /**
     * @return \Illuminate\Database\Eloquent\Builder<IamUser>
     */
    private function buildMembersQuery(
        int $companyId,
        ?int $deptId,
        ?string $keyword,
        ?string $permissionLevel,
        bool $manageFields = true
    ): \Illuminate\Database\Eloquent\Builder {
        $q = IamUser::query()
            ->where('company_id', $companyId);

        if ($deptId !== null && $deptId > 0) {
            $deptIds = $this->orgDepts->subtreeDeptIds($companyId, $deptId);
            $iamUserIds = OrgUserDept::query()
                ->where('company_id', $companyId)
                ->whereIn('dept_id', $deptIds)
                ->distinct()
                ->pluck('iam_user_id');
            $q->whereIn('id', $iamUserIds);
        }

        if (is_string($keyword) && trim($keyword) !== '') {
            $this->applyKeywordFilter($q, $companyId, $keyword, $manageFields);
        }

        if ($manageFields && is_string($permissionLevel) && $permissionLevel !== '') {
            $levels = $this->parsePermissionLevels($permissionLevel);
            if ($levels === []) {
                // 非法值：不匹配任何成员
                $q->whereRaw('1 = 0');
            } elseif (count($levels) === 1) {
                $q->where('permission_level', $levels[0]);
            } else {
                $q->whereIn('permission_level', $levels);
            }
        }

        return $q;
    }

    /**
     * 解析 permission_level 查询参数：支持单值或逗号分隔多值（如 admin,super_admin）。
     *
     * @return list<string>
     */
    private function parsePermissionLevels(string $raw): array
    {
        $allowed = [
            IamUser::PERMISSION_SUPER_ADMIN,
            IamUser::PERMISSION_ADMIN,
            IamUser::PERMISSION_EMPLOYEE,
        ];
        $parts = preg_split('/\s*,\s*/', trim($raw)) ?: [];
        $out = [];
        foreach ($parts as $part) {
            if (! is_string($part) || $part === '') {
                continue;
            }
            if (! in_array($part, $allowed, true)) {
                continue;
            }
            $out[$part] = true;
        }

        return array_keys($out);
    }

    /**
     * @param  \Illuminate\Database\Eloquent\Builder<IamUser>  $query
     */
    private function applyKeywordFilter(
        \Illuminate\Database\Eloquent\Builder $query,
        int $companyId,
        string $keyword,
        bool $includeMobile = true
    ): void {
        $trimmed = trim($keyword);
        if ($trimmed === '') {
            return;
        }

        $kw = '%'.addcslashes($trimmed, '%_\\').'%';
        $mobileUserIds = $includeMobile
            ? $this->usersService->searchUserIdsByMobileKeyword($companyId, $trimmed)
            : [];

        $query->where(function ($inner) use ($kw, $mobileUserIds): void {
            $inner->where('display_name', 'like', $kw)
                ->orWhere('employee_no', 'like', $kw);

            if ($mobileUserIds !== []) {
                $inner->orWhereIn('user_id', $mobileUserIds);
            }
        });
    }

    /**
     * @param  Collection<int, IamUser>  $iamUsers
     * @return list<array<string, mixed>>
     */
    private function buildListItems(int $companyId, Collection $iamUsers, bool $manageFields = true): array
    {
        if ($iamUsers->isEmpty()) {
            return [];
        }

        $iamIds = $iamUsers->pluck('id')->all();
        $userIds = $iamUsers->pluck('user_id')->all();
        $creatorUserId = $manageFields ? $this->resolveCreatorUserId($companyId) : 0;

        $links = OrgUserDept::query()
            ->where('company_id', $companyId)
            ->whereIn('iam_user_id', $iamIds)
            ->get()
            ->groupBy('iam_user_id');

        $deptIds = $links->flatten()->pluck('dept_id')->unique()->all();
        $deptNames = OrgDept::query()
            ->where('company_id', $companyId)
            ->whereIn('id', $deptIds)
            ->pluck('name', 'id')
            ->all();

        $profiles = $this->usersService->batchProfiles($userIds, $companyId);
        if (! $manageFields) {
            foreach ($profiles as $userId => $profile) {
                $profiles[$userId] = [
                    'member_status' => $profile['member_status'] ?? null,
                ];
            }
        }

        $transferHistorySet = [];
        if ($manageFields) {
            $transferHistoryIamIds = OrgMemberTransferLog::query()
                ->where('company_id', $companyId)
                ->whereIn('iam_user_id', $iamIds)
                ->where('transfer_type', '<>', OrgMemberTransferLog::TYPE_ADD_DEPT)
                ->pluck('iam_user_id')
                ->unique()
                ->map(static fn ($id): int => (int) $id)
                ->values()
                ->all();
            $transferHistorySet = array_fill_keys($transferHistoryIamIds, true);
        }

        $items = [];
        foreach ($iamUsers as $iam) {
            $userLinks = $links->get($iam->id, collect());
            $departments = [];
            foreach ($userLinks as $link) {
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

            $profile = $profiles[(int) $iam->user_id] ?? null;
            $hasTransferHistory = isset($transferHistorySet[(int) $iam->id]);
            $items[] = $this->formatMember(
                $iam,
                $departments,
                $deptNames,
                $profile,
                $hasTransferHistory,
                $creatorUserId,
                $manageFields
            );
        }

        if (! $manageFields) {
            return $items;
        }

        $userIds = array_map(static fn (array $item): int => (int) $item['user_id'], $items);
        $oaBoundMap = [];
        $oaOpenidMap = [];
        try {
            $bindService = app(\App\Domain\Weixin\WeixinMemberBindService::class);
            $oaBoundMap = $bindService->mapBoundByUserIds($userIds);
            $oaOpenidMap = $bindService->mapOpenidsByUserIds($userIds);
        } catch (\Throwable) {
            $oaBoundMap = [];
            $oaOpenidMap = [];
        }
        foreach ($items as &$item) {
            $uid = (int) $item['user_id'];
            $item['weixin_oa_bound'] = (bool) ($oaBoundMap[$uid] ?? false);
            $item['weixin_oa_openid'] = $oaOpenidMap[$uid] ?? null;
        }
        unset($item);

        return $items;
    }

    private function resolveCreatorUserId(int $companyId): int
    {
        if ($companyId <= 0) {
            return 0;
        }

        return (int) (Company::query()->whereKey($companyId)->value('creator_user_id') ?? 0);
    }

    /**
     * @return array{user_id: int, display_name: string, permission_level: string, avatar_file_id: int|null}|null
     */
    public function platformUserProfile(int $companyId, int $platformUserId): ?array
    {
        if ($companyId <= 0 || $platformUserId <= 0) {
            return null;
        }

        /** @var IamUser|null $iam */
        $iam = IamUser::query()
            ->where('company_id', $companyId)
            ->where('user_id', $platformUserId)
            ->first();

        if ($iam === null) {
            return null;
        }

        return [
            'user_id' => (int) $iam->user_id,
            'display_name' => (string) $iam->display_name,
            'permission_level' => (string) $iam->permission_level,
            'avatar_file_id' => $iam->avatar_file_id !== null ? (int) $iam->avatar_file_id : null,
        ];
    }

    /**
     * @param  list<array{dept_id: int, dept_name: string, is_primary: bool, is_dept_head: bool}>  $departments
     * @param  array<int, string>  $deptNames
     * @param  array{id: int, mobile: string|null, wechat_bound: bool, member_status: string|null}|null  $profile
     * @return array<string, mixed>
     */
    private function formatMember(
        IamUser $iam,
        array $departments,
        array $deptNames,
        ?array $profile,
        bool $hasTransferHistory = false,
        int $creatorUserId = 0,
        bool $manageFields = true
    ): array {
        $primaryName = null;
        if ($iam->primary_dept_id !== null) {
            $primaryName = $deptNames[(int) $iam->primary_dept_id] ?? null;
        }

        $userId = (int) $iam->user_id;

        if (! $manageFields) {
            $selectorDepartments = [];
            foreach ($departments as $row) {
                $selectorDepartments[] = [
                    'dept_id' => (int) $row['dept_id'],
                    'dept_name' => (string) ($row['dept_name'] ?? ''),
                    'is_primary' => (bool) $row['is_primary'],
                ];
            }

            return [
                'id' => (int) $iam->id,
                'user_id' => $userId,
                'display_name' => $iam->display_name,
                'avatar_file_id' => $iam->avatar_file_id !== null ? (int) $iam->avatar_file_id : null,
                'employee_no' => $iam->employee_no,
                'member_status' => $profile['member_status'] ?? null,
                'primary_dept_id' => $iam->primary_dept_id !== null ? (int) $iam->primary_dept_id : null,
                'primary_department_name' => $primaryName,
                'departments' => $selectorDepartments,
            ];
        }

        return [
            'id' => (int) $iam->id,
            'user_id' => $userId,
            'display_name' => $iam->display_name,
            'avatar_file_id' => $iam->avatar_file_id !== null ? (int) $iam->avatar_file_id : null,
            'employee_no' => $iam->employee_no,
            'email' => $iam->email,
            'permission_level' => $iam->permission_level,
            'primary_dept_id' => $iam->primary_dept_id !== null ? (int) $iam->primary_dept_id : null,
            'primary_department_name' => $primaryName,
            'mobile' => $profile['mobile'] ?? null,
            'wechat_bound' => (bool) ($profile['wechat_bound'] ?? false),
            'weixin_oa_bound' => false,
            'weixin_oa_openid' => null,
            'member_status' => $profile['member_status'] ?? null,
            'has_transfer_history' => $hasTransferHistory,
            'is_creator' => $creatorUserId > 0 && $userId === $creatorUserId,
            'departments' => $departments,
        ];
    }

    /**
     * @return array{avatar_file_id: int|null}|null
     */
    public function getAvatarFileId(int $companyId, int $platformUserId): ?array
    {
        if ($companyId <= 0 || $platformUserId <= 0) {
            return null;
        }

        $iam = IamUser::query()
            ->where('company_id', $companyId)
            ->where('user_id', $platformUserId)
            ->whereNull('deleted_at')
            ->first(['avatar_file_id']);

        if ($iam === null) {
            return null;
        }

        return [
            'avatar_file_id' => $iam->avatar_file_id !== null ? (int) $iam->avatar_file_id : null,
        ];
    }

    public function updateAvatarFileId(int $companyId, int $platformUserId, int $fileId): bool
    {
        if ($companyId <= 0 || $platformUserId <= 0 || $fileId <= 0) {
            return false;
        }

        $updated = IamUser::query()
            ->where('company_id', $companyId)
            ->where('user_id', $platformUserId)
            ->whereNull('deleted_at')
            ->update(['avatar_file_id' => $fileId]);

        return $updated > 0;
    }
}
