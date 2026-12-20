<?php

return [

    'enabled' => (bool) env('NACOS_REGISTER_ENABLED', true),

    'server_addr' => env('NACOS_SERVER_ADDR', 'http://127.0.0.1:8848'),

    'service_name' => env('NACOS_SERVICE_NAME', 'newcube-service'),

    'ip' => env('NACOS_SERVICE_IP', env('SERVICE_HOST', '127.0.0.1')),

    'port' => (int) env('NACOS_SERVICE_PORT', env('SERVICE_PORT', 8080)),

    'group' => env('NACOS_GROUP', 'DEFAULT_GROUP'),

    'namespace_id' => env('NACOS_NAMESPACE_ID', ''),

    'ephemeral' => true,

    'deregister_on_shutdown' => (bool) env('NACOS_DEREGISTER_ON_SHUTDOWN', false),

];
