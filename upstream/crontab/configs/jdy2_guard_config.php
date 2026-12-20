<?php
// jdy2：由 /opt/jdy2/bin/14-crontab.sh 生成，别手改。各项含义见同目录 jdy2_guard.php 的 jdy2_guard_config()。
return [
    'mode' => 'enforce',
    'platform_company_id' => 1,
    'factory_url_prefixes' => ['http://127.0.0.1:8081/api/v1/data-factory/', ],
    'runtime_dir' => '/opt/jdy2/crontab/runtime',
    'gateway_url' => 'http://127.0.0.1:8081',
    'internal_token' => 'CHANGE_ME',
];
