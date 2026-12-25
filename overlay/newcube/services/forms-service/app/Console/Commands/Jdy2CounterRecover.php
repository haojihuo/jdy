<?php

namespace App\Console\Commands;

use App\Jdy2Counter\CounterBook;
use App\Jdy2Counter\CounterRecovery;
use App\Jdy2Counter\CounterTables;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** jdy2 overlay 新增文件：跨表加减的收尾。每分钟跑一次；占住超过 10 分钟没落账的，能补的补，补不了的标待核对并通知。 */
class Jdy2CounterRecover extends Command
{
    protected $signature = 'jdy2:counter-recover {companyId? : 只处理这一家；不给 = 所有建过规则的企业} {--seconds= : 占住超过多少秒才处理，默认按配置}';

    protected $description = '跨表加减：处理占住以后没有落账的单子';

    public function handle(CounterRecovery $recovery, TenantConnectionManager $connections): int
    {
        if (config('jdy2_counter.mode', 'off') === 'off') {
            return self::SUCCESS;
        }
        $seconds = $this->option('seconds') !== null ? max(60, (int) $this->option('seconds')) : (int) config('jdy2_counter.recover_seconds', 600);
        $companies = self::companies($this->argument('companyId'));
        $failed = 0;
        foreach ($companies as $c) {
            if (CounterBook::mode($c) === 'off') {
                continue;
            }
            $n = $recovery->company($c, $seconds);
            array_sum($n) > 0 && $this->info("企业 {$c}：落账 {$n['settled']}，放开 {$n['cancelled']}，待核对 {$n['review']}，没处理成 {$n['failed']}");
            $failed += $n['failed'];
        }

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    /** @return list<int> 建过规则的企业 */
    public static function companies(mixed $only): array
    {
        $prefix = (string) config('tenant.db_prefix', 'company_');

        return $only !== null ? [(int) $only] : DB::table('information_schema.tables')->where('table_name', CounterTables::DOCS)->selectRaw('table_schema as s')->pluck('s')
            ->map(static fn ($s): int => str_starts_with((string) $s, $prefix) && ctype_digit(substr((string) $s, strlen($prefix))) ? (int) substr((string) $s, strlen($prefix)) : 0)->filter()->values()->all();
    }
}
