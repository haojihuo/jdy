<?php
/**
 * jdy2-market: MG（应用市场，2026-12；M3 §3.3、04 §1.2）：消息推送任务的「去企业化 / 再企业化」编解码器。
 * 全是纯函数（不连库、不读配置），市场内部口 configs/jdy2_market.php 和测试都直接调；kit 要在平台侧重拼串也照这里的格式。
 *
 * 为什么要编解码，而不是让 kit 按键名换：消息任务里的成员 / 部门藏在三种「串」里，kit 的通用改写认不出来——
 *   1. sendtype = "<系统> / <表单>::__meta=<encodeURIComponent(JSON)>"（前端 company-message-meta.ts::buildEnterpriseSendtype）：
 *      meta.receiveScope.recipientMembers / recipientDepartments、meta.filterConditions[].memberRefs / departmentRefs 里有成员和部门，
 *      meta.operator 是创建人姓名，meta.createdAt 是创建时间。包里存**解码后的对象**，安装时再拼回串（04 §1.2）。
 *      注意：企业库 taskmessage 现在没有 sendtype 列（上游 addcompanymessage 不存它），所以只有表里有这一列时才导出 / 写回。
 *   2. sendmanids = "m:1,2;d:3;f:rectifier"（结构化）或 "1,2"（老格式 / 上游解析后的纯成员号）：m 成员、d 部门、f 表单成员字段（字段 key 不动）。
 *   3. filter_rules / condition = JSON：{conditions:[{fieldKey, value, memberRefs:[{id,name}], departmentRefs:[...]}], systemId, columnId, ...}。
 * 成员换成占位 role:msg_mN、部门换成 dept:msg_dN（M3 §3.3 role:*）；姓名一律去掉（G2 泄漏扫描会拦）。
 * 系统号 / 栏目号（systemid、projectid、meta.systemId / columnId、filter 里的 systemId / columnId）这里**原样**留着，kit 负责改写。
 */

if (!function_exists('jdy2_market_sendtype_decode')) {

    define('JDY2_MARKET_META_MARK', '::__meta=');

    /** 新的占位簿：一次导出共用一本，同一个成员 / 部门在整次导出里是同一个占位 */
    function jdy2_market_book_new()
    {
        return ['member' => [], 'dept' => [], 'uses' => []];
    }

    /** 真实号 → 占位（记下用在哪） */
    function jdy2_market_book_ref(array &$book, $kind, $id, $where)
    {
        $id = trim((string)$id);
        if ($id === '') {
            return '';
        }
        if (strpos($id, 'role:') === 0 || strpos($id, 'dept:') === 0) {
            return $id;   // 已经是占位
        }
        if (!isset($book[$kind][$id])) {
            $book[$kind][$id] = ($kind === 'member' ? 'role:msg_m' : 'dept:msg_d') . (count($book[$kind]) + 1);
        }
        $ref = $book[$kind][$id];
        $book['uses'][$ref][] = $where;
        return $ref;
    }

    /** @return list<array{ref: string, kind: string, used_in: list<array>}> 只有「用在哪」，没有任何姓名 */
    function jdy2_market_book_list(array $book)
    {
        $out = [];
        foreach (['member', 'dept'] as $kind) {
            foreach ($book[$kind] as $ref) {
                $out[] = ['ref' => $ref, 'kind' => $kind === 'member' ? 'member' : 'department', 'used_in' => isset($book['uses'][$ref]) ? $book['uses'][$ref] : []];
            }
        }
        return $out;
    }

    /**
     * 占位 → 新企业的真实号。bindings 的值可以是号，也可以是 {id, name}。缺的记进 $missing、返回空串。
     * @return array{id: string, name: string}
     */
    function jdy2_market_bind_ref($ref, array $bindings, array &$missing)
    {
        $ref = trim((string)$ref);
        if (strpos($ref, 'role:') !== 0 && strpos($ref, 'dept:') !== 0) {
            // 包里出现了不是占位的号：那是别的企业的人 / 部门，不能原样写进来
            $missing[] = $ref === '' ? '(空)' : ('非占位:' . $ref);
            return ['id' => '', 'name' => ''];
        }
        $v = isset($bindings[$ref]) ? $bindings[$ref] : null;
        $id = is_array($v) ? (isset($v['id']) ? $v['id'] : '') : $v;
        $id = is_scalar($id) ? trim((string)$id) : '';
        if ($id === '' || !preg_match('/^[a-zA-Z0-9_-]{1,64}$/', $id)) {
            $missing[] = $ref;
            return ['id' => '', 'name' => ''];
        }
        $name = is_array($v) && isset($v['name']) && is_scalar($v['name']) ? (string)$v['name'] : $id;
        return ['id' => $id, 'name' => $name];
    }

    // ---------------------------------------------------------------- sendtype（::__meta=）

    /**
     * @return array{label: string, meta: array|null}  meta 为 null：没有 __meta 段，或解不开（原样当 label 不安全，调用方按 null 处理）
     */
    function jdy2_market_sendtype_decode($sendtype)
    {
        $raw = (string)$sendtype;
        $idx = strpos($raw, JDY2_MARKET_META_MARK);
        if ($idx === false) {
            return ['label' => trim($raw), 'meta' => null];
        }
        $label = substr($raw, 0, $idx);
        $json = json_decode(rawurldecode(substr($raw, $idx + strlen(JDY2_MARKET_META_MARK))), true);
        return ['label' => $label, 'meta' => is_array($json) ? $json : null];
    }

    /** 和前端 encodeURIComponent(JSON.stringify(meta)) 拼出来的串前端都能解（decodeURIComponent 认 rawurlencode 的结果） */
    function jdy2_market_sendtype_encode($label, $meta)
    {
        $label = (string)$label;
        if (!is_array($meta)) {
            return $label;
        }
        return $label . JDY2_MARKET_META_MARK . rawurlencode(json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /** meta 去企业化：成员 / 部门 → 占位，去掉创建人姓名和创建时间 */
    function jdy2_market_meta_export(array $meta, array &$book, $taskId)
    {
        unset($meta['operator'], $meta['operatorName'], $meta['createdBy'], $meta['createdAt'], $meta['created_at']);
        if (isset($meta['receiveScope']) && is_array($meta['receiveScope'])) {
            $meta['receiveScope'] = jdy2_market_refs_export($meta['receiveScope'], $book, $taskId, 'sendtype.meta.receiveScope');
        }
        if (isset($meta['filterConditions']) && is_array($meta['filterConditions'])) {
            $meta['filterConditions'] = jdy2_market_conditions_export($meta['filterConditions'], $book, $taskId, 'sendtype.meta.filterConditions');
        }
        return $meta;
    }

    /** meta 再企业化：占位 → 真实号；createdAt 写成安装时刻 */
    function jdy2_market_meta_import(array $meta, array $bindings, array &$missing, $now = null)
    {
        if (isset($meta['receiveScope']) && is_array($meta['receiveScope'])) {
            $meta['receiveScope'] = jdy2_market_refs_import($meta['receiveScope'], $bindings, $missing);
        }
        if (isset($meta['filterConditions']) && is_array($meta['filterConditions'])) {
            $meta['filterConditions'] = jdy2_market_conditions_import($meta['filterConditions'], $bindings, $missing);
        }
        $meta['createdAt'] = date('Y-m-d H:i:s', $now === null ? time() : (int)$now);
        return $meta;
    }

    // ---------------------------------------------------------------- 成员 / 部门引用数组（[{id, name}]）

    /** 对象里认得的成员 / 部门引用数组：recipientMembers、memberRefs → 成员；recipientDepartments、departmentRefs → 部门 */
    function jdy2_market_ref_keys()
    {
        return ['recipientMembers' => 'member', 'memberRefs' => 'member', 'recipientDepartments' => 'dept', 'departmentRefs' => 'dept'];
    }

    function jdy2_market_refs_export(array $obj, array &$book, $taskId, $path)
    {
        foreach (jdy2_market_ref_keys() as $key => $kind) {
            if (!isset($obj[$key]) || !is_array($obj[$key])) {
                continue;
            }
            $list = [];
            foreach ($obj[$key] as $i => $item) {
                $id = is_array($item) ? (isset($item['id']) ? $item['id'] : '') : $item;
                $ref = jdy2_market_book_ref($book, $kind, $id, ['task_id' => (int)$taskId, 'path' => "$path.$key.$i"]);
                if ($ref !== '') {
                    $list[] = ['id' => $ref, 'name' => $ref];
                }
            }
            $obj[$key] = $list;
        }
        return $obj;
    }

    function jdy2_market_refs_import(array $obj, array $bindings, array &$missing)
    {
        foreach (array_keys(jdy2_market_ref_keys()) as $key) {
            if (!isset($obj[$key]) || !is_array($obj[$key])) {
                continue;
            }
            $list = [];
            foreach ($obj[$key] as $item) {
                $b = jdy2_market_bind_ref(is_array($item) ? (isset($item['id']) ? $item['id'] : '') : $item, $bindings, $missing);
                if ($b['id'] !== '') {
                    $list[] = $b;
                }
            }
            $obj[$key] = $list;
        }
        return $obj;
    }

    /**
     * 条件列表：成员 / 部门引用数组换占位；条件值 value / valueEnd 里出现的、同一条条件引用数组里的号也一起换
     * （成员字段的条件值存的就是这些号，逗号分隔）。
     */
    function jdy2_market_conditions_export(array $conds, array &$book, $taskId, $path)
    {
        foreach ($conds as $i => $c) {
            if (!is_array($c)) {
                continue;
            }
            $known = [];
            foreach (jdy2_market_ref_keys() as $key => $kind) {
                if (isset($c[$key]) && is_array($c[$key])) {
                    foreach ($c[$key] as $item) {
                        $id = trim((string)(is_array($item) ? (isset($item['id']) ? $item['id'] : '') : $item));
                        if ($id !== '') {
                            $known[$id] = $kind;
                        }
                    }
                }
            }
            $c = jdy2_market_refs_export($c, $book, $taskId, "$path.$i");
            foreach (['value', 'valueEnd'] as $vk) {
                if (isset($c[$vk]) && is_scalar($c[$vk]) && $known) {
                    $parts = explode(',', (string)$c[$vk]);
                    foreach ($parts as $j => $p) {
                        $p = trim($p);
                        if (isset($known[$p])) {
                            $parts[$j] = jdy2_market_book_ref($book, $known[$p], $p, ['task_id' => (int)$taskId, 'path' => "$path.$i.$vk"]);
                        }
                    }
                    $c[$vk] = implode(',', $parts);
                }
            }
            $conds[$i] = $c;
        }
        return $conds;
    }

    function jdy2_market_conditions_import(array $conds, array $bindings, array &$missing)
    {
        foreach ($conds as $i => $c) {
            if (!is_array($c)) {
                continue;
            }
            $c = jdy2_market_refs_import($c, $bindings, $missing);
            foreach (['value', 'valueEnd'] as $vk) {
                if (isset($c[$vk]) && is_scalar($c[$vk]) && preg_match('/(role|dept):/', (string)$c[$vk])) {
                    $parts = explode(',', (string)$c[$vk]);
                    foreach ($parts as $j => $p) {
                        $p = trim($p);
                        if (strpos($p, 'role:') === 0 || strpos($p, 'dept:') === 0) {
                            $parts[$j] = jdy2_market_bind_ref($p, $bindings, $missing)['id'];
                        }
                    }
                    $c[$vk] = implode(',', $parts);
                }
            }
            $conds[$i] = $c;
        }
        return $conds;
    }

    // ---------------------------------------------------------------- filter_rules / condition（JSON 串）

    /** @return array|string 解得开就是去企业化后的对象，解不开原样返回串（空串照旧） */
    function jdy2_market_filter_export($raw, array &$book, $taskId, $path)
    {
        if (is_string($raw) && trim($raw) === '') {
            return '';
        }
        $rules = is_array($raw) ? $raw : json_decode((string)$raw, true);
        if (!is_array($rules)) {
            return (string)$raw;
        }
        if (isset($rules['conditions']) && is_array($rules['conditions'])) {
            $rules['conditions'] = jdy2_market_conditions_export($rules['conditions'], $book, $taskId, "$path.conditions");
        } elseif (isset($rules[0]) && is_array($rules[0])) {
            $rules = jdy2_market_conditions_export($rules, $book, $taskId, $path);
        }
        return $rules;
    }

    function jdy2_market_filter_import($val, array $bindings, array &$missing)
    {
        if (!is_array($val)) {
            return is_scalar($val) ? (string)$val : '';
        }
        if (isset($val['conditions']) && is_array($val['conditions'])) {
            $val['conditions'] = jdy2_market_conditions_import($val['conditions'], $bindings, $missing);
        } elseif (isset($val[0]) && is_array($val[0])) {
            $val = jdy2_market_conditions_import($val, $bindings, $missing);
        }
        return json_encode($val, JSON_UNESCAPED_UNICODE);
    }

    // ---------------------------------------------------------------- sendmanids / sendmandeptid

    /**
     * sendmanids → {format: structured|plain, members:[], departments:[], fields:[]}
     * plain（"1,2"）只在接收范围含「指定人员」时才是成员号；全员 / 组织 / 按角色时上游存的是发送那一刻解析出来的快照，
     * 到点会重新拉（crontab_resolve_enterprise_recipients），所以导出时丢掉，不当成「指定的人」。
     */
    function jdy2_market_sendmanids_decode($raw, $specifiedUsers)
    {
        $out = ['format' => 'plain', 'members' => [], 'departments' => [], 'fields' => []];
        $raw = trim((string)$raw);
        if ($raw === '') {
            return $out;
        }
        if (preg_match('/(^|;)\s*[mdf]:/i', $raw)) {
            $out['format'] = 'structured';
            foreach (preg_split('/[;；]/u', $raw) as $chunk) {
                $chunk = trim($chunk);
                $key = strtolower(substr($chunk, 0, 2));
                $ids = array_values(array_filter(array_map('trim', explode(',', (string)substr($chunk, 2))), 'strlen'));
                if ($key === 'm:') {
                    $out['members'] = array_merge($out['members'], $ids);
                } elseif ($key === 'd:') {
                    $out['departments'] = array_merge($out['departments'], $ids);
                } elseif ($key === 'f:') {
                    $out['fields'] = array_merge($out['fields'], $ids);
                } elseif ($chunk !== '' && $specifiedUsers) {
                    $out['members'] = array_merge($out['members'], array_values(array_filter(array_map('trim', explode(',', $chunk)), 'strlen')));
                }
            }
            return $out;
        }
        if ($specifiedUsers) {
            $out['members'] = array_values(array_filter(array_map('trim', explode(',', $raw)), 'strlen'));
        }
        return $out;
    }

    function jdy2_market_sendmanids_encode(array $s)
    {
        $members = isset($s['members']) && is_array($s['members']) ? array_values(array_filter(array_map('strval', $s['members']), 'strlen')) : [];
        $depts = isset($s['departments']) && is_array($s['departments']) ? array_values(array_filter(array_map('strval', $s['departments']), 'strlen')) : [];
        $fields = isset($s['fields']) && is_array($s['fields']) ? array_values(array_filter(array_map('strval', $s['fields']), 'strlen')) : [];
        if ((isset($s['format']) ? $s['format'] : 'plain') !== 'structured') {
            return implode(',', $members);
        }
        $chunks = [];
        if ($members) {
            $chunks[] = 'm:' . implode(',', $members);
        }
        if ($depts) {
            $chunks[] = 'd:' . implode(',', $depts);
        }
        if ($fields) {
            $chunks[] = 'f:' . implode(',', $fields);
        }
        return implode(';', $chunks);
    }

    function jdy2_market_sendmanids_export($raw, $specifiedUsers, array &$book, $taskId)
    {
        $s = jdy2_market_sendmanids_decode($raw, $specifiedUsers);
        foreach ($s['members'] as $i => $id) {
            $s['members'][$i] = jdy2_market_book_ref($book, 'member', $id, ['task_id' => (int)$taskId, 'path' => "sendmanids.members.$i"]);
        }
        foreach ($s['departments'] as $i => $id) {
            $s['departments'][$i] = jdy2_market_book_ref($book, 'dept', $id, ['task_id' => (int)$taskId, 'path' => "sendmanids.departments.$i"]);
        }
        return $s;
    }

    function jdy2_market_sendmanids_import($s, array $bindings, array &$missing)
    {
        if (is_string($s)) {
            // 包里给的是串：只接受不含任何号的（比如只有 f: 字段），否则就是别的企业的号
            $d = jdy2_market_sendmanids_decode($s, true);
            if ($d['members'] || $d['departments']) {
                $missing[] = '非占位:sendmanids';
                return '';
            }
            return jdy2_market_sendmanids_encode($d);
        }
        if (!is_array($s)) {
            return '';
        }
        foreach (['members', 'departments'] as $k) {
            $list = [];
            foreach (isset($s[$k]) && is_array($s[$k]) ? $s[$k] : [] as $ref) {
                $b = jdy2_market_bind_ref($ref, $bindings, $missing);
                if ($b['id'] !== '') {
                    $list[] = $b['id'];
                }
            }
            $s[$k] = $list;
        }
        return jdy2_market_sendmanids_encode($s);
    }

    /** sendmandeptid（"3,4"）→ 部门占位数组 */
    function jdy2_market_depts_export($raw, array &$book, $taskId)
    {
        $out = [];
        foreach (array_values(array_filter(array_map('trim', explode(',', (string)$raw)), 'strlen')) as $i => $id) {
            $out[] = jdy2_market_book_ref($book, 'dept', $id, ['task_id' => (int)$taskId, 'path' => "sendmandeptid.$i"]);
        }
        return $out;
    }

    function jdy2_market_depts_import($val, array $bindings, array &$missing)
    {
        if (is_string($val)) {
            if (trim($val) !== '') {
                $missing[] = '非占位:sendmandeptid';
            }
            return '';
        }
        $ids = [];
        foreach (is_array($val) ? $val : [] as $ref) {
            $b = jdy2_market_bind_ref($ref, $bindings, $missing);
            if ($b['id'] !== '') {
                $ids[] = $b['id'];
            }
        }
        return implode(',', $ids);
    }
}
