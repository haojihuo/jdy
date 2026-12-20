<?php

/*
| AI 鼠标搭建（契约 product/37）。总开关默认关：关着的时候除了状态查询，全部接口当作不存在，网关也拒绝 AI 写入。
| 网关有同名开关（overlay config/jdy2_cube.php 读同一个键），两边都开才能用。
*/
return [
    'enabled' => filter_var(env('JDY2_AI_CUBE_BUILDER_ENABLED', false), FILTER_VALIDATE_BOOL),
    'max_forms' => 40,
    'lease_seconds' => 30,
    'renew_seconds' => 10,
    'poll_ms' => 2500,
    'ticket_seconds' => 120,
    'free_replans' => 3,
    // 领取、回执、续执行权等共用，每人每分钟
    'rate_per_minute' => (int) env('AI_CUBE_RATE_PER_MINUTE', 180),
    // 对话单独一条队列：生成系统的长任务占满处理进程时，用户说话也有人接。
    // 留空 = 和以前一样走默认队列。08 脚本把 ai-chat 的处理进程装好以后才写这个键，顺序不能反。
    'chat_queue' => trim((string) env('AI_CHAT_QUEUE', '')),
    'keep_days' => (int) env('AI_CUBE_KEEP_DAYS', 90),
];
