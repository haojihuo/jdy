<?php

namespace App\Console\Commands;

use App\Billing\Release\Data\DataCheck;
use App\Billing\Release\Data\Registry;
use App\Billing\Release\Switches;
use Illuminate\Console\Command;

/** 只读。实际有什么从标准输入来（bin/release-data-scan.php 的输出）；有一处没登记就退出码 1 */
class ReleaseDataCheck extends Command
{
    protected $signature = 'release:data-check {--root=/opt/jdy2 : 各服务的登记文件在哪} {--notes : 同时列出登记了但这台没有的}';

    protected $description = '核对客户数据登记（只读）';

    public function handle(): int
    {
        $files = [];
        foreach (Registry::SERVICES as $s) {
            foreach (["/$s", "/newcube/$s", "/newcube/services/$s"] as $d) {
                $f = $this->option('root').$d.'/jdy2-data.json';
                is_file($f) && is_readable($f) && $files[$s] = (string) file_get_contents($f);
            }
        }
        $r = (new DataCheck(new Registry($files, Switches::site())))->run((static function () {
            while (($l = fgets(STDIN)) !== false) {
                yield $l;
            }
        })());
        foreach ($r['bad'] as $b) {
            $this->line('★ '.$b);
        }
        if ($this->option('notes')) {
            foreach ($r['note'] as $n) {
                $this->line('  登记了，这里没有：'.$n);
            }
        }
        $this->line('查了：'.json_encode($r['count'], JSON_UNESCAPED_UNICODE).'；登记了但这里没有的 '.count($r['note']).' 条（只提醒）');
        $this->line($r['bad'] === [] ? '没登记：0 处' : '没登记或登记不对：'.count($r['bad']).' 处，不能清除');

        return $r['bad'] === [] ? 0 : 1;
    }
}
