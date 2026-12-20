<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Support\Jdy2\LoginGuard;
use Illuminate\Console\Command;

/** 有人一直在猜某个账号，本人又只有新设备时用：失败次数清零；带上 --ip 就让这个 IP 一天内不受账号总量限制（XG） */
class Jdy2LoginUnlock extends Command
{
    protected $signature = 'jdy2:login-unlock {mobile : 登录手机号} {--ip= : 本人现在的公网 IP}';

    protected $description = '解除某个账号的密码登录限制';

    public function handle(): int
    {
        $ip = $this->option('ip');
        if ($ip !== null && filter_var($ip, FILTER_VALIDATE_IP) === false) {
            $this->error('IP 写得不对');

            return self::FAILURE;
        }
        $user = User::query()->where('mobile', (string) $this->argument('mobile'))->first();
        if ($user === null) {
            $this->error('没有这个手机号的账号');

            return self::FAILURE;
        }
        LoginGuard::unlock($user, $ip);
        $this->info('已解除（用户 '.$user->id.'）');

        return self::SUCCESS;
    }
}
