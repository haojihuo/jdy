<?php

// W1 真实服务验证用的 users-service 替身（只答 company-service 发布时查的「成员状态」：GET /api/v1/users/batch?ids=..）。
// 别的路径一律 404 并记到 stderr，便于发现还依赖了什么。
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
header('Content-Type: application/json');
if ($path === '/api/v1/users/batch') {
    $items = [];
    foreach (array_filter(array_map('intval', explode(',', (string) ($_GET['ids'] ?? '')))) as $id) {
        $items[] = ['id' => $id, 'mobile' => null, 'wechat_bound' => false, 'member_status' => 'active'];
    }
    echo json_encode(['items' => $items]);

    return;
}
file_put_contents('php://stderr', 'users_stub 404 '.($_SERVER['REQUEST_METHOD'] ?? '').' '.$path."\n");
http_response_code(404);
echo json_encode(['message' => 'stub: not found']);
