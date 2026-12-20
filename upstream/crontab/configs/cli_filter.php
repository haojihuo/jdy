<?php
/**
 * 企业端筛选规则 + 预计/实发接收人（同一套算法）。
 * 产品规则见 doc/企业端消息推送-筛选与预计接收人-给后端接口说明.md §1.2
 */

if (!function_exists('crontab_cloud_auth')) {
    require __DIR__ . '/cli_cloud.php';
}

function crontab_filter_decode($raw)
{
    if (is_array($raw)) {
        return $raw;
    }
    $raw = trim((string)$raw);
    if ($raw === '') {
        return [];
    }
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : [];
}

function crontab_filter_from_task(array $task)
{
    if (!empty($task['filter_rules'])) {
        $rules = crontab_filter_decode($task['filter_rules']);
        if (!empty($rules)) {
            return $rules;
        }
    }
    if (!empty($task['filterRules'])) {
        $rules = crontab_filter_decode($task['filterRules']);
        if (!empty($rules)) {
            return $rules;
        }
    }
    if (!empty($task['condition'])) {
        $rules = crontab_filter_decode($task['condition']);
        if (!empty($rules)) {
            return $rules;
        }
    }
    return [];
}

function crontab_filter_conditions(array $rules)
{
    if (isset($rules['conditions']) && is_array($rules['conditions'])) {
        return $rules['conditions'];
    }
    if (isset($rules[0]) && is_array($rules[0])) {
        return $rules;
    }
    return [];
}

function crontab_receive_scope(array $task, array $req = [])
{
    $targets = '';
    foreach (['receiveTargets', 'receive_targets', 'sendman'] as $k) {
        if (isset($req[$k]) && $req[$k] !== '') {
            $targets = is_array($req[$k]) ? implode(',', $req[$k]) : (string)$req[$k];
            break;
        }
    }
    if ($targets === '' && isset($task['sendman'])) {
        $targets = (string)$task['sendman'];
    }
    $bits = [];
    foreach (explode(',', $targets) as $b) {
        $b = strtolower(trim($b));
        if ($b !== '') {
            $bits[$b] = true;
        }
    }
    $sendmantype = isset($task['sendmantype']) ? (string)$task['sendmantype'] : '';
    if (isset($req['sendmantype']) && $req['sendmantype'] !== '') {
        $sendmantype = (string)$req['sendmantype'];
    }
    $all = isset($bits['all_staff']) || isset($bits['all']) || $sendmantype === 'all';
    $org = isset($bits['org_tree']) || isset($bits['organization']) || $sendmantype === 'organization';
    $spec = isset($bits['specified_users']) || isset($bits['specifial']) || $sendmantype === 'specifial';
    $form = isset($bits['form_designer']) || $sendmantype === 'form';
    if ($all) {
        $org = false;
        $spec = false;
        $form = false;
    }
    $memberKeys = [];
    $rawKeys = '';
    foreach (['formMemberFieldKeys', 'form_member_field_keys'] as $k) {
        if (isset($req[$k])) {
            $rawKeys = $req[$k];
            break;
        }
    }
    if ($rawKeys === '' && isset($task['form_member_field_keys'])) {
        $rawKeys = $task['form_member_field_keys'];
    }
    $rules = crontab_filter_from_task(array_merge($task, $req));
    if ($rawKeys === '' && !empty($rules['formMemberFieldKeys'])) {
        $rawKeys = $rules['formMemberFieldKeys'];
    }
    if ($rawKeys === '' && !empty($rules['form_member_field_keys'])) {
        $rawKeys = $rules['form_member_field_keys'];
    }
    if ($rawKeys === '' && $form && isset($task['sendman'])) {
        $rawKeys = $task['sendman'];
    }
    if (is_array($rawKeys)) {
        $memberKeys = $rawKeys;
    } else {
        foreach (explode(',', (string)$rawKeys) as $key) {
            $key = trim($key);
            if ($key !== '') {
                $memberKeys[] = $key;
            }
        }
    }
    $ignore = ['all_staff', 'super_admin_and_admin', 'super_admin_only', 'specified_users', 'org_tree', 'form_designer', 'all', 'organization', 'specifial', 'form'];
    $memberKeys = array_values(array_filter($memberKeys, function ($k) use ($ignore) {
        return $k !== '' && !in_array(strtolower((string)$k), $ignore, true);
    }));
    return [
        'all_staff' => $all,
        'org_tree' => $org,
        'specified_users' => $spec,
        'form_designer' => $form || !empty($memberKeys),
        'form_member_field_keys' => $memberKeys,
        'sendmantype' => $sendmantype,
        'receive_targets' => $targets,
    ];
}

function crontab_filter_map_operator($op)
{
    $op = strtolower(trim((string)$op));
    $map = [
        'ne' => 'neq',
        'empty' => 'is_empty',
        'not_empty' => 'not_empty',
    ];
    return isset($map[$op]) ? $map[$op] : $op;
}

function crontab_filter_to_api_filters(array $conditions)
{
    $filters = [];
    foreach ($conditions as $cond) {
        if (!is_array($cond)) {
            continue;
        }
        $fieldKey = isset($cond['fieldKey']) ? trim((string)$cond['fieldKey']) : (isset($cond['field_key']) ? trim((string)$cond['field_key']) : '');
        if ($fieldKey === '' || strpos($fieldKey, '__fixed:') === 0) {
            continue;
        }
        $op = crontab_filter_map_operator(isset($cond['operator']) ? $cond['operator'] : 'eq');
        $value = isset($cond['value']) ? $cond['value'] : '';
        if ($op === 'between') {
            $end = isset($cond['valueEnd']) ? $cond['valueEnd'] : (isset($cond['value_end']) ? $cond['value_end'] : '');
            $value = [$value, $end];
        }
        if (in_array($op, ['eq', 'neq'], true)) {
            $memberIds = isset($cond['memberIds']) && is_array($cond['memberIds']) ? $cond['memberIds'] : [];
            $deptIds = isset($cond['departmentIds']) && is_array($cond['departmentIds']) ? $cond['departmentIds'] : [];
            if ($value === '' && !empty($memberIds)) {
                $value = $memberIds;
            }
            if ($value === '' && !empty($deptIds)) {
                $value = $deptIds;
            }
        }
        $filters[] = [
            'fieldId' => $fieldKey,
            'operator' => $op,
            'value' => $value,
        ];
    }
    return $filters;
}

function crontab_filter_fixed_ok(array $instance, array $conditions)
{
    foreach ($conditions as $cond) {
        if (!is_array($cond)) {
            continue;
        }
        $fieldKey = isset($cond['fieldKey']) ? trim((string)$cond['fieldKey']) : '';
        if (strpos($fieldKey, '__fixed:') !== 0) {
            continue;
        }
        $code = substr($fieldKey, strlen('__fixed:'));
        $actual = '';
        if ($code === 'created_by') {
            $actual = isset($instance['created_by']) ? (string)$instance['created_by'] : (isset($instance['createdBy']) ? (string)$instance['createdBy'] : '');
        } elseif ($code === 'created_at') {
            $actual = isset($instance['created_at']) ? (string)$instance['created_at'] : '';
        } elseif ($code === 'updated_at') {
            $actual = isset($instance['updated_at']) ? (string)$instance['updated_at'] : '';
        }
        $op = strtolower(trim((string)(isset($cond['operator']) ? $cond['operator'] : 'eq')));
        $expect = isset($cond['value']) ? $cond['value'] : '';
        $memberIds = isset($cond['memberIds']) && is_array($cond['memberIds']) ? $cond['memberIds'] : [];
        if ($code === 'created_by' && !empty($memberIds)) {
            $set = array_map('strval', $memberIds);
            $hit = in_array((string)$actual, $set, true);
            if ($op === 'ne' || $op === 'neq') {
                if ($hit) {
                    return false;
                }
            } elseif (!$hit) {
                return false;
            }
            continue;
        }
        if (in_array($op, ['between', 'gte', 'gt', 'lte', 'lt'], true)) {
            $ts = strtotime($actual);
            if ($ts === false) {
                return false;
            }
            if ($op === 'between') {
                $start = strtotime((string)$expect);
                $endRaw = isset($cond['valueEnd']) ? $cond['valueEnd'] : (isset($cond['value_end']) ? $cond['value_end'] : '');
                $end = strtotime((string)$endRaw);
                if ($start === false || $end === false || $ts < $start || $ts > $end) {
                    return false;
                }
            } else {
                $exp = strtotime((string)$expect);
                if ($exp === false) {
                    return false;
                }
                if ($op === 'gt' && !($ts > $exp)) return false;
                if ($op === 'gte' && !($ts >= $exp)) return false;
                if ($op === 'lt' && !($ts < $exp)) return false;
                if ($op === 'lte' && !($ts <= $exp)) return false;
            }
            continue;
        }
        if ($op === 'eq' && (string)$actual !== (string)$expect) {
            return false;
        }
        if (($op === 'ne' || $op === 'neq') && (string)$actual === (string)$expect) {
            return false;
        }
    }
    return true;
}

function crontab_filter_definition_id($cid, $authorization, array $rules, array $req = [])
{
    foreach (['definition_id', 'definitionId'] as $k) {
        if (isset($req[$k]) && is_numeric($req[$k]) && intval($req[$k]) > 0) {
            return intval($req[$k]);
        }
        if (isset($rules[$k]) && is_numeric($rules[$k]) && intval($rules[$k]) > 0) {
            return intval($rules[$k]);
        }
    }
    $systemId = 0;
    $columnId = 0;
    foreach (['systemId', 'system_id', 'systemid'] as $k) {
        if (isset($req[$k]) && is_numeric($req[$k])) {
            $systemId = intval($req[$k]);
            break;
        }
        if (isset($rules[$k]) && is_numeric($rules[$k])) {
            $systemId = intval($rules[$k]);
            break;
        }
    }
    foreach (['columnId', 'column_id', 'projectid', 'projectId'] as $k) {
        if (isset($req[$k]) && is_numeric($req[$k])) {
            $columnId = intval($req[$k]);
            break;
        }
        if (isset($rules[$k]) && is_numeric($rules[$k])) {
            $columnId = intval($rules[$k]);
            break;
        }
    }
    if ($systemId <= 0 || $columnId <= 0) {
        return 0;
    }
    $url = 'http://127.0.0.1:8081/api/v1/forms/designer/definitions?' . http_build_query([
        'system_id' => $systemId,
        'column_id' => $columnId,
    ]);
    $info = crontab_cloud_curlget($url, $authorization, $cid, ['X-System-Id' => $systemId]);
    if ($info['code'] != 1 || !is_array($info['data'])) {
        return 0;
    }
    $data = $info['data'];
    if (isset($data['data']) && is_array($data['data'])) {
        $data = $data['data'];
    }
    foreach (['id', 'definition_id', 'definitionId'] as $k) {
        if (isset($data[$k]) && is_numeric($data[$k]) && intval($data[$k]) > 0) {
            return intval($data[$k]);
        }
    }
    return 0;
}

function crontab_filter_query_instances($cid, $authorization, $definitionId, $systemId, array $apiFilters)
{
    $list = [];
    if ($definitionId <= 0) {
        return $list;
    }
    $page = 1;
    $perPage = 200;
    $extra = [];
    if ($systemId > 0) {
        $extra['X-System-Id'] = $systemId;
    }
    while ($page <= 50) {
        $body = [
            'definition_id' => $definitionId,
            'page' => $page,
            'per_page' => $perPage,
            'filter_match_mode' => 'all',
        ];
        if (!empty($apiFilters)) {
            $body['filters'] = $apiFilters;
        }
        $info = crontab_cloud_curlpost(
            'http://127.0.0.1:8081/api/v1/forms/instances/query',
            $authorization,
            $cid,
            $body,
            $extra
        );
        if ($info['code'] != 1 || !is_array($info['data'])) {
            break;
        }
        $data = $info['data'];
        if (isset($data['data']) && is_array($data['data'])) {
            $data = $data['data'];
        }
        $items = [];
        if (isset($data['items']) && is_array($data['items'])) {
            $items = $data['items'];
        } elseif (isset($data['list']) && is_array($data['list'])) {
            $items = $data['list'];
        }
        foreach ($items as $row) {
            if (is_array($row)) {
                $list[] = $row;
            }
        }
        $total = isset($data['total']) ? intval($data['total']) : count($list);
        if (count($items) < $perPage || count($list) >= $total) {
            break;
        }
        $page++;
    }
    return $list;
}

/**
 * 解析前端接收人串。m:216,218 表示成员；d: 部门段不作为用户 ID。
 * @param mixed $raw
 * @return string[]
 */
function crontab_parse_member_ids($raw)
{
    $ids = [];
    if (is_array($raw)) {
        foreach ($raw as $item) {
            $ids = array_merge($ids, crontab_parse_member_ids($item));
        }
        return array_values(array_unique($ids));
    }
    foreach (preg_split('/[;；]/', (string)$raw) as $group) {
        $group = trim($group);
        if ($group === '' || preg_match('/^d:/i', $group)) {
            continue;
        }
        if (preg_match('/^m:/i', $group)) {
            $group = substr($group, 2);
        }
        foreach (explode(',', $group) as $id) {
            $id = trim($id);
            if (preg_match('/^[md]:/i', $id)) {
                $id = trim(substr($id, 2));
            }
            if ($id !== '' && preg_match('/^[a-zA-Z0-9_-]+$/', $id)) {
                $ids[] = $id;
            }
        }
    }
    return array_values(array_unique($ids));
}

function crontab_filter_extract_member_ids($value)
{
    $ids = [];
    if ($value === null || $value === '') {
        return $ids;
    }
    if (is_numeric($value) || is_string($value)) {
        $s = trim((string)$value);
        if ($s !== '' && $s !== '0') {
            foreach (explode(',', $s) as $p) {
                $p = trim($p);
                if ($p !== '') {
                    $ids[] = $p;
                }
            }
        }
        return $ids;
    }
    if (!is_array($value)) {
        return $ids;
    }
    $isList = array_keys($value) === range(0, count($value) - 1);
    if (!$isList) {
        foreach (['user_id', 'userId', 'id', 'member_id', 'memberId'] as $k) {
            if (isset($value[$k]) && $value[$k] !== '' && $value[$k] !== null) {
                $ids[] = (string)$value[$k];
                break;
            }
        }
        return $ids;
    }
    foreach ($value as $item) {
        $ids = array_merge($ids, crontab_filter_extract_member_ids($item));
    }
    return $ids;
}

function crontab_filter_instance_field(array $instance, $fieldKey)
{
    $root = [];
    if (isset($instance['root_values']) && is_array($instance['root_values'])) {
        $root = $instance['root_values'];
    } elseif (isset($instance['values']) && is_array($instance['values'])) {
        $root = $instance['values'];
    } elseif (isset($instance['fields']) && is_array($instance['fields'])) {
        $root = $instance['fields'];
    }
    if (isset($root[$fieldKey])) {
        return $root[$fieldKey];
    }
    foreach ($root as $k => $v) {
        if ((string)$k === (string)$fieldKey) {
            return $v;
        }
        if (is_array($v) && isset($v['field_id']) && (string)$v['field_id'] === (string)$fieldKey) {
            return isset($v['value']) ? $v['value'] : $v;
        }
    }
    return null;
}

function crontab_filter_dynamic_ids(array $instances, array $fieldKeys)
{
    $ids = [];
    foreach ($instances as $inst) {
        if (!is_array($inst)) {
            continue;
        }
        foreach ($fieldKeys as $key) {
            $ids = array_merge($ids, crontab_filter_extract_member_ids(crontab_filter_instance_field($inst, $key)));
        }
    }
    return array_values(array_unique(array_filter($ids)));
}

function crontab_user_name_map(array $userlist)
{
    $map = [];
    foreach ($userlist as $vv) {
        if (!is_array($vv)) {
            continue;
        }
        $uid = '';
        if (isset($vv['user_id']) && $vv['user_id'] !== '') {
            $uid = (string)$vv['user_id'];
        } elseif (isset($vv['id']) && $vv['id'] !== '') {
            $uid = (string)$vv['id'];
        }
        if ($uid === '') {
            continue;
        }
        $name = '';
        foreach (['name', 'username', 'account', 'nickname'] as $k) {
            if (!empty($vv[$k])) {
                $name = (string)$vv[$k];
                break;
            }
        }
        $map[$uid] = $name !== '' ? $name : $uid;
    }
    return $map;
}

/**
 * 计算企业端接收人（预览与到点发送共用）。
 *
 * @return array{
 *   user_ids: string[],
 *   openids: string[],
 *   skip_send: bool,
 *   matched_instance_count: int,
 *   fixed_ids: string[],
 *   dynamic_ids: string[],
 *   all_staff: bool,
 *   note: string,
 *   name_map: array
 * }
 */
function crontab_resolve_enterprise_recipients($cid, array $task, $authorization, array $req = [])
{
    $cid = intval($cid);
    $scope = crontab_receive_scope($task, $req);
    $rules = crontab_filter_from_task(array_merge($task, $req));
    if (empty($rules) && isset($req['filter_rules'])) {
        $rules = crontab_filter_decode($req['filter_rules']);
    }
    if (empty($rules) && isset($req['filterRules'])) {
        $rules = crontab_filter_decode($req['filterRules']);
    }
    $conditions = crontab_filter_conditions($rules);
    $hasFilter = !empty($conditions);

    $fixedIds = [];
    $allUsers = [];
    if ($scope['all_staff'] || $scope['specified_users'] || $scope['org_tree'] || $scope['form_designer']) {
        $allUsers = crontab_cloud_getmembers($cid, $authorization);
    }
    $nameMap = crontab_user_name_map($allUsers);
    $idToOpenid = [];
    foreach ($allUsers as $vv) {
        if (!is_array($vv)) {
            continue;
        }
        $uid = isset($vv['user_id']) ? (string)$vv['user_id'] : (isset($vv['id']) ? (string)$vv['id'] : '');
        if ($uid === '') {
            continue;
        }
        if (!empty($vv['weixin_oa_openid'])) {
            $idToOpenid[$uid] = (string)$vv['weixin_oa_openid'];
        } elseif (!empty($vv['openid'])) {
            $idToOpenid[$uid] = (string)$vv['openid'];
        }
    }

    if ($scope['all_staff']) {
        foreach ($allUsers as $vv) {
            if (!is_array($vv)) {
                continue;
            }
            $uid = isset($vv['user_id']) ? (string)$vv['user_id'] : (isset($vv['id']) ? (string)$vv['id'] : '');
            if ($uid !== '') {
                $fixedIds[] = $uid;
            }
        }
    } else {
        if ($scope['specified_users']) {
            $raw = '';
            if (isset($req['sendmanids'])) {
                $raw = $req['sendmanids'];
            } elseif (isset($req['receiveIds'])) {
                $raw = $req['receiveIds'];
            } elseif (isset($req['recipient_member_ids'])) {
                $raw = $req['recipient_member_ids'];
            } elseif (isset($task['sendmanids'])) {
                $raw = $task['sendmanids'];
            }
            $fixedIds = array_merge($fixedIds, crontab_parse_member_ids($raw));
        }
        if ($scope['org_tree']) {
            $deptIds = [];
            $deptRaw = isset($req['sendmandeptid']) ? $req['sendmandeptid'] : (isset($req['recipient_department_ids']) ? $req['recipient_department_ids'] : (isset($task['sendmandeptid']) ? $task['sendmandeptid'] : ''));
            if (is_array($deptRaw)) {
                $deptIds = $deptRaw;
            } else {
                $deptIds = explode(',', (string)$deptRaw);
            }
            $orgUsers = [];
            foreach ($deptIds as $dept) {
                $dept = trim((string)$dept);
                if ($dept === '') {
                    continue;
                }
                $part = crontab_cloud_getorganizationmembers($dept, $authorization, $cid);
                if (is_array($part)) {
                    $orgUsers = array_merge($orgUsers, $part);
                }
            }
            $nameMap = array_merge($nameMap, crontab_user_name_map($orgUsers));
            foreach ($orgUsers as $vv) {
                if (!is_array($vv)) {
                    continue;
                }
                $uid = isset($vv['user_id']) ? (string)$vv['user_id'] : (isset($vv['id']) ? (string)$vv['id'] : '');
                if ($uid !== '') {
                    $fixedIds[] = $uid;
                    if (!empty($vv['weixin_oa_openid'])) {
                        $idToOpenid[$uid] = (string)$vv['weixin_oa_openid'];
                    }
                }
            }
        }
    }
    $fixedIds = array_values(array_unique($fixedIds));

    $matched = [];
    $note = '';
    $skipSend = false;
    $needInstances = $hasFilter || $scope['form_designer'];
    if ($needInstances) {
        $systemId = 0;
        foreach (['systemId', 'system_id', 'systemid'] as $k) {
            if (isset($req[$k]) && is_numeric($req[$k])) {
                $systemId = intval($req[$k]);
                break;
            }
            if (isset($rules[$k]) && is_numeric($rules[$k])) {
                $systemId = intval($rules[$k]);
                break;
            }
            if (isset($task[$k]) && is_numeric($task[$k])) {
                $systemId = intval($task[$k]);
                break;
            }
        }
        $definitionId = crontab_filter_definition_id($cid, $authorization, $rules, array_merge($task, $req));
        $apiFilters = crontab_filter_to_api_filters($conditions);
        $instances = crontab_filter_query_instances($cid, $authorization, $definitionId, $systemId, $apiFilters);
        foreach ($instances as $inst) {
            if (crontab_filter_fixed_ok($inst, $conditions)) {
                $matched[] = $inst;
            }
        }
        if ($hasFilter && count($matched) === 0) {
            $skipSend = true;
            $note = '筛选条件未命中任何单据，本轮不发送（含固定接收人）';
        } elseif ($definitionId <= 0 && $scope['form_designer']) {
            $note = '动态暂未纳入：缺少 systemId/columnId 或表单定义';
        }
    }

    $dynamicIds = [];
    if (!$skipSend && $scope['form_designer'] && !empty($scope['form_member_field_keys'])) {
        $dynamicIds = crontab_filter_dynamic_ids($matched, $scope['form_member_field_keys']);
    }

    $userIds = $skipSend ? [] : array_values(array_unique(array_merge($fixedIds, $dynamicIds)));
    $openids = [];
    foreach ($userIds as $uid) {
        if (isset($idToOpenid[$uid]) && $idToOpenid[$uid] !== '') {
            $openids[] = $idToOpenid[$uid];
        }
    }

    return [
        'user_ids' => $userIds,
        'openids' => array_values(array_unique($openids)),
        'skip_send' => $skipSend,
        'matched_instance_count' => count($matched),
        'fixed_ids' => $fixedIds,
        'dynamic_ids' => $dynamicIds,
        'all_staff' => $scope['all_staff'],
        'org_tree' => $scope['org_tree'],
        'form_designer' => $scope['form_designer'],
        'note' => $note,
        'name_map' => $nameMap,
        'id_to_openid' => $idToOpenid,
        'scope' => $scope,
        'has_filter' => $hasFilter,
    ];
}
