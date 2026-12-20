<?php

/*
| AI 鼠标搭建（overlay 新增文件，契约 product/37 · 6.8）。
| 开关与 ai-service 同名，两边都开才能用；关着的时候，带 AI 标记的写请求一律拒绝，人的请求不受影响。
*/
return [
    'enabled' => filter_var(env('JDY2_AI_CUBE_BUILDER_ENABLED', false), FILTER_VALIDATE_BOOL),
    'timeout' => 10,
    // 名义上是 POST、实际只读的接口：AI 操作设计器时页面自己会调，不用凭证（fnmatch，相对 api/v1）
    'read_like' => [
        'forms/instances/query', 'system-apps/*/columns/*/dashboard/runtime-query*', 'rules/evaluate', 'partner/activity*',
        'ai-generator/cube-build/*',
    ],
];
