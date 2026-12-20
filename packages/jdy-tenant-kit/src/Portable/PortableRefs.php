<?php

namespace Jdy2\TenantKit\Portable;

use Jdy2\TenantKit\Refs\RefRegistry;
use Jdy2\TenantKit\Support\Ids;

/**
 * 可移植层的引用登记表（M3 §3.3「市场补的」）：在 kit 的 RefRegistry（逻辑键 {"$ref":"col:42"}）之上，
 * 把逻辑键换成业务键，并补上 RefRegistry 不管的几类：
 *
 *  - 成员路径 → 角色占位：审批 approver.members / cc.members / emptyPolicyMembers / buttons[].candidates、发布范围 iam_user_ids、
 *    字段 customScopeMembers、消息 sendmanids（适配器先拆成列表再调 members()）。元素换成 {"$role":"role:x","as":...}，按角色去重；
 *  - 部门：包里不带（跨企业没法映射），publish 模式清空并报 warning；
 *  - 字符串里夹带的引用 → 令牌 @@业务键@@：数据源 cube_<sys>_<col>、看板 pageId dashboard_<col>、数据流 data_factory:<flow>、
 *    物化表 df_rt_*（@@dftable:df:x@@）、oss 地址 /oss/files/<id>（@@asset:<sha>@@）；
 *  - 适配器原始数据（数据工厂、消息、单据转换、二维码）里的数字键：RefRegistry::KEY_RULES + RAW_EXTRA；
 *  - 租户库对象里 RefRegistry 没登记的数字键：AI 小工具绑定 toolId、二维码配置 qrConfigId（KIT_EXTRA）；
 *  - 看板直连表单数据源 dataSource{sourceType:form, sourceId:<col>}；
 *  - 文件：fileId / oss_file_id 整数 → {"$asset": sha}。
 *
 * **不改 G 的 RefRegistry**：它的键名表在这里组合使用（契约 §5.3）。不重映射的仍是字段 id、字段 code、审批节点 id（04 结论）。
 */
final class PortableRefs
{
    /** 租户库对象里 RefRegistry 没登记、市场要换的数字键 */
    public const KIT_EXTRA_KEY_RULES = [
        'toolId' => 'tool',
        'tool_id' => 'tool',
        'qrConfigId' => 'qr',
        'qr_config_id' => 'qr',
    ];

    /** 适配器原始数据额外的数字键（全部服务接口返回的 snake_case 键 + crontab 的全小写键） */
    public const RAW_EXTRA_KEY_RULES = [
        'system_id' => 'sys',
        'app_id' => 'sys',
        'systemid' => 'sys',
        'source_system_id' => 'sys',
        'target_system_id' => 'sys',
        'column_id' => 'col',
        'projectid' => 'col',
        'source_column_id' => 'col',
        'target_column_id' => 'col',
        'source_form_id' => 'col',
        'definition_id' => 'def',
        'source_definition_id' => 'def',
        'target_definition_id' => 'def',
    ];

    /** 值是「成员列表」的键 */
    public const MEMBER_LIST_KEYS = ['members', 'emptyPolicyMembers', 'candidates', 'customScopeMembers', 'iam_user_ids', 'memberIds', 'member_ids'];

    /** 值是部门的键（包里不带） */
    public const DEPT_KEYS = ['deptIds', 'dept_ids', 'departments', 'departmentIds', 'department_ids', 'deptId', 'departmentId', 'customScopeDepts'];

    private const FILE_KEY = '/^(oss_?)?file_?id$/i';

    // ======================================================== 导出方向

    /**
     * @param  bool  $raw  true = 适配器原始数据（服务接口返回的数字 id 键都要换）；false = TenantReader 读出的租户库对象
     */
    public function toPortable(mixed $data, ExportScope $scope, string $objectKey, bool $raw = false): mixed
    {
        return $this->enc($data, $scope, $objectKey, $raw, '$', null);
    }

    private function enc(mixed $v, ExportScope $s, string $obj, bool $raw, string $path, ?string $key): mixed
    {
        if (is_string($v) && ! ($key !== null && self::rawKind($key, $raw) !== null && self::isId($v))) {
            return $this->encString($v, $s, $obj, $path);
        }
        if (! is_array($v)) {
            if ($key !== null && self::isId($v)) {
                $kind = self::rawKind($key, $raw);
                if ($kind !== null) {
                    return $this->fromRaw($kind, (int) $v, $s, $obj, $path);
                }
                if (preg_match(self::FILE_KEY, $key)) {
                    return $this->assetRef((int) $v, $s, $obj, $path) ?? $v;
                }
            }

            return $v;
        }
        if (count($v) === 1 && isset($v['$ref']) && is_string($v['$ref'])) {
            return $this->fromLogical($v['$ref'], $s, $obj, $path);
        }
        if ($key !== null && in_array($key, self::MEMBER_LIST_KEYS, true) && array_is_list($v)) {
            return $this->members($v, $s, $obj, $path);
        }
        if ($key !== null && in_array($key, self::DEPT_KEYS, true) && $v !== []) {
            if ($s->strict()) {
                $s->report->warn('DEPARTMENT_CLEARED', '部门不能跨企业映射，已清空（安装后在「接下来要做的事」里提示企业补上）', $obj, $path);

                return [];
            }

            return $v;
        }
        // 看板 / 聚合页直连表单：dataSource{sourceType:form, sourceId:<栏目 id>}
        if (($v['sourceType'] ?? null) === 'form' && isset($v['sourceId']) && self::isId($v['sourceId'])) {
            $v['sourceId'] = $this->fromRaw('col', (int) $v['sourceId'], $s, $obj, $path.'.sourceId');
        }
        foreach ($v as $k => $x) {
            if ($k === 'sourceId' && is_array($x)) {
                continue;
            }
            $v[$k] = $this->enc($x, $s, $obj, $raw, $path.'.'.$k, is_string($k) ? $k : null);
        }

        return $v;
    }

    private static function rawKind(string $key, bool $raw): ?string
    {
        if (isset(self::KIT_EXTRA_KEY_RULES[$key])) {
            return self::KIT_EXTRA_KEY_RULES[$key];
        }
        if ($raw) {
            return RefRegistry::KEY_RULES[$key] ?? self::RAW_EXTRA_KEY_RULES[$key] ?? null;
        }

        return null;
    }

    public static function isId(mixed $v): bool
    {
        return (is_int($v) && $v > 0) || (is_string($v) && $v !== '' && strlen($v) <= 19 && ctype_digit($v) && (int) $v > 0);
    }

    /** 原始数字 id → 逻辑键 → 业务键 */
    public function fromRaw(string $kind, int $id, ExportScope $s, string $obj, string $path): array
    {
        if ($kind === 'def') {
            $col = $s->definitionColumn($id);
            $logical = $col !== null ? 'form:'.$col : 'def#'.$id;
        } else {
            $logical = $kind.':'.$id;
        }

        return $this->fromLogical($logical, $s, $obj, $path);
    }

    /** 逻辑键 → {"$ref": 业务键}；包外的 → {"$ref": "ext:<逻辑键>"}（publish 模式报 error） */
    public function fromLogical(string $logical, ExportScope $s, string $obj, string $path): array
    {
        $biz = $s->keys->known($logical);
        if ($biz !== null) {
            return ['$ref' => $biz];
        }
        if ($s->strict()) {
            if (str_starts_with($logical, 'def#')) {
                $s->report->error('UNRESOLVED_DEF_REF', '引用了查不到所属栏目的表单定义 #'.substr($logical, 4).'，不能上架', $obj, $path);
            } else {
                $s->report->error('EXTERNAL_REF', '引用了包外对象 '.$logical.'（市场包不支持跨包引用，请把它一起打包或去掉引用）', $obj, $path);
            }
        }

        return ['$ref' => 'ext:'.$logical];
    }

    /**
     * 成员列表 → 角色占位（按角色去重，保留顺序）。
     *
     * @param  list<mixed>  $list
     * @return list<mixed>
     */
    public function members(array $list, ExportScope $s, string $obj, string $path): array
    {
        $out = [];
        $seen = [];
        foreach ($list as $i => $el) {
            if (is_array($el) && (isset($el['$role']) || isset($el['$member']))) {
                $out[] = $el;

                continue;
            }
            $id = is_array($el) ? ($el['id'] ?? $el['iam_user_id'] ?? $el['user_id'] ?? null) : $el;
            if (! self::isId($id)) {
                $out[] = $el;

                continue;
            }
            $id = (int) $id;
            if (Ids::isPartnerMember($id)) {
                $s->report->error('PARTNER_MEMBER_REF', '引用了伙伴员工的影子成员（≥90 亿号段），已去掉', $obj, $path.'.'.$i);

                continue;
            }
            $role = $s->memberRoles[$id] ?? null;
            if ($role === null) {
                if ($s->strict()) {
                    $s->report->error('UNMAPPED_MEMBER', '成员 #'.$id.' 没有归入任何角色，已去掉；请在导出向导里把它归到一个角色', $obj, $path.'.'.$i);

                    continue;
                }
                $out[] = ['$member' => $el];

                continue;
            }
            if (isset($seen[$role])) {
                continue;
            }
            $seen[$role] = true;
            $as = is_array($el) ? (is_int($el['id'] ?? null) ? 'obj_int' : 'obj_str') : (is_int($el) ? 'int' : 'str');
            $out[] = ['$role' => $role, 'as' => $as];
            $s->useRole($role, $obj);
        }

        return $out;
    }

    private function assetRef(int $fileId, ExportScope $s, string $obj, string $path): ?array
    {
        $sha = $s->assetIds[$fileId] ?? null;
        if ($sha !== null) {
            return ['$asset' => $sha];
        }
        if ($s->strict()) {
            $s->report->error('ASSET_NOT_FETCHED', 'oss 文件 #'.$fileId.' 没有收进包里（跨企业不能引用源企业的文件）', $obj, $path);

            return ['$asset' => 'missing:'.$fileId];
        }

        return null;
    }

    private function encString(string $v, ExportScope $s, string $obj, string $path): string
    {
        if ($v === '' || str_starts_with($v, 'data:')) {
            return $v;
        }
        // 数据源编码 cube_<sys>_<col>
        $v = (string) preg_replace_callback('/\bcube_(\d+)_(\d+)\b/', function (array $m) use ($s, $obj, $path): string {
            $sys = $s->keys->known('sys:'.$m[1]);
            $col = $s->keys->known('col:'.$m[2]);
            if ($sys === null || $col === null) {
                $this->fromLogical('col:'.$m[2], $s, $obj, $path);

                return $m[0];
            }

            return 'cube_@@'.$sys.'@@_@@'.$col.'@@';
        }, $v);
        // 看板 / 聚合页 pageId
        $v = (string) preg_replace_callback('/^(dashboard|aggregate)_(\d+)$/', function (array $m) use ($s, $obj, $path): string {
            $col = $s->keys->known('col:'.$m[2]);
            if ($col === null) {
                $this->fromLogical('col:'.$m[2], $s, $obj, $path);

                return $m[0];
            }

            return $m[1].'_@@'.$col.'@@';
        }, $v);
        // 数据流数据集 data_factory:<flow>
        $v = (string) preg_replace_callback('/\bdata_factory:(\d+)\b/', function (array $m) use ($s, $obj, $path): string {
            $df = $s->keys->known('df:'.$m[1]);
            if ($df === null) {
                $this->fromLogical('df:'.$m[1], $s, $obj, $path);

                return $m[0];
            }

            return 'data_factory:@@'.$df.'@@';
        }, $v);
        // 数据流物化表 df_rt_<company>_<app>_<flow>_<rand>（聚合页 source.tableName）
        $v = (string) preg_replace_callback('/\bdf_rt_\d+_\d+_(\d+)_[A-Za-z0-9]+\b/', function (array $m) use ($s, $obj, $path): string {
            $df = $s->keys->known('df:'.$m[1]);
            if ($df === null) {
                $this->fromLogical('df:'.$m[1], $s, $obj, $path);

                return $m[0];
            }

            return '@@dftable:'.$df.'@@';
        }, $v);
        // oss 文件地址
        if (str_contains($v, '/oss/files/')) {
            $v = (string) preg_replace_callback('#/oss/files/(\d+)#', function (array $m) use ($s, $obj, $path): string {
                $sha = $s->assetIds[(int) $m[1]] ?? null;
                if ($sha === null) {
                    $this->assetRef((int) $m[1], $s, $obj, $path);

                    return $m[0];
                }

                return '/oss/files/@@asset:'.$sha.'@@';
            }, $v);
        }

        return $v;
    }

    // ======================================================== 安装方向

    /**
     * 业务键 → 目标企业（见 InstallScope 的两种模式）。解析不了一律抛 LocalizeException。
     */
    public function fromPortable(mixed $data, InstallScope $scope, string $path = '$'): mixed
    {
        return $this->dec($data, $scope, $path);
    }

    private function dec(mixed $v, InstallScope $s, string $path): mixed
    {
        if (is_string($v)) {
            return $this->decString($v, $s, $path);
        }
        if (! is_array($v)) {
            return $v;
        }
        if (isset($v['$ref']) && is_string($v['$ref']) && count($v) === 1) {
            return $this->decRef($v['$ref'], $s, $path);
        }
        if (isset($v['$asset']) && count($v) === 1) {
            $a = $s->assets[(string) $v['$asset']] ?? null;
            if ($a === null) {
                throw new LocalizeException('资产 '.$v['$asset'].' 没有上传到目标企业', 'asset:'.$v['$asset'], $path);
            }

            return (int) $a['id'];
        }
        if (isset($v['$field']) && is_string($v['$field'])) {
            $m = $s->fieldMap[$v['$field']] ?? null;
            $as = (string) ($v['as'] ?? 'id');
            if ($m === null || ! isset($m[$as])) {
                throw new LocalizeException('字段需求 '.$v['$field'].' 没有映射到目标表单的字段', $v['$field'], $path);
            }

            return $m[$as];
        }
        if (isset($v['$member']) && count($v) === 1) {
            return $v['$member'];
        }
        if (array_is_list($v)) {
            $out = [];
            $seen = [];
            $expanded = false;
            foreach ($v as $i => $el) {
                if (is_array($el) && isset($el['$role']) && is_string($el['$role'])) {
                    $expanded = true;
                    foreach ($this->expandRole($el, $s, $path.'.'.$i) as $m) {
                        $id = is_array($m) ? (string) $m['id'] : (string) $m;
                        if (! isset($seen[$id])) {
                            $seen[$id] = true;
                            $out[] = $m;
                        }
                    }

                    continue;
                }
                $d = $this->dec($el, $s, $path.'.'.$i);
                if ($expanded || $seen !== []) {
                    $id = is_array($d) ? (isset($d['id']) && ! is_array($d['id']) ? (string) $d['id'] : null) : (is_scalar($d) ? (string) $d : null);
                    if ($id !== null) {
                        if (isset($seen[$id])) {
                            continue;
                        }
                        $seen[$id] = true;
                    }
                }
                $out[] = $d;
            }

            return $out;
        }
        foreach ($v as $k => $x) {
            $v[$k] = $this->dec($x, $s, $path.'.'.$k);
        }

        return $v;
    }

    /** @return list<mixed> */
    private function expandRole(array $el, InstallScope $s, string $path): array
    {
        $role = (string) $el['$role'];
        if (! array_key_exists($role, $s->bindings)) {
            throw new LocalizeException('角色 '.$role.' 没有绑定成员', $role, $path);
        }
        $out = [];
        foreach ($s->bindings[$role] as $m) {
            $id = (int) (is_array($m) ? ($m['id'] ?? 0) : $m);
            if ($id <= 0) {
                continue;
            }
            $name = is_array($m) ? (string) ($m['name'] ?? '') : '';
            $out[] = match ((string) ($el['as'] ?? 'obj_str')) {
                'int' => $id,
                'str' => (string) $id,
                'obj_int' => ['id' => $id, 'name' => $name],
                default => ['id' => (string) $id, 'name' => $name],
            };
        }

        return $out;
    }

    private function decRef(string $ref, InstallScope $s, string $path): mixed
    {
        if (str_starts_with($ref, 'ext:')) {
            $logical = substr($ref, 4);
        } else {
            $logical = $s->logicalOf($ref);
            if ($logical === null) {
                throw new LocalizeException('引用 '.$ref.' 在目标企业里没有对应对象', $ref, $path);
            }
        }
        $kind = (string) strstr($logical, ':', true);
        if ($s->mode === InstallScope::LOGICAL && (in_array($kind, InstallScope::KIT_KINDS, true) || str_starts_with($logical, 'def#'))) {
            return ['$ref' => $logical];
        }
        if (str_starts_with($logical, 'def#')) {
            return (int) substr($logical, 4);
        }
        $id = $s->idOfLogical($logical);
        if ($id === null) {
            throw new LocalizeException('引用 '.$ref.'（'.$logical.'）解析不出目标企业 id', $ref, $path);
        }

        return $id;
    }

    private function decString(string $v, InstallScope $s, string $path): string
    {
        if (! str_contains($v, '@@')) {
            return $v;
        }

        return (string) preg_replace_callback('/@@([a-z_]+(?::[A-Za-z0-9_\/.\-]+)?)@@/', function (array $m) use ($s, $path): string {
            $t = $m[1];
            if (str_starts_with($t, 'asset:')) {
                $a = $s->assets[substr($t, 6)] ?? null;
                if ($a === null) {
                    throw new LocalizeException('资产 '.$t.' 没有上传到目标企业', $t, $path);
                }

                return (string) $a['id'];
            }
            if (str_starts_with($t, 'dftable:')) {
                $r = $s->token($t);
                if ($r === null) {
                    throw new LocalizeException('数据流物化表 '.$t.' 还没生成', $t, $path);
                }

                return $r;
            }
            $logical = $s->logicalOf($t);
            $id = $logical !== null ? $s->idOfLogical($logical) : null;
            if ($id === null) {
                throw new LocalizeException('字符串里的引用 '.$t.' 在目标企业里没有对应对象', $t, $path);
            }

            return (string) $id;
        }, $v);
    }

    /** 内容里是否还带「合并前解析不了」的字符串令牌（看板 pageId、数据集等）—— 这类对象推迟到合并之后补装 */
    public static function hasTokens(mixed $data): bool
    {
        if (is_string($data)) {
            return str_contains($data, '@@');
        }
        if (is_array($data)) {
            foreach ($data as $x) {
                if (self::hasTokens($x)) {
                    return true;
                }
            }
        }

        return false;
    }
}
