<?php
/**
 * 通用协议 API 访问控制
 * 生产环境请将 token 改为强随机值，并与请求头 X-Protocol-Api-Token 保持一致
 */
return [
    'enabled'        => false, // jdy2-audit: R2-01 disabled
    'require_token'  => true,
    'token'            => 'CHANGE_ME',
    'default_timeout'  => 5,
    'max_payload_bytes'=> 1048576,
    'allow_private_range' => false, // jdy2-audit: R2-01 no private range
];
