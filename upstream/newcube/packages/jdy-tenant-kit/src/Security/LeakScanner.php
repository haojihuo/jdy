<?php

namespace Jdy2\TenantKit\Security;

use Jdy2\TenantKit\Archive\Jdpkg;
use Jdy2\TenantKit\Archive\ZipGuard;
use Jdy2\TenantKit\Portable\PortablePackage;
use Jdy2\TenantKit\Refs\RefRegistry;
use Jdy2\TenantKit\Store\Db;

/**
 * G2 泄漏扫描（M3 §3.4、04 §1.3）：拿源企业的数据在**整包文本**里精确匹配 —— company_id、系统 / 栏目 / 定义 id、成员 id / 姓名 / 手机 / 邮箱、
 * 部门名、oss 路径与域名；沙箱作品再加客户企业名、客户企业 id、镜像成员、伙伴号段 ≥ 90 亿。
 * 命中且不在放行表里 → error，报出文件和 JSON 路径。这是发现「引用登记表漏项」的唯一可靠手段。
 *
 * 数字用 kit 的 RefRegistry::leakScan / partnerMembers（组合调用，不改 G 的类）：≤100 的小整数不扫（序号、字号、列宽误报太多）；
 * 此外还扫「字符串里夹带的数字」（如 "dashboard_187"、URL 里的 id）和字符串类泄漏（姓名、手机、域名…，子串匹配）。
 */
final class LeakScanner
{
    private RefRegistry $refs;

    public function __construct()
    {
        $this->refs = new RefRegistry();
    }

    /**
     * @param  array{numbers?: array<int, string>, strings?: array<string, string>, partner_floor?: bool, allow?: list<string>}  $needles
     *         numbers：数字 => 说明；strings：文本 => 说明（≥ 2 个字符才扫）；partner_floor：沙箱作品扫伙伴号段；
     *         allow：放行的「文件#JSON 路径」正则（如 '#^manifest\.json\#\$\.package\.publisher#'）
     * @return list<array{level: string, code: string, file: string, path: string, value: string, what: string}>
     */
    public function scan(PortablePackage $pkg, array $needles): array
    {
        $hits = [];
        foreach (Jdpkg::files($pkg) as $file => $bytes) {
            if (! str_ends_with($file, '.json')) {
                continue;
            }
            $data = ZipGuard::decodeJson($bytes, $file);
            foreach ($this->scanData($data, $needles) as $h) {
                $h['file'] = $file;
                if (! $this->allowed($file.'#'.$h['path'], (array) ($needles['allow'] ?? []))) {
                    $hits[] = ['level' => 'error', 'code' => 'LEAK', 'file' => $file, 'path' => $h['path'], 'value' => (string) $h['value'], 'what' => (string) $h['what']];
                }
            }
        }

        return $hits;
    }

    /** @return list<array{path: string, value: string, what: string}> */
    public function scanData(mixed $data, array $needles): array
    {
        $numbers = (array) ($needles['numbers'] ?? []);
        $out = [];
        foreach ($this->refs->leakScan($data, $numbers) as $h) {
            $out[] = ['path' => $h['path'], 'value' => (string) $h['value'], 'what' => $h['what']];
        }
        if ($needles['partner_floor'] ?? false) {
            foreach ($this->refs->partnerMembers($data) as $p) {
                $out[] = ['path' => $p, 'value' => '≥9000000000', 'what' => '伙伴号段成员'];
            }
        }
        $strings = [];
        foreach ((array) ($needles['strings'] ?? []) as $s => $what) {
            $s = (string) $s;
            if (mb_strlen($s) >= 2) {
                $strings[mb_strtolower($s)] = (string) $what;
            }
        }
        $walk = function (mixed $v, string $path) use (&$walk, &$out, $numbers, $strings): void {
            if (is_array($v)) {
                foreach ($v as $k => $x) {
                    $walk($x, $path.'.'.$k);
                }

                return;
            }
            if (! is_string($v) || $v === '' || str_starts_with($v, 'data:')) {
                return;
            }
            if ($numbers !== [] && ! ctype_digit($v) && preg_match_all('/(?<![0-9A-Za-z])(\d{3,19})(?![0-9A-Za-z])/', $v, $m)) {
                foreach ($m[1] as $n) {
                    if (isset($numbers[(int) $n]) && (int) $n > 100) {
                        $out[] = ['path' => $path, 'value' => $n, 'what' => $numbers[(int) $n].'（夹在字符串里）'];
                    }
                }
            }
            if ($strings !== []) {
                $low = mb_strtolower($v);
                foreach ($strings as $s => $what) {
                    if (str_contains($low, $s)) {
                        $out[] = ['path' => $path, 'value' => $s, 'what' => $what];
                    }
                }
            }
        };
        $walk($data, '$');

        return $out;
    }

    private function allowed(string $where, array $allow): bool
    {
        foreach ($allow as $re) {
            if (@preg_match($re, $where) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * 从源企业租户库取扫描词（只读）：系统 / 栏目 / 定义 id、成员 id / 姓名 / 手机 / 邮箱、部门名。
     * 表或列不存在就跳过（上游表结构有差异）；oss 域名、company_id、客户企业名等由调用方补进 numbers / strings。
     *
     * @param  list<int>  $systemIds
     * @return array{numbers: array<int, string>, strings: array<string, string>}
     */
    public static function needlesFromTenant(Db $db, array $systemIds, int $companyId = 0, string $definitionsTable = 'form_designer_definitions', string $columnsTable = 'system_columns'): array
    {
        $numbers = [];
        $strings = [];
        if ($companyId > 100) {
            $numbers[$companyId] = '企业 id';
        }
        foreach ($systemIds as $s) {
            $numbers[(int) $s] = '系统 id';
        }
        $sel = static function (string $sql) use ($db): array {
            try {
                return $db->select($sql);
            } catch (\Throwable) {
                return [];
            }
        };
        if ($systemIds !== [] && $db->hasTable($columnsTable)) {
            foreach ($sel('SELECT id FROM '.$db->q($columnsTable).' WHERE system_app_id IN '.Db::in($systemIds)) as $r) {
                $numbers[(int) $r['id']] = '栏目 id';
            }
        }
        if ($systemIds !== [] && $db->hasTable($definitionsTable)) {
            foreach ($sel('SELECT id FROM '.$db->q($definitionsTable).' WHERE system_id IN '.Db::in($systemIds)) as $r) {
                $numbers[(int) $r['id']] = '表单定义 id';
            }
        }
        if ($db->hasTable('iam_user')) {
            foreach ($sel('SELECT * FROM iam_user LIMIT 20000') as $r) {
                if (isset($r['id'])) {
                    $numbers[(int) $r['id']] = '成员 id';
                }
                foreach (['name' => '成员姓名', 'real_name' => '成员姓名', 'nickname' => '成员昵称', 'mobile' => '成员手机', 'phone' => '成员手机', 'email' => '成员邮箱'] as $col => $what) {
                    $v = trim((string) ($r[$col] ?? ''));
                    if (mb_strlen($v) >= 2) {
                        $strings[$v] = $what;
                    }
                }
            }
        }
        if ($db->hasTable('org_dept')) {
            foreach ($sel('SELECT * FROM org_dept LIMIT 20000') as $r) {
                $v = trim((string) ($r['name'] ?? ''));
                if (mb_strlen($v) >= 2) {
                    $strings[$v] = '部门名';
                }
            }
        }

        return ['numbers' => $numbers, 'strings' => $strings];
    }
}
