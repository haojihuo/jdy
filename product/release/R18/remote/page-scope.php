<?php
// 由 page-scope.sh 调，在 page-service 目录里跑。count 只读；clean 去掉清单里的 data_scope 并留底；restore 按留底放回（这期间又有人写过的不动）。不打印页面内容
require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\DB;
[, $cmd, $dir] = $argv;
$tables = ['pg_versions' => '页面版本', 'pg_templates' => '平台模板'];
$has = "JSON_CONTAINS_PATH(manifest,'one','$.data_scope')";
try {
    if ($cmd === 'count') {
        DB::statement('SET SESSION TRANSACTION READ ONLY');
        $n = DB::table('pg_versions')->whereRaw($has)->count();
        echo "清单里有 data_scope 的页面版本 {$n} 个（涉及页面 ".DB::table('pg_versions')->whereRaw($has)->distinct()->count('page_id').' 个），平台模板 '.DB::table('pg_templates')->whereRaw($has)->count()." 个。page-service 是旧版时要 page-scope-clean，否则这些页面存不了\n";
        exit(0);
    }
    if ($cmd === 'clean') {
        DB::transaction(function () use ($tables, $has, $dir) {
            $out = '';
            foreach ($tables as $t => $name) {
                $rows = DB::table($t)->whereRaw($has)->lockForUpdate()->selectRaw("id, JSON_UNQUOTE(JSON_EXTRACT(manifest,'$.data_scope')) v")->get();
                foreach ($rows as $r) {
                    $out .= json_encode([$t, (int) $r->id, $r->v])."\n";
                }
                echo "{$name} 要清 ".count($rows)." 个\n";
            }
            // 先把原值落盘，再改库：改到一半断了，库会整个撤回
            if ($out !== '' && file_put_contents($dir.'/'.date('YmdHis').'-'.bin2hex(random_bytes(3)).'.jsonl', $out) !== strlen($out)) {
                throw new RuntimeException('留底没写成');
            }
            foreach (array_keys($tables) as $t) {
                DB::table($t)->whereRaw($has)->update(['manifest' => DB::raw("JSON_REMOVE(manifest,'$.data_scope')")]);
            }
        });
        foreach (array_keys($tables) as $t) {
            if (DB::table($t)->whereRaw($has)->exists()) {
                throw new RuntimeException('清完还有');
            }
        }
        echo "清完了，原值已留底\n";
        exit(0);
    }
    $n = $skip = 0;
    $files = glob($dir.'/*.jsonl');
    DB::transaction(function () use ($files, $tables, $has, &$n, &$skip) {
        foreach ($files as $f) {
            foreach (file($f, FILE_IGNORE_NEW_LINES) as $l) {
                [$t, $id, $v] = json_decode($l, true, 8, JSON_THROW_ON_ERROR);
                if (! isset($tables[$t]) || ! in_array($v, ['viewer', 'all'], true)) {
                    throw new RuntimeException('留底内容不对');
                }
                $ok = DB::update("UPDATE {$t} SET manifest=JSON_SET(manifest,'$.data_scope',?) WHERE id=? AND NOT {$has}", [$v, $id]);
                $ok ? $n++ : $skip++;
            }
        }
    });
    foreach ($files as $f) {
        rename($f, $f.'.done');
    }
    echo "放回 {$n} 个，跳过 {$skip} 个（已经有设置或版本已不在）\n";
} catch (Throwable $e) {
    fwrite(STDERR, '没做成，库没有改动：'.get_class($e).' '.mb_substr($e instanceof RuntimeException && ! $e instanceof PDOException ? $e->getMessage() : '', 0, 60)."\n");
    exit(1);
}
