<?php
// 只读。guard.php refunds：新版「订单退款」的单数（待审 已成功）；pending：待审的按订单退款；receipts：有回单地址没文件编号的充值单。在 billing-service 目录里跑，查不出来就非 0 退出，调用方必须当成不许继续
require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\DB;
try {
    DB::statement('SET SESSION TRANSACTION READ ONLY');
    $wait = ['PENDING', 'PROCESSING'];
    echo match ($argv[1] ?? '') {
        'refunds' => ! Illuminate\Support\Facades\Schema::hasTable('refunds') ? throw new RuntimeException('没有退款表') : (Illuminate\Support\Facades\Schema::hasColumn('refunds', 'kind')
            ? DB::table('refunds')->where('kind', 'ORDER')->whereIn('status', $wait)->count().' '.DB::table('refunds')->where('kind', 'ORDER')->where('status', 'APPROVED')->count() : '0 0'),
        'pending' => DB::table('refunds')->where('order_no', '<>', '')->whereIn('status', $wait)->count(),
        'receipts' => DB::table('recharges')->where('receipt_url', 'like', '%/billing-receipt/%')->whereNull('receipt_file_id')->count(),
    };
} catch (Throwable $e) {
    fwrite(STDERR, '查询失败：'.get_class($e)."\n");
    exit(1);
}
