<?php

namespace App\Console\Commands;

use App\Rbac\StaffMap;
use Illuminate\Console\Command;

/** 重写「不能自审」用的员工映射文件（cron 每 5 分钟兜底） */
class WriteStaffMapCommand extends Command
{
    protected $signature = 'ops:write-staff-map {--path= : 输出路径，缺省 config ops.staff_map_path}';

    protected $description = '重写员工映射文件 {"v":1,"users":{"<user_id>":<staff_id>}}';

    public function handle(): int
    {
        $path = (string) ($this->option('path') ?: config('ops.staff_map_path', ''));
        if ($path === '') {
            $this->warn('OPS_STAFF_MAP_PATH 为空，不写');

            return self::SUCCESS;
        }
        if (! StaffMap::write($path)) {
            $this->error('写不进 '.$path);

            return self::FAILURE;
        }
        $this->info('已写 '.$path.'（'.count(StaffMap::build()['users']).' 人）');

        return self::SUCCESS;
    }
}
