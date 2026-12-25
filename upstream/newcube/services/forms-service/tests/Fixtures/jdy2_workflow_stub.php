<?php // 审批服务的替身：谁都能改，隐藏字段给 9 号用户；同步来的快照存成文件，快慢不定
$dir = getenv('STUB_DIR');
header('Content-Type: application/json');
$u = (int) ($_SERVER['HTTP_X_USER_ID'] ?? 0);
if (str_contains($_SERVER['REQUEST_URI'], 'instance-state')) {
    echo json_encode(['status' => 'running', 'initiator_id' => 1, 'editable_field_ids' => ['f_a', 'f_b', 'f_n', 'f_rich', 'f_pick', 'sf'], 'hidden_field_ids' => $u === 9 ? ['f_secret'] : []]);
} elseif (str_contains($_SERVER['REQUEST_URI'], 'sync-form-data')) {
    $b = json_decode(file_get_contents('php://input'), true);
    usleep(random_int(0, 60000));
    file_put_contents($dir.'/'.$b['form_instance_id'].'.json', json_encode($b['form_data'], JSON_UNESCAPED_UNICODE), LOCK_EX);
    echo json_encode(['changed' => 1]);
} else {
    echo '{}';
}
