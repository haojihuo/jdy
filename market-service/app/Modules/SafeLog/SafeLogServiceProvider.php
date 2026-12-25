<?php

namespace App\Modules\SafeLog;

use App\Support\SafeLog;
use Illuminate\Support\ServiceProvider;

/** 由 AppServiceProvider 自动发现：服务日志不写原始结果和请求内容 */
final class SafeLogServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        SafeLog::install();
    }
}
