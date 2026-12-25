<?php

namespace App\Console\Commands;

use App\Domain\Jdy2MobileHome\HomeSwitch;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class Jdy2MobileHomeSwitch extends Command
{
    protected $signature = 'jdy2:mobile-home
        {do : on 打开 / off 关掉 / list 看现在的}
        {--company= : 企业号；不写就是总开关}
        {--system= : 系统号；不写就是整家企业}';

    protected $description = '手机端产品首页的开关（jdy2 overlay，契约 product/79）';

    public function handle(): int
    {
        $do = (string) $this->argument('do');
        if ($do === 'list') {
            foreach (DB::table(HomeSwitch::TABLE)->orderBy('company_id')->orderBy('system_app_id')->get() as $row) {
                $this->line(self::label((int) $row->company_id, (int) $row->system_app_id).'：'.($row->enabled ? '开' : '关'));
            }

            return self::SUCCESS;
        }
        $company = $this->number('company');
        $system = $this->number('system');
        if (! in_array($do, ['on', 'off'], true) || $company === null || $system === null || ($company === 0 && $system > 0)) {
            $this->error('用法：jdy2:mobile-home on|off|list [--company=企业号] [--system=系统号]；写了系统号就要写企业号');

            return self::INVALID;
        }
        HomeSwitch::set($company, $system, $do === 'on');
        $this->info(self::label($company, $system).'：'.($do === 'on' ? '开' : '关'));

        return self::SUCCESS;
    }

    /** 没写 = 0；写了但不是正整数 = null（免得写错了改到总开关） */
    private function number(string $name): ?int
    {
        $raw = $this->option($name);
        if ($raw === null) {
            return 0;
        }

        return preg_match('/^[1-9]\d{0,17}$/', (string) $raw) === 1 ? (int) $raw : null;
    }

    private static function label(int $company, int $system): string
    {
        return $company === 0 ? '总开关' : "企业 {$company}".($system > 0 ? " 系统 {$system}" : ' 全部系统');
    }
}
