<?php

namespace App\Modules\Core\Console;

use App\Modules\Core\Services\LaunchService;
use Illuminate\Console\Command;

/** 部署脚本用：读「上线准备」里启用的测试企业号（jdy2.conf 没写时 28 脚本用它）。不提供任何密钥 */
class LaunchValueCommand extends Command
{
    protected $signature = 'partner:launch-value {name : 只认 test_company_id}';

    protected $description = '读取上线准备里的非敏感值';

    public function handle(LaunchService $launch): int
    {
        if ($this->argument('name') !== 'test_company_id') {
            $this->error('只认 test_company_id');

            return self::FAILURE;
        }
        $id = $launch->testCompanyId();
        $this->line($id > 0 ? (string) $id : '');

        return self::SUCCESS;
    }
}
