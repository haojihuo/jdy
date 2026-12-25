<?php

namespace App\Modules\Core\Console;

use App\Modules\Core\Services\NewPages;
use Illuminate\Console\Command;

/** 冻结、停用伙伴和处罚规则要不要两个人（契约 61 §15）。新页面上线后打开，退回旧页面前先关 */
final class GovernSwitchCommand extends Command
{
    protected $signature = 'partner:govern-switch {value? : on 或 off，不写只看} {--by= : 谁} {--reason= : 为什么}';

    protected $description = '应用市场管理：伙伴冻结、停用、处罚规则是否要双人';

    public function handle(): int
    {
        $v = $this->argument('value');
        if ($v !== null) {
            if (! in_array($v, ['on', 'off'], true) || trim((string) $this->option('by')) === '' || trim((string) $this->option('reason')) === '') {
                $this->error('用法：partner:govern-switch on|off --by=谁 --reason=为什么');

                return self::FAILURE;
            }
            NewPages::set($v === 'on', (string) $this->option('by'), (string) $this->option('reason'));
        }
        $this->line('要双人：'.(NewPages::live() ? '开' : '关'));

        return self::SUCCESS;
    }
}
