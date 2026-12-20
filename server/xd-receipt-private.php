<?php
/**
 * 把以前上传到公开目录的转账回单改成私有并换地址（product/fix-handoff/XD-附件.md）。由部署的人手动跑，本次没有在开发或正式环境的真实数据上执行。
 *
 *   cd <oss-service 目录> && php <本文件> count                  只读：还有几张在公开目录
 *                            php <本文件> apply <清单文件>       搬：公开目录 → 不对外的目录，文件名换新的随机编号
 *                            php <本文件> rollback <清单文件>    按清单原样搬回去（地址也恢复）
 *
 * 用运行 oss-service 的那个系统账号跑（不要用 root，否则新文件它读不了）。先备份 oss 库。前提：已部署 99z-walk-oss 补丁，否则回单没有读取入口，apply 会拒绝。
 * 财务单上记的是文件编号，编号不变，所以平台财务和客户照常能看；外面流传的旧地址失效。
 * 每张的顺序：先记清单 → 复制并核对内容 → 改库（带原值条件）→ 删公开目录那份。中途断了再跑一次 apply 会接着做，回退也认得只做了一半的。
 * 清单里有文件路径，权限 0600，确认无误后再删。屏幕只输出数量和编号。
 */
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

if (PHP_SAPI !== 'cli' || ! is_file(getcwd().'/artisan') || ! is_dir(getcwd().'/app/Domain/Oss')) {
    fwrite(STDERR, "请在 oss-service 目录下运行\n");
    exit(2);
}
require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$mode = $argv[1] ?? 'count';
$list = $argv[2] ?? '';
$todo = fn () => DB::table('oss_files')->where('biz_domain', 'billing-receipt')->where('driver', '!=', 'object')
    ->where(fn ($q) => $q->where('bucket', 'public')->orWhereNull('bucket')->orWhere('bucket', ''))->orderBy('id');

if ($mode === 'count') {
    $miss = 0;
    foreach ($todo()->get(['object_key']) as $r) {
        $miss += Storage::disk('public')->exists($r->object_key) ? 0 : 1;
    }
    printf("公开目录里的回单=%d（其中磁盘上找不到=%d），已经私有=%d\n", $todo()->count(), $miss, DB::table('oss_files')->where('biz_domain', 'billing-receipt')->where('bucket', 'local')->count());
    exit(0);
}
if (! in_array($mode, ['apply', 'rollback'], true) || $list === '') {
    fwrite(STDERR, "用法：count | apply <清单文件> | rollback <清单文件>\n");
    exit(2);
}
if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
    fwrite(STDERR, "不要用 root 跑，换成 oss-service 的运行账号\n");
    exit(2);
}

/** 从一处搬到另一处：复制、核对、改库、删原件。已经做完的部分跳过 */
$move = function (int $id, array $from, array $to): string {
    $a = Storage::disk($from['bucket']);
    $b = Storage::disk($to['bucket']);
    $row = DB::table('oss_files')->where('id', $id)->first(['bucket', 'object_key']);
    if ($row === null) {
        return '库里没有';
    }
    $done = $row->object_key === $to['object_key'];
    if (! $done && $row->object_key !== $from['object_key']) {
        return '库里的地址和清单对不上，跳过';
    }
    if (! $b->exists($to['object_key'])) {
        if (! $a->exists($from['object_key'])) {
            return '磁盘上找不到';
        }
        $b->put($to['object_key'], $a->get($from['object_key']));
    }
    if ($a->exists($from['object_key']) && ! hash_equals(hash('sha256', (string) $a->get($from['object_key'])), hash('sha256', (string) $b->get($to['object_key'])))) {
        return '内容核对不一致，原件没有动';
    }
    if (! $done && DB::table('oss_files')->where('id', $id)->where('object_key', $from['object_key'])
        ->update(['bucket' => $to['db_bucket'], 'object_key' => $to['object_key']]) !== 1) {
        return '改库没有生效，原件没有动';
    }
    $a->delete($from['object_key']);

    return 'ok';
};
$plan = [];
if (is_file($list)) {
    foreach (file($list, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $p = json_decode($line, true);
        if (is_array($p) && isset($p['id'], $p['old'], $p['new'])) {
            $plan[(int) $p['id']] = $p;
        }
    }
}
if ($mode === 'rollback' && $plan === []) {
    fwrite(STDERR, "清单是空的或不存在\n");
    exit(2);
}
if ($mode === 'apply') {
    if (! app(App\Domain\Oss\OssFileService::class)->hidesPermanentAccessUrl('billing-receipt')) {
        fwrite(STDERR, "还没有部署 99z-walk-oss 补丁，搬了以后回单会打不开，先停下\n");
        exit(1);
    }
    umask(0077);
    $h = fopen($list, 'ab');
    if ($h === false) {
        fwrite(STDERR, "清单文件写不了\n");
        exit(1);
    }
    foreach ($todo()->get(['id', 'bucket', 'object_key']) as $r) {
        if (isset($plan[$r->id])) {
            continue;
        }
        $ext = preg_match('/\.[A-Za-z0-9]{1,10}$/', $r->object_key, $m) === 1 ? $m[0] : '';
        $p = ['id' => $r->id,
            'old' => ['bucket' => 'public', 'db_bucket' => $r->bucket, 'object_key' => $r->object_key],
            'new' => ['bucket' => 'local', 'db_bucket' => 'local', 'object_key' => dirname($r->object_key).'/'.Str::uuid().$ext]];
        if (fwrite($h, json_encode($p, JSON_UNESCAPED_SLASHES)."\n") === false || ! fflush($h)) {
            fwrite(STDERR, "清单写不进去，停下\n");
            exit(1);
        }
        $plan[$r->id] = $p;
    }
    fclose($h);
}
$ok = $bad = 0;
foreach ($plan as $id => $p) {
    $r = $mode === 'apply' ? $move($id, $p['old'], $p['new']) : $move($id, $p['new'], $p['old']);
    $r === 'ok' ? $ok++ : $bad++;
    if ($r !== 'ok') {
        echo "#$id $r\n";
    }
}
printf("%s：完成 %d，没做 %d\n", $mode === 'apply' ? '改为私有' : '搬回公开目录', $ok, $bad);
exit($bad === 0 ? 0 : 1);
