<?php

namespace App\Domain\Actions\Data;

use App\Acl\CompanyProbe;

/**
 * 按姓名找成员、按名称找部门。重名不替用户猜。值的形状和页面选人组件一样：{id, name}，成员 id 是企业内的成员编号。
 */
class OrgLookup
{
    /** @var list<array{id: int, name: string, path: string}>|null */
    private ?array $depts = null;

    /** @var array<string, array{0: ?array{id: string, name: string}, 1: ?string}> */
    private array $members = [];

    public function __construct(private readonly CompanyProbe $probe, private readonly int $companyId, private readonly int $userId) {}

    /** @return array{0: ?array{id: string, name: string}, 1: ?string} [成员, 错误] */
    public function member(string $text): array
    {
        $text = trim($text);

        return $this->members[$text] ??= $this->findMember($text);
    }

    /** @return array{0: ?array{id: string, name: string}, 1: ?string} [部门, 错误] */
    public function department(string $text): array
    {
        $parts = array_values(array_filter(array_map('trim', preg_split('#\s*[/>＞／]\s*#u', trim($text)) ?: []), static fn (string $p): bool => $p !== ''));
        if ($parts === []) {
            return [null, '没有写部门名称'];
        }
        $path = implode('/', $parts);
        $leaf = (string) end($parts);
        $hits = array_values(array_filter($this->departments(), static fn (array $d): bool => $d['name'] === $leaf && str_ends_with('/'.$d['path'], '/'.$path)));
        if ($hits === []) {
            return [null, "找不到部门「{$text}」"];
        }
        if (count($hits) > 1) {
            return [null, "有 ".count($hits)." 个部门都叫「{$text}」，请写成「上级部门/部门」"];
        }

        return [['id' => (string) $hits[0]['id'], 'name' => $hits[0]['name']], null];
    }

    /** @return array{0: ?array{id: string, name: string}, 1: ?string} */
    private function findMember(string $text): array
    {
        if ($text === '') {
            return [null, '没有写成员姓名'];
        }
        // 「张三（销售部）」：括号里写部门用来区分重名
        $name = $text;
        $dept = '';
        if (preg_match('/^(.+?)\s*[（(]\s*([^（）()]+?)\s*[）)]$/u', $text, $m) === 1) {
            [$name, $dept] = [trim($m[1]), trim($m[2])];
        }
        $hits = array_values(array_filter(
            $this->probe->members($this->companyId, $this->userId, $name),
            static fn (array $m): bool => (int) $m['id'] > 0 && trim((string) $m['display_name']) === $name
                && ($dept === '' || (string) $m['primary_department_name'] === $dept),
        ));
        if ($hits === []) {
            return [null, "找不到成员「{$text}」"];
        }
        if (count($hits) > 1) {
            return [null, "有 ".count($hits)." 个成员都叫「{$name}」，请写成「{$name}（部门名）」"];
        }

        return [['id' => (string) $hits[0]['id'], 'name' => $name], null];
    }

    /** @return list<array{id: int, name: string, path: string}> */
    private function departments(): array
    {
        if ($this->depts !== null) {
            return $this->depts;
        }
        [$status, $body] = $this->probe->forward($this->companyId, $this->userId, 'GET', '/api/v1/org/depts/tree');
        $out = [];
        $walk = static function (array $nodes, string $prefix, int $depth) use (&$walk, &$out): void {
            foreach ($nodes as $n) {
                if (! is_array($n) || (int) ($n['id'] ?? 0) <= 0 || $depth > 30) {
                    continue;
                }
                $name = trim((string) ($n['name'] ?? ''));
                $path = $prefix === '' ? $name : $prefix.'/'.$name;
                $out[] = ['id' => (int) $n['id'], 'name' => $name, 'path' => $path];
                $walk(is_array($n['children'] ?? null) ? $n['children'] : [], $path, $depth + 1);
            }
        };
        $walk($status === 200 && is_array($body['items'] ?? null) ? $body['items'] : [], '', 0);

        return $this->depts = $out;
    }
}
