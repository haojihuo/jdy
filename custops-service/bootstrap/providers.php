<?php

use App\Providers\AppServiceProvider;

return [
    AppServiceProvider::class,
    App\Providers\ReleaseServiceProvider::class, // 到期与数据释放（契约 67）
];
