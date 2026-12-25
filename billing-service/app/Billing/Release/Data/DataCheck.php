<?php

namespace App\Billing\Release\Data;

/**
 * 拿登记和真实的库、目录、附件业务域逐个对（契约 67 §9.1）。只看名字和列名，不看内容，不改任何东西。
 * 实际有什么由 bin/release-data-scan.php 列出来：每行「类型\t库\t名字\t列」，每一类最后一行「ok\t类型\t条数」；少了收尾行 = 那一类没查全。
 */
final class DataCheck
{
    /** 这些列名说明表里有企业的东西，不许登记成「没有客户数据」 */
    private const COMPANY = '~^(?:[a-z_]*company_ids?|tenant_id|enterprise_id|cid|t_cid)$~i';

    private const WANT = ['mysql', 'mongo', 'pg', 'oss', 'dir'];

    public function __construct(private readonly Registry $reg) {}

    /** @param iterable<string> $lines @return array{bad: list<string>, note: list<string>, count: array<string, int>} */
    public function run(iterable $lines): array
    {
        $bad = $this->reg->bad;
        $count = $end = $cols = $hit = [];
        foreach ($lines as $l) {
            $p = explode("\t", rtrim($l, "\r\n"));
            if ($p[0] === 'ok') {
                $end[$p[1] ?? ''] = (int) ($p[2] ?? -1);

                continue;
            }
            if (count($p) < 3 || ! in_array($p[0], self::WANT, true)) {
                trim($l) === '' || $bad[] = '看不懂的一行：'.mb_substr($l, 0, 120);

                continue;
            }
            [$kind, $db, $name] = $p;
            $count[$kind] = ($count[$kind] ?? 0) + 1;
            $where = trim($kind.' '.($db === '' ? '' : $db.'.').$name);
            $c = isset($p[3]) && $p[3] !== '' ? explode(',', $p[3]) : [];
            $m = $this->reg->find($kind, $db, $name);
            if (count($m) !== 1) {
                $bad[] = $m === [] ? '没登记：'.$where : '对上了 '.count($m).' 条登记：'.$where;

                continue;
            }
            $x = $m[0];
            $hit[Registry::label($x)] = true;
            $cols[$kind][$x['db'] ?? ''][$x['name']] = $c;
            if (isset($x['none']) && ! isset($x['only_site']) && ($h = preg_grep(self::COMPANY, $c)) !== []) {
                $bad[] = '登记成没有客户数据，但有企业字段 '.implode('、', $h).'：'.$where;
            }
            // 不是客户内容的表：真实的列必须和登记的一字不差。以后多出一列，要重新看过它是不是客户内容
            if (isset($x['export']['internal']) && ($d = [...array_diff($c, $x['export']['fields']), ...array_diff($x['export']['fields'], $c)]) !== []) {
                $bad[] = '登记成不是客户内容，但列和登记的不一样（'.implode('、', $d).'）：'.$where;
            }
            if ($c !== [] && ! isset($x['none']) && $x['name'] !== '(整库)') {
                foreach (['company' => $x['company'], 'system_purge' => $x['system_purge']['do'] ? (isset($x['system_purge']['via']) ? $x['system_purge'] : $x['system_purge']['field']) : '@'] as $k => $f) {
                    $f = is_array($f) ? $f['via'][0]['field'] : $f;
                    str_starts_with($f, '@') || in_array($f, $c, true) || $bad[] = ($k === 'company' ? '认企业' : '认系统').'的字段 '.$f.' 不存在：'.$where;
                }
            }
        }
        foreach (self::WANT as $k) {
            ($end[$k] ?? -1) === ($count[$k] ?? 0) || $bad[] = '「'.$k.'」没查全，不能当作没有';
        }
        foreach ($this->reg->stores as $x) {
            isset($x['none']) || array_push($bad, ...$this->steps($x, $cols));
        }
        $note = [];
        foreach ($this->reg->stores as $x) {
            isset($hit[Registry::label($x)]) || $note[] = Registry::label($x);
        }

        return ['bad' => array_values(array_unique($bad)), 'note' => $note, 'count' => $count];
    }

    /** 经别的表找的，每一步的表和字段都真的有 @return list<string> */
    private function steps(array $x, array $cols): array
    {
        $out = [];
        foreach ([$x['company'], $x['system_purge']['do'] ? $x['system_purge'] : null] as $p) {
            if (! is_array($p) || ! isset($p['via'])) {
                continue;
            }
            $has = null;
            foreach ($p['via'] as $i => $s) {
                [$db, $t] = str_contains($s['table'], '.') ? explode('.', $s['table'], 2) : [$x['db'] ?? '', $s['table']];
                if ($has !== null && ! in_array($s['field'], $has, true)) {
                    $out[] = '第 '.($i + 1).' 步的字段不存在：'.Registry::label($x);
                }
                $has = $cols['mysql'][$db][$t] ?? $cols['mongo'][$db][$t] ?? $cols['mysql']['jdy2_'.strtok(basename($x['name']), '-')][$t] ?? $this->any($cols, $t);
                if ($has === null) {
                    $this->registered($t) || $out[] = '要经 '.$s['table'].' 找，但没有登记这张表：'.Registry::label($x);

                    continue 2;   // 登记了，但这台上还没有，查不了列
                }
                $has === [] || in_array($s['key'], $has, true) || $out[] = '要经 '.$s['table'].'.'.$s['key'].' 找，但没有这个字段：'.Registry::label($x);
            }
            if ($has !== null && $has !== [] && ! in_array($p['field'], $has, true)) {
                $out[] = '最后一张表里没有 '.$p['field'].'：'.Registry::label($x);
            }
        }

        return $out;
    }

    private function any(array $cols, string $table): ?array
    {
        foreach (['mysql', 'mongo'] as $k) {
            foreach ($cols[$k] ?? [] as $ts) {
                if (isset($ts[$table])) {
                    return $ts[$table];
                }
            }
        }

        return null;
    }

    private function registered(string $table): bool
    {
        foreach ($this->reg->stores as $x) {
            if ($x['name'] === $table) {
                return true;
            }
        }

        return false;
    }
}
