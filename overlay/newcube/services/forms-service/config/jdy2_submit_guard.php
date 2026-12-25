<?php

/**
 * 缺口第 1 项（G1）：正式提交时服务端把关（必填、成员字段不能选自己）。App\Jdy2\SubmitGuard。
 * JDY2_SUBMIT_GUARD=off 整体关掉（改完 sudo -u nginx php artisan config:cache 并重载 php-fpm）。
 */
return [
    'mode' => env('JDY2_SUBMIT_GUARD', 'on'),
];
