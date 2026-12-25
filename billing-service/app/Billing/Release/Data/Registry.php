<?php

namespace App\Billing\Release\Data;

use App\Billing\Release\Export\Excludes;

/**
 * 各服务的数据登记（契约 67 §9.1，文件名 jdy2-data.json）。整家清除、单个系统清理、整包导出的名单核对都以它为准。
 * 这里只读登记、查格式；和真实的库对，见 DataCheck。
 */
final class Registry
{
    /** 每个都要有登记文件，缺一个就算没登记 */
    public const SERVICES = ['ai-service', 'backend', 'billing-service', 'bridge-service', 'company-service', 'crontab', 'custops-service', 'datafactory-service', 'docgen-service', 'forms-service',
        'hardsys', 'installer-service', 'log-service', 'market-service', 'ops-service', 'oss-service', 'page-service', 'partner-service', 'print-service', 'qrstudio', 'rules-service', 'site-service',
        'survey-service', 'users-service', 'weboffice-service', 'workflow-service'];

    /** 导出包里真有的目录和文件（ExportPacker 和各服务的导出程序写的） */
    public const PACKED = ['先看这里.txt', '组织和人员.xlsx', '表单数据/', '流程记录/', '附件/', '流程设计/', '看板/', '二维码/', '数据流结果表/', '数据流结果表/导入的表格/', '地图/', '官网/', 'AI 资料/', '公众号文章/', 'AI 写程序做的系统/', '问卷/', '页面和文档/页面/', '页面和文档/在线文档/'];

    /**
     * 要清除、但不是客户内容的表（export.internal），不进导出包，也不列给客户看。只有写在这里的才认：加一张要改程序、有人审，不能只改登记文件。
     * 只放程序自己记的东西；有客户填的内容、姓名、电话、附件的一律不许放。
     */
    public const INTERNAL = ['jdy2_company_{company}.jdy2_module_locks'];

    private const KINDS = ['mysql', 'mongo', 'pg', 'dir', 'oss'];

    private const MARK = ['{company}' => '[1-9][0-9]*', '{num}' => '[0-9]+', '{batch}' => '[^/]+'];

    /** @var list<array<string, mixed>> */
    public array $stores = [];

    /** @var list<string> 格式不对、缺项的，都按没登记算 */
    public array $bad = [];

    /** @param array<string, string> $files 服务名 => 登记文件内容 */
    public function __construct(array $files, ?string $site = null)
    {
        foreach (self::SERVICES as $s) {
            isset($files[$s]) || $this->bad[] = $s.' 没有登记文件';
        }
        foreach ($files as $service => $text) {
            $j = json_decode($text, true);
            if (! is_array($j) || ($j['service'] ?? null) !== $service || ($j['format'] ?? null) !== 1 || ! is_array($j['stores'] ?? null)) {
                $this->bad[] = $service.' 的登记文件看不懂';

                continue;
            }
            foreach ($j['stores'] as $i => $x) {
                $why = is_array($x) ? self::wrong($x) : '不是一条登记';
                if ($why !== null) {
                    $this->bad[] = $service.' 第 '.($i + 1).' 条（'.(is_array($x) ? self::label($x) : '').'）：'.$why;

                    continue;
                }
                if (isset($x['only_site']) && $x['only_site'] !== $site) {
                    continue;   // 只在某个环境认的，别处出现照样算没登记
                }
                $this->stores[] = $x + ['service' => $service, 're' => self::pattern($x)];
            }
        }
        $this->cross();
    }

    /** 一处实际的东西对上了哪几条 @return list<array<string, mixed>> */
    public function find(string $kind, string $db, string $name): array
    {
        return array_values(array_filter($this->stores, static fn (array $x): bool => $x['kind'] === $kind && preg_match($x['re'], $db."\n".$name) === 1));
    }

    public static function label(array $x): string
    {
        return trim(($x['kind'] ?? '').' '.(isset($x['db']) && is_string($x['db']) ? $x['db'].'.' : '').(is_string($x['name'] ?? null) ? $x['name'] : ''));
    }

    private static function pattern(array $x): string
    {
        $re = static fn (string $s): string => strtr(preg_quote($s, '~'), array_combine(array_map(static fn (string $k): string => preg_quote($k, '~'), array_keys(self::MARK)), self::MARK));

        return '~^'.$re($x['db'] ?? '')."\n".($x['name'] === '(整库)' ? '.+' : $re($x['name'])).'$~Du';
    }

    /** 一条登记哪里不对，没问题回 null */
    private static function wrong(array $x): ?string
    {
        $str = static fn (mixed $v): bool => is_string($v) && trim($v) !== '';
        if (! in_array($x['kind'] ?? null, self::KINDS, true) || ! $str($x['name'] ?? null)) {
            return '缺 kind 或 name';
        }
        if (in_array($x['kind'], ['mysql', 'mongo', 'pg'], true) !== $str($x['db'] ?? null)) {
            return '库名不对';
        }
        if (preg_match('~[*%]|\{(?!company\}|num\}|batch\})~', ($x['db'] ?? '').$x['name']) === 1) {
            return '名字里有不认识的占位';
        }
        if (array_key_exists('none', $x)) {
            return $str($x['none']) && ! isset($x['export']) && ! isset($x['company_purge']) ? null : 'none 要写原因，而且不能再写别的';
        }
        if (! $str($x['what'] ?? null)) {
            return '没写这是什么';
        }
        if (! self::path($x['company'] ?? null)) {
            return '没写按哪个字段认企业';
        }
        foreach (['export', 'company_purge', 'system_purge', 'backup'] as $k) {
            $v = $x[$k] ?? null;
            if (! is_array($v) || ! is_bool($v['do'] ?? null)) {
                return '缺 '.$k;
            }
            if (! $v['do'] && (! $str($v['why'] ?? null) || ! $str($v['agreed'] ?? null))) {
                return $k.' 写了不做，但没写原因，或没人同意';
            }
        }
        if (array_key_exists('internal', $x['export']) || array_key_exists('fields', $x['export'])) {
            $f = $x['export']['fields'] ?? null;
            if (! $str($x['export']['internal'] ?? null)) {
                return 'internal 要写为什么不算客户内容';
            }
            if (! in_array(($x['db'] ?? '').'.'.$x['name'], self::INTERNAL, true) || $x['kind'] !== 'mysql') {
                return '不在程序写死的「不是客户内容」名单里，不能写 internal';
            }
            if ($x['export']['do'] || ! $x['company_purge']['do'] || isset($x['export']['exclude']) || isset($x['export']['same_as'])) {
                return 'internal 只能用在要清除、不导出的表上，也不能再写 exclude 或 same_as';
            }
            if (! is_array($f) || ! array_is_list($f) || $f === [] || array_filter($f, $str) !== $f || array_unique($f) !== $f) {
                return 'internal 要在 fields 里写全这张表的列';
            }
        }
        if ($x['system_purge']['do'] && ! self::path(isset($x['system_purge']['via']) ? $x['system_purge'] : ($x['system_purge']['field'] ?? null))) {
            return '没写按哪个字段认系统';
        }
        if (! $x['company_purge']['do'] && $x['system_purge']['do']) {
            return '整家清除都不清，单个系统却要清';
        }
        if ($x['company'] === '@keep' && $x['company_purge']['do']) {
            return '要清除的必须写按哪个字段认企业';
        }

        return ($x['export']['do'] || $x['backup']['do']) && ! $str($x['export']['do'] ? ($x['export']['where'] ?? null) : 'x') ? '没写放在包里哪个目录' : null;
    }

    /** 字段名，或 {via: [{field, table, key}…], field} */
    private static function path(mixed $v): bool
    {
        if (is_string($v)) {
            return trim($v) !== '';
        }
        if (! is_array($v) || ! is_string($v['field'] ?? null) || ! is_array($v['via'] ?? null) || $v['via'] === []) {
            return false;
        }
        foreach ($v['via'] as $s) {
            if (! is_string($s['table'] ?? null) || ! is_string($s['key'] ?? null) || ! is_string($s['field'] ?? null)) {
                return false;
            }
        }

        return true;
    }

    /** 清除的每一样：要么在导出包里，要么在「不包含」名单里，不能都没有，也不能都有（契约 67 §18.11） */
    private function cross(): void
    {
        $codes = array_column(Excludes::now(), 'code');
        $used = [];
        foreach ($this->stores as $x) {
            if (isset($x['none'])) {
                continue;
            }
            $say = fn (string $w) => $this->bad[] = $x['service'].'（'.self::label($x).'）：'.$w;
            $e = $x['export'];
            $code = $e['exclude'] ?? null;
            $same = $e['same_as'] ?? null;
            if ($e['do']) {
                $code === null && $same === null || $say('在包里，又写进了「不包含」名单');
                $hit = array_filter(self::PACKED, static fn (string $p): bool => str_ends_with($p, '/') ? str_starts_with($e['where'], $p) : $e['where'] === $p);
                $hit !== [] || $say('包里没有「'.$e['where'].'」');
                foreach ($e['without'] ?? [] as $c => $fields) {
                    in_array($c, $codes, true) && is_array($fields) && $fields !== [] ? $used[$c] = true : $say('「不包含」名单里没有 '.$c);
                }
            } elseif ($x['company_purge']['do']) {
                if (isset($e['internal'])) {
                    continue;   // 只有 INTERNAL 里的表走得到这里，见 wrong()
                }
                if ($same !== null) {
                    $t = array_filter($this->stores, static fn (array $y): bool => ($y['name'] === $same || ($y['db'] ?? '').'.'.$y['name'] === $same) && ! isset($y['none']) && ! isset($y['export']['same_as']));
                    $code === null && count($t) === 1 || $say('写着和「'.$same.'」是同一份，但找不到那一条');
                } else {
                    in_array($code, $codes, true) && $code !== 'INVOICE' ? $used[$code] = true : $say('会被清除，但包里没有，「不包含」名单里也没有');
                }
            } elseif ($code !== null) {
                $say('不清除的不用写进「不包含」名单');
            }
        }
        foreach (array_diff($codes, array_keys($used), ['INVOICE']) as $c) {
            $this->bad[] = '「不包含」名单里的 '.$c.' 没有任何一条登记对得上';
        }
    }
}
