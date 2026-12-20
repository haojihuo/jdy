<?php

/*
 * jdy-log-client 在 custops 里的覆盖项（其余键用包内缺省：packages/jdy-log-client/config/jdy_log.php，由服务提供者合并进来）。
 * X-Service-Name 固定为 custops（log-service 里这批审计的 source）；地址、口令只从 .env 读（server/32-custops-service.sh 从 jdy2.conf 写）。
 */
return [
    'service' => (string) env('LOG_SERVICE_NAME', 'custops'),
];
