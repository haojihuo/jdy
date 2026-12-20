<?php

/*
 * MD 端到端的「替身」（mock）—— php -S 的路由脚本，所有请求都记到 E2E_STUB_LOG（一行一个 JSON，只记方法、路径、查询、体的键名，不记头和口令）。
 * 替的是这些（在 /tmp 起不来或与本轮链路无关；每条都写进 MD 交接单「哪步是 mock」）：
 *   - datafactory / crontab（消息、单据转换）/ docgen / ai-service / qrstudio 的市场内部口：自营与伙伴链路的包里只有表单、流程、打印、看板，
 *     这些适配器只会被问「有没有对象」「停用 / 还原」：一律答空清单、{suspended: []}。（这几个适配器的真实回环见 AdaptersLoopbackTest，用 kit 内存替身）
 *   - 网关 POST /api/v1/internal/market/cache-bust（market 授权变化后作废网关快照）：只记下来，用例断言 market 确实发了。
 *   - 站内信（crontab jdy2_partner_notify.php 一类）与短信：只记下来。
 *   - oss：返回 404（包里没有附件）。
 *   - billing 写回 company / users / rules（套餐同步，本轮 BILLING_UPSTREAM_SYNC=false，理论上不该被调）。
 */
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$raw = file_get_contents('php://input') ?: '';
$body = json_decode($raw, true);
$log = getenv('E2E_STUB_LOG');
if (is_string($log) && $log !== '') {
    $rec = ['t' => date('c'), 'm' => $method, 'p' => $path, 'q' => $_GET, 'keys' => is_array($body) ? array_keys($body) : [],
        // cache-bust 的企业号要给用例断言（不是口令）
        'company_id' => is_array($body) ? ($body['company_id'] ?? null) : null, 'company_ids' => is_array($body) ? ($body['company_ids'] ?? null) : null];
    file_put_contents($log, json_encode($rec, JSON_UNESCAPED_UNICODE)."\n", FILE_APPEND | LOCK_EX);
}
header('Content-Type: application/json');
if (str_starts_with($path, '/api/v1/oss') || str_contains($path, '/oss/')) {
    http_response_code(404);
    echo json_encode(['code' => 'NOT_FOUND', 'message' => 'stub']);

    return;
}
if ($path === '/up') {
    echo json_encode(['ok' => true]);

    return;
}
$data = ['items' => [], 'list' => [], 'suspended' => [], 'resumed' => [], 'ok' => true, 'busted' => true];
// 上游 datafactory 风格（{ok, data}）与 MG 风格（{code, data}）都给
echo json_encode(['code' => 'OK', 'ok' => true, 'message' => 'stub', 'data' => $data], JSON_UNESCAPED_UNICODE);
