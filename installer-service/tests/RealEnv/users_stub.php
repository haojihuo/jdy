<?php

// W1 真实服务验证用的 users-service 替身（只答 company-service 查的「成员状态」：GET /api/v1/users/batch?ids=..）。
// 默认都答在职。想换答法，把 JSON 写进 USERS_STUB_FILE（缺省 /tmp/jdy2-users-stub.json），马上生效：
//   {"2208": "frozen"}        这个用户答「冻结」
//   {"2208": null}            这个用户没有状态（查不到）
//   {"2208": {"after": 2}}    前 2 次问到答在职，以后答冻结（模拟正好在那一刻被冻结）
//   {"*": "down"}             整个服务报错
// 别的路径一律 404 并记到 stderr，便于发现还依赖了什么。
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
header('Content-Type: application/json');
if ($path === '/api/v1/users/batch') {
    $file = getenv('USERS_STUB_FILE') ?: '/tmp/jdy2-users-stub.json';
    $h = is_file($file) ? fopen($file, 'c+') : false;
    $h && flock($h, LOCK_EX);
    $say = $h ? (json_decode((string) stream_get_contents($h), true) ?: []) : [];
    if (($say['*'] ?? null) === 'down') {
        http_response_code(503);
        echo json_encode(['message' => 'stub: down']);

        return;
    }
    $items = [];
    foreach (array_filter(array_map('intval', explode(',', (string) ($_GET['ids'] ?? '')))) as $id) {
        $s = array_key_exists((string) $id, $say) ? $say[(string) $id] : 'active';
        if (is_array($s)) {
            $n = $say[(string) $id]['asked'] = (int) ($s['asked'] ?? 0) + 1;
            $s = $n > (int) ($s['after'] ?? 0) ? 'frozen' : 'active';
        }
        $items[] = ['id' => $id, 'mobile' => null, 'wechat_bound' => false, 'member_status' => $s];
    }
    if ($h) {
        rewind($h);
        ftruncate($h, 0);
        fwrite($h, json_encode($say));
        fclose($h);
    }
    echo json_encode(['items' => $items]);

    return;
}
file_put_contents('php://stderr', 'users_stub 404 '.($_SERVER['REQUEST_METHOD'] ?? '').' '.$path."\n");
http_response_code(404);
echo json_encode(['message' => 'stub: not found']);
