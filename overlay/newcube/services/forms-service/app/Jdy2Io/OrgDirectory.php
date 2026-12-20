<?php

namespace App\Jdy2Io;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * jdy2 overlay（第四波 Z1）：导入时按姓名找成员、按名称找部门（只在本企业的租户库里找）。
 *
 * 成员字段存的是 {id: iam_user.id, name}（和页面选人组件一样，见 member-field-view.vue「id 取 iam_user_id」）；
 * 部门字段存的是 {id: org_dept.id, name}。和审批服务一样直接读租户库的 iam_user / org_dept（不走 HTTP）。
 *
 * 成员可以写「姓名」「工号」或「姓名(工号)」；重名又没写工号就报错，不替用户猜。
 * 部门可以写「部门名」或带上级的「上级/部门」（/ 或 > 分隔）；重名又没写上级就报错。
 */
final class OrgDirectory
{
    /** @var array<string, list<array{id: string, name: string, no: string, active: bool}>>|null 姓名 => 成员 */
    private ?array $membersByName = null;

    /** @var array<string, array{id: string, name: string, no: string, active: bool}> 工号 => 成员 */
    private array $membersByNo = [];

    /** @var array<int, array{id: int, name: string, parent: int}>|null */
    private ?array $depts = null;

    public function __construct(private readonly string $conn) {}

    /** @return array{0: ?array{id: string, name: string}, 1: ?string} [成员, 错误] */
    public function member(string $text): array
    {
        $this->loadMembers();
        $text = trim($text);
        $no = '';
        $name = $text;
        if (! isset($this->membersByName[$text])
            && preg_match('/^(.+?)\s*[（(]\s*([^（）()]+?)\s*[）)]$/u', $text, $m) === 1) {
            $name = trim($m[1]);
            $no = trim($m[2]);
        }
        if ($no !== '') {
            $hit = $this->membersByNo[mb_strtolower($no)] ?? null;
            if ($hit === null || ($name !== '' && $hit['name'] !== $name)) {
                return [null, "找不到成员「{$text}」"];
            }

            return [['id' => $hit['id'], 'name' => $hit['name']], null];
        }
        $list = $this->membersByName[$name] ?? [];
        if ($list === [] && isset($this->membersByNo[mb_strtolower($name)])) {
            $hit = $this->membersByNo[mb_strtolower($name)];

            return [['id' => $hit['id'], 'name' => $hit['name']], null];
        }
        if ($list === []) {
            return [null, "找不到成员「{$text}」"];
        }
        if (count($list) > 1) {
            $active = array_values(array_filter($list, static fn (array $m): bool => $m['active']));
            if (count($active) === 1) {
                $list = $active;
            } else {
                return [null, "成员「{$text}」有重名，请写成「姓名(工号)」"];
            }
        }

        return [['id' => $list[0]['id'], 'name' => $list[0]['name']], null];
    }

    /** @return array{0: ?array{id: string, name: string}, 1: ?string} [部门, 错误] */
    public function department(string $text): array
    {
        $this->loadDepts();
        $parts = array_values(array_filter(array_map('trim', preg_split('#\s*[/>＞／]\s*#u', trim($text)) ?: []), static fn (string $p): bool => $p !== ''));
        if ($parts === []) {
            return [null, "找不到部门「{$text}」"];
        }
        $leaf = array_pop($parts);
        $candidates = array_values(array_filter($this->depts ?? [], static fn (array $d): bool => $d['name'] === $leaf));
        if ($parts !== []) {
            $candidates = array_values(array_filter($candidates, function (array $d) use ($parts): bool {
                $chain = $this->ancestorNames($d['id']);

                return count($chain) >= count($parts) && array_slice($chain, -count($parts)) === $parts;
            }));
        }
        if ($candidates === []) {
            return [null, "找不到部门「{$text}」"];
        }
        if (count($candidates) > 1) {
            return [null, "部门「{$text}」有重名，请写成「上级部门/部门」"];
        }

        return [['id' => (string) $candidates[0]['id'], 'name' => $candidates[0]['name']], null];
    }

    /** @return list<string> 从根到父（不含自己） */
    private function ancestorNames(int $id): array
    {
        $out = [];
        $guard = 0;
        $cur = $this->depts[$id]['parent'] ?? 0;
        while ($cur > 0 && isset($this->depts[$cur]) && $guard < 64) {
            array_unshift($out, $this->depts[$cur]['name']);
            $cur = $this->depts[$cur]['parent'];
            $guard++;
        }

        return $out;
    }

    private function loadMembers(): void
    {
        if ($this->membersByName !== null) {
            return;
        }
        $this->membersByName = [];
        if (! Schema::connection($this->conn)->hasTable('iam_user')) {
            return;
        }
        $rows = DB::connection($this->conn)->table('iam_user')->whereNull('deleted_at')
            ->select(['id', 'display_name', 'employee_no', 'employment_status'])->orderBy('id')->limit(50000)->get();
        foreach ($rows as $r) {
            $name = trim((string) ($r->display_name ?? ''));
            $m = ['id' => (string) $r->id, 'name' => $name, 'no' => trim((string) ($r->employee_no ?? '')), 'active' => (int) ($r->employment_status ?? 1) === 1];
            if ($name !== '') {
                $this->membersByName[$name][] = $m;
            }
            if ($m['no'] !== '') {
                $this->membersByNo[mb_strtolower($m['no'])] = $m;
            }
        }
    }

    private function loadDepts(): void
    {
        if ($this->depts !== null) {
            return;
        }
        $this->depts = [];
        if (! Schema::connection($this->conn)->hasTable('org_dept')) {
            return;
        }
        $rows = DB::connection($this->conn)->table('org_dept')->whereNull('deleted_at')
            ->select(['id', 'name', 'parent_id'])->orderBy('id')->limit(50000)->get();
        foreach ($rows as $r) {
            $this->depts[(int) $r->id] = ['id' => (int) $r->id, 'name' => trim((string) $r->name), 'parent' => (int) ($r->parent_id ?? 0)];
        }
    }

    /** 用户 id（平台 user_id）=> 姓名，给「导入导出记录」显示操作人 */
    public static function namesByUserIds(string $conn, array $userIds): array
    {
        $userIds = array_values(array_unique(array_filter(array_map('intval', $userIds), static fn (int $i): bool => $i > 0)));
        if ($userIds === [] || ! Schema::connection($conn)->hasTable('iam_user')) {
            return [];
        }
        $out = [];
        foreach (DB::connection($conn)->table('iam_user')->whereIn('user_id', $userIds)->select(['user_id', 'display_name'])->get() as $r) {
            $out[(int) $r->user_id] = (string) $r->display_name;
        }

        return $out;
    }
}
