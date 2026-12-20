<?php
/**
 * 只读统计：有多少附件判断不了归属（product/fix-handoff/XD-附件.md）。由部署的人在文件服务那台机器上手动跑，本次只写没有执行。
 *
 *   cd <oss-service 目录> && nice -n 19 php <本文件路径> [--disk]
 *
 * 只读：数据库会话设成只读事务，只有 SELECT；--disk 只列目录，不读文件内容、不写盘。
 * 输出只有数量，不打印文件名、地址、企业名、手机号。
 *   不带 --disk：按业务域统计总数、没有上传人的、回收站里的
 *   带   --disk：再核对磁盘上的文件有多少在库里没有记录，库里的记录有多少在盘上找不到（文件多时要几分钟）
 */
if (PHP_SAPI !== 'cli' || ! is_file(getcwd().'/artisan') || ! is_dir(getcwd().'/app/Domain/Oss')) {
    fwrite(STDERR, "请在 oss-service 目录下运行\n");
    exit(2);
}
require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$db = Illuminate\Support\Facades\DB::connection();
$db->statement('SET SESSION TRANSACTION READ ONLY');

$rows = $db->select("SELECT COALESCE(biz_domain,'(空)') d, COUNT(*) n, SUM(created_by IS NULL OR created_by=0) nobody, SUM(deleted_at IS NOT NULL) trashed,
  COUNT(DISTINCT enterprise_id) ents FROM oss_files GROUP BY biz_domain ORDER BY n DESC");
printf("%-28s %10s %12s %10s %8s\n", 'biz_domain', 'total', 'no_uploader', 'trashed', 'company');
$t = [0, 0, 0];
foreach ($rows as $r) {
    printf("%-28s %10d %12d %10d %8d\n", $r->d, $r->n, $r->nobody, $r->trashed, $r->ents);
    $t[0] += $r->n;
    $t[1] += $r->nobody;
    $t[2] += $r->trashed;
}
printf("%-28s %10d %12d %10d\n", 'ALL', ...$t);
echo "no_uploader = 判断不了上传人：非敏感的会放行并记日志，合同、凭证、证照、签名这几类只有超管和看过业务单据的人能看\n";

if (! in_array('--disk', $argv, true)) {
    exit(0);
}
foreach (['public', 'local'] as $disk) {
    $root = rtrim(Illuminate\Support\Facades\Storage::disk($disk)->path(''), '/');
    if (! is_dir($root)) {
        continue;
    }
    $seen = $unknown = $odd = 0;
    $batch = [];
    $check = function () use (&$batch, &$unknown, $db): void {
        if ($batch !== []) {
            $in = implode(',', array_fill(0, count($batch), '?'));
            $unknown += count($batch) - (int) $db->selectOne("SELECT COUNT(DISTINCT object_key) n FROM oss_files WHERE object_key IN ($in)", $batch)->n;
            $batch = [];
        }
    };
    foreach (scandir($root) ?: [] as $ent) {
        if (! ctype_digit($ent) || ! is_dir("$root/$ent")) {
            continue; // 附件都在以企业编号命名的目录里
        }
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/$ent", FilesystemIterator::SKIP_DOTS)) as $f) {
            if (! $f->isFile()) {
                continue;
            }
            $seen++;
            $key = substr($f->getPathname(), strlen($root) + 1);
            if (! preg_match('#^(?:[A-Za-z0-9_-]{1,64}/){4,6}[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}(?:\.[A-Za-z0-9]{1,10})?$#', $key)) {
                $odd++; // 不是本系统的命名：网关不会给它签名，切强制后打不开，要先看看是什么
            }
            $batch[] = $key;
            if (count($batch) >= 500) {
                $check();
            }
        }
    }
    $check();
    printf("disk=%s files=%d not_in_db=%d odd_name=%d\n", $disk, $seen, $unknown, $odd);
}
$gone = $n = 0;
foreach ($db->table('oss_files')->whereNull('deleted_at')->select('id', 'object_key', 'bucket')->orderBy('id')->lazyById(1000) as $r) {
    $n++;
    $d = in_array($r->bucket, ['public', 'local'], true) ? $r->bucket : 'public';
    $gone += Illuminate\Support\Facades\Storage::disk($d)->exists($r->object_key) ? 0 : 1;
}
printf("db_rows=%d missing_on_disk=%d\n", $n, $gone);
echo "not_in_db = 库里没有记录的老文件：单据里仍能打开；odd_name 不为 0 时先不要切 JDY2_OSS_LINK_MODE=enforce\n";
