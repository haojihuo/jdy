<?php

/*
 * jdy2-market: MG —— datafactory-service 的应用市场内部口配置（overlay 新增文件，框架按文件名加载为 config('jdy2_market.*')）。
 * 放成配置文件而不是在 Provider 里读 env()：config:cache 之后 env() 取不到值，口令会变成空串、入口被误关。
 *
 * DATAFACTORY_MARKET_TOKEN：installer-service 调本服务市场内部口时带的 X-Market-Internal-Token。
 *   由部署脚本（MD 包 27-market-installer.sh）从 jdy2.conf 的 JDY2_DATAFACTORY_MARKET_TOKEN 写进本服务 .env。
 *   没配（空串）= 市场内部口一律 403 MARKET_TOKEN_NOT_CONFIGURED，不是放行。
 */
return [
    'token' => trim((string) env('DATAFACTORY_MARKET_TOKEN', '')),
];
