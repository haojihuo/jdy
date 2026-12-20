<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

class CheckWechatOpenConfig extends Command
{
    protected $signature = 'wechat:check-open-config';

    protected $description = '检查微信开放平台网站应用（PC 扫码绑定 + 登录页扫码登录）环境变量是否齐全';

    public function handle(): int
    {
        $appId = (string) config('wechat.open_platform.app_id', '');
        $secret = (string) config('wechat.open_platform.secret', '');
        $oaAppId = (string) config('wechat.official_account.app_id', '');

        $this->info('WeChat Open Platform (website app) configuration');
        $this->line('');

        $ok = true;

        if ($appId === '') {
            $this->error('WECHAT_OPEN_APP_ID is empty.');
            $ok = false;
        } else {
            $this->line("WECHAT_OPEN_APP_ID: {$appId}");
        }

        if ($secret === '') {
            $this->error('WECHAT_OPEN_APP_SECRET is empty — paste AppSecret from open.weixin.qq.com → 网站应用.');
            $ok = false;
        } else {
            $masked = substr($secret, 0, 4).str_repeat('*', max(0, strlen($secret) - 8)).substr($secret, -4);
            $this->line("WECHAT_OPEN_APP_SECRET: {$masked}");
        }

        if ($oaAppId !== '' && $appId !== '' && $oaAppId === $appId) {
            $this->warn('WECHAT_OPEN_APP_ID equals WECHAT_OA_APP_ID — website app AppId must differ from official account.');
            $ok = false;
        }

        $this->line('');
        $this->line('Frontend redirect_uri (must match open platform whitelist):');
        $this->line('  {VITE_WECHAT_OPEN_REDIRECT_ORIGIN}/user-center/wechat-bind-callback  (个人中心绑定)');
        $this->line('  {VITE_WECHAT_OPEN_REDIRECT_ORIGIN}/login/wechat-callback             (登录页扫码登录)');
        $this->line('Open platform → 网站应用 → 授权回调域: register the domain only (no path).');
        $this->line('Frontend VITE_WECHAT_OPEN_APP_ID must equal WECHAT_OPEN_APP_ID above.');

        return $ok ? self::SUCCESS : self::FAILURE;
    }
}
