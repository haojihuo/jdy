<?php

namespace App\Domain\Composer;

use App\Acl\CompanyProbe;

/**
 * 找同事：只问 company-service 的组织成员接口，带着当前用户的身份问，所以看得到谁由它说了算。
 *
 * 往外只给 编号、名字、部门 和用来区分同名的 label；手机号等其它资料在这里就丢掉。
 * 停用的（member_status=frozen）和已移出企业的不算在内。一次只取一小页，不拉全量名单。
 */
class PeopleDirectory
{
    public const LIMIT = 10;

    private const PATH = '/api/v1/org/members';

    public function __construct(private readonly CompanyProbe $company) {}

    /**
     * 按名字搜。空关键词给前几位。
     *
     * @return array{items: list<array{user_id: int, iam_user_id: int, name: string, department: string, label: string}>, more: bool}
     */
    public function search(int $companyId, int $viewerId, string $keyword, int $limit = self::LIMIT): array
    {
        $keyword = self::clean($keyword, 32);
        // 企业管理员在组织接口里能按手机号搜；这里只许按名字找，免得变成「拿号码反查是谁」
        if (preg_match('/^\+?[\d\s-]{4,}$/', $keyword) === 1) {
            return ['items' => [], 'more' => false];
        }
        $size = $limit * 2;
        $rows = $this->page($companyId, $viewerId, $keyword, $size);
        $people = [];
        foreach ($rows as $row) {
            $p = self::person($row);
            if ($p !== null && ($keyword === '' || mb_stripos($p['name'], $keyword) !== false || strcasecmp($p['employee_no'], $keyword) === 0)) {
                $people[] = $p;
            }
        }
        $total = count($people);
        $picked = array_slice($people, 0, $limit);
        $people = $this->labelled($companyId, $viewerId, $picked, $people);

        return ['items' => array_map(self::public(...), $people), 'more' => count($rows) >= $size || $total > count($picked)];
    }

    /**
     * 名字一字不差的在职同事。
     *
     * @return list<array{user_id: int, iam_user_id: int, name: string, department: string, label: string}>
     */
    public function named(int $companyId, int $viewerId, string $name): array
    {
        $hits = $this->exact($companyId, $viewerId, $name);

        return array_map(self::public(...), self::label($hits));
    }

    /**
     * 在职的企业管理员（超级管理员）。审批没人时用它兜底。
     *
     * @return list<array{user_id: int, iam_user_id: int, name: string, department: string}>
     */
    public function admins(int $companyId, int $viewerId): array
    {
        // 看不到管理员等级的人来问时，上游会忽略这个筛选、也不给等级字段：没写明是超管的一律不算，不能把普通员工当管理员
        $rows = array_filter($this->page($companyId, $viewerId, '', 20, ['permission_level' => 'super_admin']), static fn (array $r): bool => ($r['permission_level'] ?? null) === 'super_admin');
        $out = array_values(array_filter(array_map(self::person(...), $rows)));
        if ($out === []) {
            foreach (array_filter(array_map(self::person(...), $this->page($companyId, $viewerId, '', 100))) as $p) {
                if ($this->company->permissionLevel($companyId, $p['user_id']) === 'super_admin') {
                    $out[] = $p;
                }
                if (count($out) >= 5) {
                    break;
                }
            }
        }

        return array_map(self::public(...), $out);
    }

    /**
     * 核实一个人：在本企业、没停用、两个编号对得上。对不上返回 null；问不到抛 DirectoryUnavailable。
     *
     * @return array{user_id: int, iam_user_id: int, name: string, department: string, employee_no: string}|null
     */
    public function verify(int $companyId, int $viewerId, int $userId, int $iamUserId): ?array
    {
        if ($userId <= 0 || $iamUserId <= 0) {
            return null;
        }
        [$status, $body] = $this->company->forward($companyId, $viewerId, 'GET', self::PATH.'/'.$iamUserId);
        if ($status === 404) {
            return null;
        }
        if ($status !== 200 || ! is_array($body)) {
            throw new DirectoryUnavailable;
        }
        $row = is_array($body['data'] ?? null) ? $body['data'] : $body;
        $p = self::person($row);

        return $p !== null && $p['user_id'] === $userId && $p['iam_user_id'] === $iamUserId ? $p : null;
    }

    /**
     * 这个人在话里可以写成什么：名字；名字 · 部门；名字 · 部门 · 工号（或成员编号）。
     *
     * @param  array{name: string, department: string, employee_no: string, iam_user_id: int}  $p
     * @return list<string>
     */
    public static function labels(array $p): array
    {
        $dept = $p['department'] !== '' ? $p['name'].'·'.$p['department'] : $p['name'];

        return array_values(array_unique([$p['name'], $dept, $dept.'·'.($p['employee_no'] !== '' ? $p['employee_no'] : $p['iam_user_id'])]));
    }

    /** 去掉控制字符、换行、@ 和会被当成格式的括号：名字和部门只能当资料，不能夹带指令 */
    public static function clean(string $raw, int $max = 40): string
    {
        $s = (string) preg_replace('/[\p{C}\p{Z}@<>{}\[\]【】「」『』`"\'\\\\|#]+/u', ' ', mb_scrub($raw, 'UTF-8'));

        return trim(mb_substr(trim($s), 0, $max));
    }

    // ---------- 内部 ----------

    /** 同名的要看全企业，不能只看这一页：搜「张」时第二个张三可能在下一页 */
    private function labelled(int $companyId, int $viewerId, array $picked, array $seen): array
    {
        $labels = [];
        foreach (array_unique(array_column($picked, 'name')) as $name) {
            $same = array_values(array_filter($seen, static fn (array $p): bool => $p['name'] === $name));
            if (count($same) > 1) {
                $same = $this->exact($companyId, $viewerId, $name) ?: $same;
            }
            foreach (self::label($same) as $p) {
                $labels[$p['iam_user_id']] = $p['label'];
            }
        }

        return array_map(static fn (array $p): array => $p + ['label' => $labels[$p['iam_user_id']] ?? $p['name']], $picked);
    }

    private static function label(array $same): array
    {
        foreach ($same as $i => $p) {
            foreach (self::labels($p) as $label) {
                $same[$i]['label'] = $label;
                $clash = array_filter($same, static fn (array $o): bool => $o['iam_user_id'] !== $p['iam_user_id'] && in_array($label, self::labels($o), true));
                if ($clash === []) {
                    break;
                }
            }
        }

        return $same;
    }

    private function exact(int $companyId, int $viewerId, string $name): array
    {
        $name = self::clean($name);
        if ($name === '') {
            return [];
        }

        return array_values(array_filter(
            array_map(self::person(...), $this->page($companyId, $viewerId, $name, 50)),
            static fn (?array $p): bool => $p !== null && $p['name'] === $name,
        ));
    }

    private function page(int $companyId, int $viewerId, string $keyword, int $size, array $where = []): array
    {
        [$status, $body] = $this->company->forward($companyId, $viewerId, 'GET', self::PATH, array_filter(
            ['keyword' => $keyword, 'page' => 1, 'page_size' => $size] + $where,
            static fn ($v): bool => $v !== '',
        ));
        if ($status !== 200 || ! is_array($body)) {
            throw new DirectoryUnavailable;
        }
        $body = is_array($body['data'] ?? null) && ! array_is_list($body['data']) ? $body['data'] : $body;

        return array_values(array_filter(is_array($body['items'] ?? null) ? $body['items'] : [], 'is_array'));
    }

    private static function person(array $row): ?array
    {
        $name = self::clean((string) ($row['display_name'] ?? ''));
        $userId = (int) ($row['user_id'] ?? 0);
        $iam = (int) ($row['id'] ?? 0);
        if ($name === '' || $userId <= 0 || $iam <= 0 || ($row['member_status'] ?? '') === 'frozen') {
            return null;
        }

        return [
            'user_id' => $userId,
            'iam_user_id' => $iam,
            'name' => $name,
            'department' => self::clean((string) ($row['primary_department_name'] ?? '')),
            'employee_no' => self::clean((string) ($row['employee_no'] ?? ''), 24),
        ];
    }

    private static function public(array $p): array
    {
        return array_intersect_key($p, array_flip(['user_id', 'iam_user_id', 'name', 'department', 'label']));
    }
}
