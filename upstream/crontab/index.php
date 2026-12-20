<?php
/**
 * API 入口说明（本项目为 Vue 前端分离的后端接口服务）
 * 文档：/apidoc.html
 * 消息任务 API：/web/Api.{action}
 * 协议网关 API：/web/Protocolapi.{action}
 * 协议配置 API：/web/Protocolstorage.{action}
 */
header('Content-Type: application/json; charset=utf-8');
echo json_encode([
    'ok' => true,
    'service' => 'crontab-api',
    'version' => '0.1.0',
    'docs' => '/apidoc.html',
    'openapi' => '2.13.0',
    'endpoints' => [
        'api' => '/web/Api.{action}',
        'pushmessage' => '/web/Api.pushmessage',
        'inbox' => '/web/Api.mymessagelist|mymessagebadge|mymessagemarkread|mymessagemarkconfirm',
        'recipient_preview' => '/web/Api.recipientpreview',
        'crontab_list' => '/api.getcrontablist',
        'protocol_api' => '/web/Protocolapi.{action}',
        'protocol_storage' => '/web/Protocolstorage.{action}',
    ],
], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
