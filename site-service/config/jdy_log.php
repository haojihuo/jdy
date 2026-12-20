<?php

/*
 * jdy-log-client 在 site-service 里的覆盖项（其余键用包内缺省）。X-Service-Name 固定 site；地址、口令只从 .env 读（38-site-service.sh 写）。
 */
return [
    'service' => (string) env('LOG_SERVICE_NAME', 'site'),
];
