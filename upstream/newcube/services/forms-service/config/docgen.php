<?php

/*
 * jdy2 overlay 新增文件：单据生成内部入口的口令（config('docgen.internal_token')，RequireDocgenToken 读它）。
 * 原来是 Docgen*ServiceProvider::register() 里 env() 后塞进配置：本服务一旦做 config:cache，env() 在运行期取不到值，
 * 口令变成空串、内部入口整个关闭（单据生成全部失败）。写成配置文件，缓存时就把 .env 的值固化进去了。
 * 值来自 .env 的 DOCGEN_INTERNAL_TOKEN（apply-overlay.sh 写入）；为空时入口关闭，不是放行。
 */
return [
    'internal_token' => trim((string) env('DOCGEN_INTERNAL_TOKEN', '')),
];
