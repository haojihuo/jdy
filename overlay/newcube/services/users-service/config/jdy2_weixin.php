<?php

/*
 * jdy2 overlay 新增文件（契约 product/31）：users-service 换 openid 时访问的微信接口地址。
 * 正式环境不用配；测试时指向本机的假微信。和 company-service 用同一个环境变量名。
 */
return [
    'api_base_url' => rtrim((string) env('WEIXIN_API_BASE_URL', 'https://api.weixin.qq.com'), '/'),
];
