<?php
// 只读。在 oss-service 目录跑：挑一个磁盘上真有、既不是公开素材也不是「永远要签名」的附件，输出 编号 档位 / 地址 / 好签名 / 坏签名。输出只给 filemode.sh 用，不上屏
require getcwd().'/vendor/autoload.php';
$a = require getcwd().'/bootstrap/app.php';
$a->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$skip = array_merge((array) config('jdy2_oss.public_domains', []), ['approval-signature', 'company-contract', 'company-contract-voucher', 'billing-receipt']);
$rows = Illuminate\Support\Facades\DB::table('oss_files')->whereNull('deleted_at')->whereNotIn('biz_domain', $skip)->where('driver', 'local')->orderByDesc('id')->limit(200)->get(['id', 'bucket', 'object_key']);
foreach ($rows as $r) {
    $k = (string) $r->object_key;
    if (preg_match('#^[A-Za-z0-9_/-]+\.(?:png|jpe?g|pdf)$#', $k) !== 1 || ! Illuminate\Support\Facades\Storage::disk(in_array($r->bucket, ['public', 'local'], true) ? $r->bucket : 'public')->exists($k)) {
        continue;
    }
    $t = App\Support\Jdy2FileLink::sign($k, time() + 600);
    $bad = substr($t, 0, -2).($t[-2] === 'A' ? 'B' : 'A').$t[-1];
    echo "{$r->id} ".config('jdy2_oss.link_mode')."\n$k\n$t\n$bad\n";
    exit;
}
echo "没有 -\n";
