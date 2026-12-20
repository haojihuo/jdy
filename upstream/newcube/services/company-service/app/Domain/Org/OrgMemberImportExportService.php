<?php

namespace App\Domain\Org;

use App\Models\Tenant\IamUser;
use Illuminate\Support\Facades\Log;

/**
 * 成员导入 / 导出（P2）：CSV 模板与导出；导入复用 OrgMemberService::create。
 */
class OrgMemberImportExportService
{
    private const MAX_IMPORT_ROWS = 300;

    private const MAX_EXPORT_ROWS = 5000;

    /** @var list<string> */
    public const TEMPLATE_HEADERS = [
        '姓名',
        '手机号',
        '工号',
        '邮箱',
        '部门',
        '是否部门负责人',
        '角色权限',
    ];

    /** @var array<string, string> */
    private const HEADER_ALIASES = [
        '姓名' => 'display_name',
        'name' => 'display_name',
        'display_name' => 'display_name',
        '手机号' => 'mobile',
        'mobile' => 'mobile',
        'phone' => 'mobile',
        '工号' => 'employee_no',
        'employee_no' => 'employee_no',
        '邮箱' => 'email',
        'email' => 'email',
        '部门' => 'department',
        'department' => 'department',
        'dept' => 'department',
        '是否部门负责人' => 'is_dept_head',
        'is_dept_head' => 'is_dept_head',
        '角色权限' => 'permission_level',
        'permission_level' => 'permission_level',
        'permission' => 'permission_level',
    ];

    public function __construct(
        private readonly OrgMemberService $orgMembers,
        private readonly OrgDeptService $orgDepts,
        private readonly UsersServiceClient $usersService
    ) {}

    public function buildTemplateCsv(): string
    {
        $lines = [
            $this->csvLine(self::TEMPLATE_HEADERS),
            $this->csvLine([
                '张三',
                '13800138000',
                'A001',
                'zhangsan@example.com',
                '生产部/A车间',
                '否',
                '员工',
            ]),
        ];

        return $this->withUtf8Bom(implode("\r\n", $lines));
    }

    /**
     * @return array{content: string, filename: string}
     */
    public function buildExportCsv(
        int $companyId,
        ?int $deptId,
        ?string $keyword,
        ?string $permissionLevel
    ): array {
        $items = $this->orgMembers->listForExport($companyId, $deptId, $keyword, $permissionLevel, self::MAX_EXPORT_ROWS);

        $lines = [
            $this->csvLine([
                '姓名',
                '手机号',
                '工号',
                '邮箱',
                '主部门',
                '所属部门',
                '是否部门负责人',
                '角色权限',
                '状态',
                '微信绑定',
            ]),
        ];

        foreach ($items as $item) {
            $primaryName = (string) ($item['primary_department_name'] ?? '');
            $deptNames = [];
            foreach ($item['departments'] ?? [] as $dept) {
                if (! is_array($dept)) {
                    continue;
                }
                $deptNames[] = (string) ($dept['dept_name'] ?? '');
            }

            $lines[] = $this->csvLine([
                (string) ($item['display_name'] ?? ''),
                (string) ($item['mobile'] ?? ''),
                (string) ($item['employee_no'] ?? ''),
                (string) ($item['email'] ?? ''),
                $primaryName,
                implode('、', array_filter($deptNames)),
                $this->resolveIsDeptHeadLabel($item, $deptId),
                $this->permissionLevelLabel((string) ($item['permission_level'] ?? 'employee')),
                $this->memberStatusLabel($item['member_status'] ?? null),
                ! empty($item['wechat_bound']) ? '是' : '否',
            ]);
        }

        $filename = 'org-members-'.date('Ymd-His').'.csv';

        return [
            'content' => $this->withUtf8Bom(implode("\r\n", $lines)),
            'filename' => $filename,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $rawRows
     * @return array{
     *   total: int,
     *   success: int,
     *   failed: int,
     *   errors: list<array{row: int, mobile: string|null, message: string}>
     * }
     */
    public function importRows(int $companyId, int $operatorUserId, array $rawRows): array
    {
        if ($rawRows === []) {
            throw new OrgMemberConflictException("\u{5BFC}\u{5165}\u{6570}\u{636E}\u{4E0D}\u{80FD}\u{4E3A}\u{7A7A}");
        }

        if (count($rawRows) > self::MAX_IMPORT_ROWS) {
            throw new OrgMemberConflictException(
                "\u{5BFC}\u{5165}\u{884C}\u{6570}\u{8D85}\u{51FA}\u{4E0A}\u{9650}\u{FF08}\u{6700}\u{591A}".self::MAX_IMPORT_ROWS."\u{884C}\u{FF09}"
            );
        }

        $errors = [];
        $pending = [];
        $deptIds = [];

        foreach ($rawRows as $index => $rawRow) {
            $rowNo = $index + 1;
            if (! is_array($rawRow)) {
                $errors[] = $this->importError($rowNo, null, "\u{884C}\u{6570}\u{636E}\u{683C}\u{5F0F}\u{65E0}\u{6548}");

                continue;
            }

            try {
                $normalized = $this->normalizeImportRow($rawRow);
                $label = (string) $normalized['department'];
                if (! array_key_exists($label, $deptIds)) {
                    $deptIds[$label] = $this->orgDepts->resolveImportDepartmentId($companyId, $label);
                }
                $pending[] = [
                    'row' => $rowNo,
                    'mobile' => $normalized['mobile'],
                    'payload' => [
                        'mobile' => $normalized['mobile'],
                        'display_name' => $normalized['display_name'],
                        'employee_no' => $normalized['employee_no'] !== '' ? $normalized['employee_no'] : null,
                        'email' => $normalized['email'] !== '' ? $normalized['email'] : null,
                        'permission_level' => $normalized['permission_level'],
                        'dept_id' => $deptIds[$label],
                        'is_dept_head' => $normalized['is_dept_head'],
                    ],
                ];
            } catch (OrgMemberQuotaExceededException|OrgMemberConflictException|OrgDeptNotFoundException|OrgDeptConflictException $e) {
                $errors[] = $this->importError($rowNo, $this->rawMobile($rawRow), $e->getMessage());
            } catch (\Throwable $e) {
                Log::warning('org.member.import_row_failed', [
                    'company_id' => $companyId,
                    'row' => $rowNo,
                    'error' => $e->getMessage(),
                ]);
                $errors[] = $this->importError($rowNo, null, "\u{5BFC}\u{5165}\u{5931}\u{8D25}\u{FF1A}".$e->getMessage());
            }
        }

        $ready = $pending === [] ? [] : $this->resolveImportUsers($companyId, $operatorUserId, $pending, $errors);

        $success = 0;
        if ($ready !== []) {
            $written = $this->orgMembers->persistImportedMembers($companyId, $operatorUserId, $ready);
            $success = (int) ($written['saved'] ?? 0);
            foreach ($written['errors'] ?? [] as $error) {
                if (! is_array($error)) {
                    continue;
                }
                $errors[] = $this->importError(
                    (int) ($error['row'] ?? 0),
                    isset($error['mobile']) ? (string) $error['mobile'] : null,
                    (string) ($error['message'] ?? '')
                );
            }
        }

        usort($errors, static fn (array $left, array $right): int => $left['row'] <=> $right['row']);

        return [
            'total' => count($rawRows),
            'success' => $success,
            'failed' => count($errors),
            'errors' => $errors,
        ];
    }

    /**
     * Lookup and provision before local checks. Ensure only existing accounts that passed those checks.
     *
     * @param  list<array{row: int, mobile: string, payload: array<string, mixed>}>  $pending
     * @param  list<array{row: int, mobile: string|null, message: string}>  $errors
     * @return list<array{row: int, mobile: string, user_id: int, payload: array<string, mixed>}>
     */
    private function resolveImportUsers(int $companyId, int $operatorUserId, array $pending, array &$errors): array
    {
        $mobiles = [];
        foreach ($pending as $row) {
            $mobiles[$row['mobile']] = $row['mobile'];
        }

        try {
            $profiles = $this->usersService->lookupByMobiles(array_values($mobiles), $companyId);
            if (! is_array($profiles)) {
                throw new \RuntimeException('users lookup failed');
            }
        } catch (\Throwable $e) {
            Log::warning('org.member.import_lookup_failed', [
                'company_id' => $companyId,
                'error' => $e->getMessage(),
            ]);
            foreach ($pending as $row) {
                $errors[] = $this->importError($row['row'], $row['mobile'], "\u{5BFC}\u{5165}\u{5931}\u{8D25}\u{FF1A}".$e->getMessage());
            }

            return [];
        }

        $missing = [];
        foreach ($pending as $row) {
            if (! isset($profiles[$row['mobile']]) && ! isset($missing[$row['mobile']])) {
                $missing[$row['mobile']] = [
                    'mobile' => $row['mobile'],
                    'display_name' => (string) $row['payload']['display_name'],
                ];
            }
        }

        $provisioned = [];
        if ($missing !== []) {
            try {
                $provisioned = $this->usersService->provisionByMobiles($companyId, array_values($missing), $operatorUserId);
            } catch (\Throwable $e) {
                Log::warning('org.member.import_provision_failed', [
                    'company_id' => $companyId,
                    'error' => $e->getMessage(),
                ]);
                $kept = [];
                foreach ($pending as $row) {
                    if (isset($missing[$row['mobile']])) {
                        $errors[] = $this->importError($row['row'], $row['mobile'], "\u{65E0}\u{6CD5}\u{4E3A}\u{8BE5}\u{624B}\u{673A}\u{53F7}\u{521B}\u{5EFA}\u{5E73}\u{53F0}\u{8D26}\u{53F7}");
                        continue;
                    }
                    $kept[] = $row;
                }
                $pending = $kept;
                $provisioned = [];
            }
        }

        foreach ($provisioned as $mobile => $result) {
            if (($result['ok'] ?? false) && is_array($result['profile'] ?? null)) {
                $profiles[$mobile] = $result['profile'];
            }
        }

        $accepted = [];
        $ensureItems = [];
        $reservedUserIds = [];
        $reservedEmployeeNos = [];
        foreach ($pending as $row) {
            $mobile = $row['mobile'];
            $profile = $profiles[$mobile] ?? null;
            if (! is_array($profile) || ! isset($profile['id'])) {
                $itemMessage = $provisioned[$mobile]['message'] ?? null;
                $message = is_string($itemMessage) && $itemMessage !== ''
                    ? $itemMessage
                    : "\u{65E0}\u{6CD5}\u{4E3A}\u{8BE5}\u{624B}\u{673A}\u{53F7}\u{521B}\u{5EFA}\u{5E73}\u{53F0}\u{8D26}\u{53F7}";
                $errors[] = $this->importError($row['row'], $mobile, $message);

                continue;
            }

            $userId = (int) $profile['id'];
            if (isset($reservedUserIds[$userId])) {
                $errors[] = $this->importError($row['row'], $mobile, "\u{8BE5}\u{7528}\u{6237}\u{5DF2}\u{662F}\u{672C}\u{4F01}\u{4E1A}\u{6210}\u{5458}");

                continue;
            }

            $employeeNo = isset($row['payload']['employee_no']) ? trim((string) $row['payload']['employee_no']) : '';
            if ($employeeNo !== '' && isset($reservedEmployeeNos[$employeeNo])) {
                $errors[] = $this->importError($row['row'], $mobile, "\u{5DE5}\u{53F7}\u{5728}\u{672C}\u{4F01}\u{4E1A}\u{5DF2}\u{5B58}\u{5728}");

                continue;
            }

            $reservedUserIds[$userId] = true;
            if ($employeeNo !== '') {
                $reservedEmployeeNos[$employeeNo] = true;
            }

            $wasProvisioned = isset($provisioned[$mobile]) && ($provisioned[$mobile]['ok'] ?? false);
            $accepted[] = [
                'row' => $row['row'],
                'mobile' => $mobile,
                'user_id' => $userId,
                'payload' => $row['payload'],
                'needs_ensure' => ! $wasProvisioned,
            ];
        }

        if ($accepted !== []) {
            $screened = $this->orgMembers->screenImportRows($companyId, $accepted);
            foreach ($screened['errors'] as $error) {
                $errors[] = $this->importError((int) $error['row'], (string) $error['mobile'], (string) $error['message']);
            }
            $accepted = [];
            $ensureItems = [];
            foreach ($screened['accepted'] as $row) {
                $accepted[] = $row;
                if (! empty($row['needs_ensure']) && ! isset($ensureItems[(int) $row['user_id']])) {
                    $ensureItems[(int) $row['user_id']] = [
                        'user_id' => (int) $row['user_id'],
                        'permission_level' => (string) $row['payload']['permission_level'],
                    ];
                }
            }
        }

        if ($ensureItems !== []) {
            try {
                $ensured = $this->usersService->ensureCompanyMemberships($companyId, array_values($ensureItems));
            } catch (\Throwable $e) {
                Log::warning('org.member.import_ensure_failed', [
                    'company_id' => $companyId,
                    'error' => $e->getMessage(),
                ]);
                $kept = [];
                foreach ($accepted as $row) {
                    if ($row['needs_ensure']) {
                        $errors[] = $this->importError($row['row'], $row['mobile'], "\u{65E0}\u{6CD5}\u{786E}\u{4FDD}\u{7528}\u{6237}\u{4F01}\u{4E1A}\u{6210}\u{5458}\u{5173}\u{7CFB}");
                        continue;
                    }
                    $kept[] = $row;
                }

                return $this->withoutEnsureFlag($kept);
            }

            $kept = [];
            foreach ($accepted as $row) {
                if (! $row['needs_ensure']) {
                    $kept[] = $row;
                    continue;
                }
                $result = $ensured[$row['user_id']] ?? null;
                if (! is_array($result) || empty($result['ok'])) {
                    $message = is_array($result) && isset($result['message']) && $result['message'] !== ''
                        ? (string) $result['message']
                        : "\u{65E0}\u{6CD5}\u{786E}\u{4FDD}\u{7528}\u{6237}\u{4F01}\u{4E1A}\u{6210}\u{5458}\u{5173}\u{7CFB}";
                    $errors[] = $this->importError($row['row'], $row['mobile'], $message);
                    continue;
                }
                $kept[] = $row;
            }
            $accepted = $kept;
        }

        return $this->withoutEnsureFlag($accepted);
    }

    /**
     * @param  list<array{row: int, mobile: string, user_id: int, payload: array<string, mixed>, needs_ensure: bool}>  $rows
     * @return list<array{row: int, mobile: string, user_id: int, payload: array<string, mixed>}>
     */
    private function withoutEnsureFlag(array $rows): array
    {
        $ready = [];
        foreach ($rows as $row) {
            $ready[] = [
                'row' => $row['row'],
                'mobile' => $row['mobile'],
                'user_id' => $row['user_id'],
                'payload' => $row['payload'],
            ];
        }

        return $ready;
    }

    /**
     * @return array{row: int, mobile: string|null, message: string}
     */
    private function importError(int $row, ?string $mobile, string $message): array
    {
        return [
            'row' => $row,
            'mobile' => $mobile,
            'message' => $message,
        ];
    }

    /**
     * @param  array<string, mixed>  $rawRow
     */
    private function rawMobile(array $rawRow): ?string
    {
        if (isset($rawRow['mobile'])) {
            return (string) $rawRow['mobile'];
        }
        if (isset($rawRow['手机号'])) {
            return (string) $rawRow['手机号'];
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $rawRow
     * @return array{
     *   display_name: string,
     *   mobile: string,
     *   employee_no: string,
     *   email: string,
     *   department: string,
     *   is_dept_head: bool,
     *   permission_level: string
     * }
     */
    private function normalizeImportRow(array $rawRow): array
    {
        $mapped = [];
        foreach ($rawRow as $key => $value) {
            if (! is_string($key)) {
                continue;
            }
            $canonical = self::HEADER_ALIASES[trim($key)] ?? null;
            if ($canonical === null) {
                continue;
            }
            $mapped[$canonical] = is_scalar($value) ? trim((string) $value) : '';
        }

        $displayName = $mapped['display_name'] ?? '';
        $mobile = $mapped['mobile'] ?? '';
        $department = $mapped['department'] ?? '';

        if ($displayName === '') {
            throw new OrgMemberConflictException("\u{59D3}\u{540D}\u{4E0D}\u{80FD}\u{4E3A}\u{7A7A}");
        }
        if ($mobile === '') {
            throw new OrgMemberConflictException("\u{624B}\u{673A}\u{53F7}\u{4E0D}\u{80FD}\u{4E3A}\u{7A7A}");
        }
        if ($department === '') {
            throw new OrgMemberConflictException("\u{90E8}\u{95E8}\u{4E0D}\u{80FD}\u{4E3A}\u{7A7A}");
        }

        return [
            'display_name' => $displayName,
            'mobile' => $mobile,
            'employee_no' => $mapped['employee_no'] ?? '',
            'email' => $mapped['email'] ?? '',
            'department' => $department,
            'is_dept_head' => $this->parseBool($mapped['is_dept_head'] ?? '否'),
            'permission_level' => $this->parsePermissionLevel($mapped['permission_level'] ?? '员工'),
        ];
    }

    private function parsePermissionLevel(string $raw): string
    {
        $value = trim($raw);
        $map = [
            'super_admin' => IamUser::PERMISSION_SUPER_ADMIN,
            'admin' => IamUser::PERMISSION_ADMIN,
            'employee' => IamUser::PERMISSION_EMPLOYEE,
            '超级管理员' => IamUser::PERMISSION_SUPER_ADMIN,
            '管理员' => IamUser::PERMISSION_ADMIN,
            '员工' => IamUser::PERMISSION_EMPLOYEE,
        ];

        if (! isset($map[$value])) {
            throw new OrgMemberConflictException(
                "\u{89D2}\u{8272}\u{6743}\u{9650}\u{65E0}\u{6548}\u{FF1A}".$value."\u{FF08}\u{8BF7}\u{586B}\u{5199}\u{FF1A}\u{8D85}\u{7EA7}\u{7BA1}\u{7406}\u{5458}\u{3001}\u{7BA1}\u{7406}\u{5458}\u{6216}\u{5458}\u{5DE5}\u{FF09}"
            );
        }

        return $map[$value];
    }

    private function parseBool(string $raw): bool
    {
        $value = strtolower(trim($raw));

        return in_array($value, ['1', 'true', 'yes', 'y', '是'], true);
    }

    private function permissionLevelLabel(string $level): string
    {
        return match ($level) {
            IamUser::PERMISSION_SUPER_ADMIN => '超级管理员',
            IamUser::PERMISSION_ADMIN => '管理员',
            default => '员工',
        };
    }

    private function memberStatusLabel(mixed $status): string
    {
        return match ((string) $status) {
            'frozen' => '冻结',
            'disabled' => '禁用',
            'invited' => '已邀请',
            default => '正常',
        };
    }

    /**
     * 与列表页「部门负责人」列一致：按当前导出筛选部门（或主部门）取 is_dept_head。
     *
     * @param  array<string, mixed>  $item
     */
    private function resolveIsDeptHeadLabel(array $item, ?int $contextDeptId): string
    {
        $departments = $item['departments'] ?? [];
        $targetDeptId = ($contextDeptId !== null && $contextDeptId > 0)
            ? $contextDeptId
            : (isset($item['primary_dept_id']) ? (int) $item['primary_dept_id'] : null);

        if ($targetDeptId !== null && $targetDeptId > 0) {
            foreach ($departments as $dept) {
                if (! is_array($dept)) {
                    continue;
                }
                if ((int) ($dept['dept_id'] ?? 0) === $targetDeptId) {
                    return ! empty($dept['is_dept_head']) ? '是' : '否';
                }
            }
        }

        return '否';
    }

    /**
     * @param  list<string>  $fields
     */
    private function csvLine(array $fields): string
    {
        $escaped = array_map(static function (string $field): string {
            if (str_contains($field, '"') || str_contains($field, ',') || str_contains($field, "\n")) {
                return '"'.str_replace('"', '""', $field).'"';
            }

            return $field;
        }, $fields);

        return implode(',', $escaped);
    }

    private function withUtf8Bom(string $content): string
    {
        return "\xEF\xBB\xBF".$content;
    }
}
