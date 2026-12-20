<?php

/*
 * jdy-log-client 在 ops-service 里的覆盖项（其余键用包内缺省）。X-Service-Name 固定为 ops。
 * 地址、口令只从 .env 读（server/36-ops-service.sh 从 jdy2.conf 写）。
 */
return [
    'service' => (string) env('LOG_SERVICE_NAME', 'ops'),
];
