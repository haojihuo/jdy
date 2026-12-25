<?php
/**
 * 列出这台上实际有哪些表、集合、附件业务域、文件目录，给 php artisan release:data-check 核对（契约 67 §9.1）。
 * 只读：只查表名、列名、业务域名和目录名，不看内容。要用 root 跑：
 *   php /opt/jdy2/bin/release-data-scan.php | (cd /opt/jdy2/billing-service && runuser -u nginx -- php artisan release:data-check)
 * 库只看 jdy2_ 开头的，和每晚的库备份同一个范围。查不到的那一类不写收尾行，核对那边会当成没查全。
 */
$root = rtrim($argv[1] ?? '/opt/jdy2', '/');
$reg = rtrim($argv[2] ?? $root, '/');   // 登记文件在哪，平时和上面一样
$run = static function (string $cmd): ?array {
    exec($cmd.' 2>/dev/null', $out, $code);

    return $code === 0 ? $out : null;
};
$say = static function (string $kind, ?array $rows): void {
    if ($rows === null) {
        fwrite(STDERR, "$kind 查不到\n");

        return;
    }
    foreach ($rows as $r) {
        echo $kind, "\t", $r, "\n";
    }
    echo "ok\t$kind\t", count($rows), "\n";
};
$mysql = getenv('SCAN_MYSQL') ?: 'mysql';
$say('mysql', $run($mysql.' -N -e '.escapeshellarg("set session group_concat_max_len=1000000; select t.table_schema, t.table_name, group_concat(c.column_name order by c.ordinal_position) from information_schema.tables t join information_schema.columns c on c.table_schema=t.table_schema and c.table_name=t.table_name where t.table_schema like 'jdy2\\_%' group by t.table_schema, t.table_name")));
$say('oss', $run($mysql.' -N -e '.escapeshellarg("select '', if(ifnull(biz_domain,'')='','(无)',biz_domain) d from jdy2_newcube_oss.oss_files group by d")));
$mongo = $run((getenv('SCAN_MONGO') ?: 'mongosh --quiet').' --eval '.escapeshellarg('db.adminCommand({listDatabases:1}).databases.map(d=>d.name).filter(n=>/^jdy2_/.test(n)).forEach(n=>db.getSiblingDB(n).getCollectionNames().forEach(c=>print(n+"\t"+c)))'));
$say('mongo', $mongo === null ? null : array_values(array_filter($mongo, static fn (string $l): bool => $l !== '')));
// 没装 PostgreSQL 就是没有；装了查不到才算没查全
$pg = [];
if ($run('command -v psql') !== null) {
    $dbs = $run('cd /tmp && runuser -u postgres -- psql -qAtX -d postgres -c '.escapeshellarg("select datname from pg_database where datname like 'jdy2\\_%'"));
    foreach ($dbs ?? [] as $d) {
        $t = $run('cd /tmp && runuser -u postgres -- psql -qAtX -d '.escapeshellarg($d).' -c '.escapeshellarg("select table_name from information_schema.tables where table_schema not in ('pg_catalog','information_schema')"));
        $pg = $t === null || $pg === null ? null : [...$pg, ...array_map(static fn (string $x): string => "$d\t$x", $t)];
    }
    $pg = $dbs === null ? null : $pg;
}
$say('pg', $pg);
// 目录：从各服务的 storage/app 和几处单独放文件的地方往下走，碰到登记过的就停，碰到没登记的写出来
$want = [];
foreach (glob("$reg/{*,newcube/*,newcube/services/*,overlay/newcube/*,overlay/newcube/services/*}/jdy2-data.json", GLOB_BRACE) as $f) {
    foreach (json_decode((string) file_get_contents($f), true)['stores'] ?? [] as $x) {
        ($x['kind'] ?? '') === 'dir' && $want[] = explode('/', trim($x['name'], '/'));
    }
}
$fit = static function (string $part, string $rule): bool {
    return preg_match('~^'.strtr(preg_quote($rule, '~'), ['\{company\}' => '[1-9][0-9]*', '\{num\}' => '[0-9]+', '\{batch\}' => '[^/]+']).'$~Du', $part) === 1;
};
$dirs = [];
$ok = true;
$walk = function (string $rel) use (&$walk, &$dirs, &$ok, $root, $want, $fit): void {
    $parts = explode('/', $rel);
    foreach ($want as $w) {
        if (count($w) === count($parts) && array_filter(array_map($fit, $parts, $w)) === array_fill(0, count($w), true)) {
            $dirs[] = $rel;

            return;
        }
    }
    $p = str_starts_with($rel, 'opt/jdy2/') ? $root.substr($rel, 8) : '/'.$rel;
    $deeper = array_filter($want, static fn (array $w): bool => count($w) > count($parts) && ! in_array(false, array_map($fit, $parts, array_slice($w, 0, count($parts))), true));
    if (is_dir($p) && ! is_link($p)) {
        $in = @scandir($p);
        if ($in === false) {
            $ok = false;

            return;
        }
        $in = array_diff($in, ['.', '..', '.gitignore', '.runner.lock']);
        if ($in === []) {
            return;   // 空目录，没有东西
        }
        if ($deeper !== [] || preg_match('~(^|/)(storage/app|jdy2-export|site-publish|jianji-data|workspaces|hardsys/build|upload)$~', $rel) === 1) {
            foreach ($in as $n) {
                $walk($rel.'/'.$n);
            }

            return;
        }
    }
    $dirs[] = $rel;
};
$roots = array_merge(...array_map(static fn (string $g): array => glob("$root/$g", GLOB_ONLYDIR), ['*/storage/app', 'newcube/*/storage/app', 'newcube/services/*/storage/app', 'site-publish', 'jianji-data', 'hardsys/workspaces', 'hardsys/build', 'crontab/upload']));
foreach ($roots as $r) {
    preg_match('~^/(src|overlay|backup|git)[^/]*/~', substr($r, strlen($root))) === 1 || $walk('opt/jdy2'.substr($r, strlen($root)));
}
is_dir('/data/jdy2-export') && $walk('data/jdy2-export');
$say('dir', $ok ? array_map(static fn (string $d): string => "\t/$d", $dirs) : null);
