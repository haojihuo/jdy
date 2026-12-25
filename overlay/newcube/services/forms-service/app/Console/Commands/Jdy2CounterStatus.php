<?php

namespace App\Console\Commands;

use App\Jdy2Counter\CounterAudit;
use App\Jdy2Counter\CounterTables;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * jdy2 overlay 新增文件：退版本前先跑它。还有启用的规则、没落账的单子就以失败退出：老代码不认识规则，直接换回去会漏扣。
 * 加 --audit 顺便核对账平不平。只读。
 */
class Jdy2CounterStatus extends Command
{
    protected $signature = 'jdy2:counter-status {companyId?} {--audit}';

    protected $description = '跨表加减：哪些企业还有启用的规则、没落账的单子；全没有才能退版本';

    public function handle(TenantConnectionManager $connections): int
    {
        $busy = 0;
        foreach (Jdy2CounterRecover::companies($this->argument('companyId')) as $c) {
            $connections->configureMysql($c);
            $db = DB::connection(TenantConnectionManager::MYSQL_CONNECTION);
            $on = $db->table(CounterTables::RULES)->whereIn('status', ['enabled', 'opening', 'broken'])->count();
            $open = $db->table(CounterTables::DOCS)->whereIn('state', ['pending', 'review'])->count();
            $bad = $this->option('audit') ? CounterAudit::check(TenantConnectionManager::MYSQL_CONNECTION) : [];
            $this->line("企业 {$c}：启用的规则 {$on}，没落账的单子 {$open}".($this->option('audit') ? '，对不上的 '.count($bad) : ''));
            array_map(fn (string $x) => $this->line('  '.$x), array_slice($bad, 0, 20));
            $busy += $on + $open + count($bad);
        }
        $this->line($busy === 0 ? '可以退版本' : '还不能退版本：先把开关设成 pause，等没落账的收完尾，再停用规则');

        return $busy === 0 ? self::SUCCESS : self::FAILURE;
    }
}
