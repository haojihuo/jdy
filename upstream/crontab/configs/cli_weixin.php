<?php
/**
 * 调云微信公众号推送：客服消息（48h 内）+ 模板消息（超时/未互动）。
 * POST http://127.0.0.1:8081/api/v1/weixin/pushes
 */

if (!function_exists('crontab_cloud_auth')) {
    require __DIR__ . '/cli_cloud.php';
}

/**
 * 按 openid 拆成客服消息 / 模板消息两组。
 * @return array{customer_service: string[], template: string[]}
 */
function crontab_weixin_split_modes($companyId, array $openids, $authorization)
{
    $openids = array_values(array_unique(array_filter(array_map('trim', $openids))));
    $out = ['customer_service' => [], 'template' => []];
    if (empty($openids)) {
        return $out;
    }
    $info = crontab_cloud_curlget(
        'http://127.0.0.1:8081/api/v1/weixin/push-recipients?limit=500',
        $authorization,
        $companyId
    );
    $within = [];
    if ($info['code'] == 1 && is_array($info['data'])) {
        $items = [];
        if (isset($info['data']['items']) && is_array($info['data']['items'])) {
            $items = $info['data']['items'];
        }
        foreach ($items as $row) {
            if (!is_array($row) || empty($row['openid'])) {
                continue;
            }
            $oid = trim((string)$row['openid']);
            if (!empty($row['within_48h'])) {
                $within[$oid] = true;
            }
        }
    }
    foreach ($openids as $oid) {
        if (isset($within[$oid])) {
            $out['customer_service'][] = $oid;
        } else {
            $out['template'][] = $oid;
        }
    }
    return $out;
}

function crontab_weixin_post_push($companyId, $authorization, $mode, $title, $content, array $openids, $linkUrl = '', $imageUrl = '')
{
    $openids = array_values(array_unique(array_filter(array_map('trim', $openids))));
    if (empty($openids)) {
        return ['ok' => true, 'skipped' => true, 'mode' => $mode];
    }
    $body = [
        'push_mode' => $mode,
        'title' => (string)$title,
        'content' => (string)$content,
        'target_openids' => $openids,
    ];
    if ($linkUrl !== '') {
        $body['link_url'] = $linkUrl;
    }
    if ($imageUrl !== '') {
        $body['image_url'] = $imageUrl;
    }
    $info = crontab_cloud_curlpost(
        'http://127.0.0.1:8081/api/v1/weixin/pushes',
        $authorization,
        $companyId,
        $body
    );
    $ok = ($info['code'] == 1);
    return [
        'ok' => $ok,
        'mode' => $mode,
        'count' => count($openids),
        'http' => $info['code'],
        'data' => $info['data'],
    ];
}

/**
 * 向一家企业的一批 openid 推送：48h 内客服消息，其余模板消息。
 * @return array{ok: bool, results: array, error?: string}
 */
function crontab_weixin_send_company($companyId, $authorization, $title, $content, array $openids, $linkUrl = '', $imageUrl = '')
{
    $companyId = intval($companyId);
    if ($companyId <= 0) {
        return ['ok' => false, 'error' => 'invalid_company', 'results' => []];
    }
    if ($authorization === '') {
        return ['ok' => false, 'error' => 'weixin_auth_missing', 'results' => []];
    }
    $openids = array_values(array_unique(array_filter(array_map('trim', $openids))));
    if (empty($openids)) {
        return ['ok' => true, 'results' => [], 'skipped' => true];
    }
    $split = crontab_weixin_split_modes($companyId, $openids, $authorization);
    $results = [];
    $allOk = true;
    foreach (['customer_service', 'template'] as $mode) {
        if (empty($split[$mode])) {
            continue;
        }
        $one = crontab_weixin_post_push($companyId, $authorization, $mode, $title, $content, $split[$mode], $linkUrl, $imageUrl);
        $results[] = $one;
        if (empty($one['ok'])) {
            $allOk = false;
        }
    }
    return ['ok' => $allOk, 'results' => $results];
}

/**
 * 从成员列表建立 user_id → openid。
 */
function crontab_weixin_openid_map(array $userlist)
{
    $map = [];
    foreach ($userlist as $vv) {
        if (!is_array($vv)) {
            continue;
        }
        $uid = '';
        if (isset($vv['user_id']) && $vv['user_id'] !== '' && $vv['user_id'] !== null) {
            $uid = (string)$vv['user_id'];
        } elseif (isset($vv['id']) && $vv['id'] !== '' && $vv['id'] !== null) {
            $uid = (string)$vv['id'];
        }
        if ($uid === '') {
            continue;
        }
        $oid = '';
        if (!empty($vv['weixin_oa_openid'])) {
            $oid = (string)$vv['weixin_oa_openid'];
        } elseif (!empty($vv['openid'])) {
            $oid = (string)$vv['openid'];
        }
        if ($oid !== '') {
            $map[$uid] = $oid;
        }
    }
    return $map;
}

function crontab_weixin_openids_for_users(array $userIds, array $idToOpenid)
{
    $out = [];
    foreach ($userIds as $uid) {
        $uid = trim((string)$uid);
        if ($uid !== '' && isset($idToOpenid[$uid]) && $idToOpenid[$uid] !== '') {
            $out[] = $idToOpenid[$uid];
        }
    }
    return array_values(array_unique($out));
}
