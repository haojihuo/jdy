<?php
// migrate-one.php <迁移文件>：在服务目录里跑一个迁移。改表要等锁时最多等 10 秒就放弃（数据库默认会等一年，期间后面的查询全排队）
require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$k = $app->make(Illuminate\Contracts\Console\Kernel::class);
$k->bootstrap();
Illuminate\Support\Facades\DB::statement('SET SESSION lock_wait_timeout=10, innodb_lock_wait_timeout=10');
$t = microtime(true);
try {
    $r = $k->call('migrate', ['--force' => true, '--no-interaction' => true, '--path' => $argv[1]]);
    echo $k->output();
} catch (Throwable $e) {
    fwrite(STDERR, mb_substr($e->getMessage(), 0, 300)."\n");
    $r = 1;
}
printf("用时 %d 毫秒\n", (microtime(true) - $t) * 1000);
exit($r);
