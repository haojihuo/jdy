<?php

namespace App\Market\Support;

use App\Market\Ports\PortContext;
use App\Market\Ports\PortFactory;
use App\Support\InstallerException;
use App\Tenant\TenantConnections;
use Illuminate\Support\Facades\Log;
use Jdy2\TenantKit\Portable\PortablePackage;

/**
 * 用量自检：装这个应用要用多少、企业已经用了多少、套餐上限多少，放不放得下。
 *
 * 需要量全部从安装包里的对象数出来（表单几张、数据流几条……），不认识也不写死任何一个应用；
 * 升级、补装时传已装对象的业务键，只算还没有的那部分。
 * 已用量现数：应用、表单、报表读租户库，生成规则、数据流问各自的服务，其余用计费快照。
 *
 * 两处用：
 *  - look()   安装前给人看（详情页、下单页、安装向导），查不到的项只提示；
 *  - guard()  真要装的时候（建任务、任务拿到企业锁之后各一次），放不下或查不到就拒绝。
 *             同一家企业的安装任务由企业锁排队，所以锁里再数一次就不会两个一起挤进来。
 */
class UsageCheck
{
    /** 有上限的项：计量项 => [名字, 单位] */
    public const METERS = [
        'max_cube_systems' => ['应用', '个'],
        'max_forms_per_system' => ['表单', '张'],
        'data_factory_cards' => ['数据流', '条'],
        'max_docgen_rules' => ['自动生成规则', '条'],
        'max_reports' => ['报表', '张'],
        'crontab_tasks' => ['消息任务', '个'],
        'max_records' => ['数据记录', '条'],
        'storage_mb' => ['存储空间', 'MB'],
    ];

    /** 没有上限、只告诉人有多少的项：对象类型 => [名字, 单位] */
    private const COUNT_ONLY = ['dataset' => ['数据源', '个'], 'approval' => ['审批流', '条'], 'print' => ['打印模板', '个'], 'ai_tool' => ['AI 小工具', '个'], 'qrcode' => ['二维码', '个']];

    /** 装上以后要能跑，套餐里必须开着的功能：对象类型 => [功能键, 名字] */
    private const FEATURES = ['dataflow' => ['f_data_factory', '数据工厂'], 'docgen' => ['f_docgen', '单据自动生成'], 'ai_tool' => ['f_ai_tools', 'AI 小工具'], 'message' => ['f_message_push', '消息推送']];

    public function __construct(
        private readonly PlanLimits $plan,
        private readonly TenantConnections $tenants,
        private readonly PortFactory $ports,
    ) {}

    /**
     * 需要量。$have = 已装对象的业务键（升级 / 补装）；$only = 只数这些类型（补装只建适配器对象）。
     *
     * @param  array<string, mixed>  $have
     * @param  list<string>|null  $only
     * @return array{meters: array<string, int>, counts: array<string, int>, features: list<string>}
     */
    public function demand(PortablePackage $pkg, string $targetKind, array $have = [], ?array $only = null): array
    {
        $n = [];
        $rows = 0;
        $batch2 = $this->ports->batch2();
        foreach ($pkg->objects as $key => $o) {
            $type = (string) $o['type'];
            if (isset($have[$key]) || ($only !== null && ! in_array($type, $only, true)) || (! $batch2 && in_array($type, PortablePackage::BATCH2_TYPES, true))) {
                continue;
            }
            $n[$type] = ($n[$type] ?? 0) + 1;
            if ($type === 'demo') {
                $d = (array) $o['data'];
                $rows += count((array) ($d['records'] ?? $d['rows'] ?? []));
            }
        }
        $bytes = 0;
        if ($have === []) {
            foreach ($pkg->assets as $a) {
                $bytes += strlen((string) $a['bytes']);
            }
        }
        $meters = array_filter([
            'max_cube_systems' => $targetKind === 'new_system' ? 1 : 0,
            'max_forms_per_system' => $n['form'] ?? 0,
            'data_factory_cards' => $n['dataflow'] ?? 0,
            'max_docgen_rules' => $n['docgen'] ?? 0,
            'max_reports' => $n['page'] ?? 0,
            'crontab_tasks' => $n['message'] ?? 0,
            'max_records' => $rows,
            'storage_mb' => (int) ceil($bytes / 1048576),
        ]);

        return ['meters' => $meters, 'counts' => array_intersect_key($n, self::COUNT_ONLY), 'features' => array_values(array_intersect(array_keys(self::FEATURES), array_keys($n)))];
    }

    /** 几个子包一起装：逐项相加；表单按「每个应用」算，取最大的一个 */
    public static function sum(array $demands): array
    {
        $out = ['meters' => [], 'counts' => [], 'features' => []];
        foreach ($demands as $d) {
            foreach ($d['meters'] as $k => $v) {
                $out['meters'][$k] = $k === 'max_forms_per_system' ? max($out['meters'][$k] ?? 0, $v) : ($out['meters'][$k] ?? 0) + $v;
            }
            foreach ($d['counts'] as $k => $v) {
                $out['counts'][$k] = ($out['counts'][$k] ?? 0) + $v;
            }
            $out['features'] = array_values(array_unique(array_merge($out['features'], $d['features'])));
        }

        return $out;
    }

    /**
     * @param  int  $systemId  装进已有系统 / 升级时的系统号（新建系统传 0）
     * @return array{ok: bool, limited: bool, plan: ?string, rows: list<array<string, mixed>>, missing: list<array{key: string, name: string}>, unknown: list<string>, advice: ?string, upgrade_to: ?array{code: string, name: string}}
     */
    public function look(int $company, array $demand, int $systemId = 0): array
    {
        $ent = $this->plan->snapshot($company);
        $limited = is_array($ent);
        $rows = [];
        $unknown = [];
        $short = [];
        foreach ($demand['meters'] as $key => $need) {
            [$name, $unit] = self::METERS[$key];
            $limit = $limited ? ($this->plan->limit($ent, $key) ?? -1) : -1;
            $used = $limit >= 0 || $key === 'max_cube_systems' ? $this->used($company, $key, $systemId, $ent) : null;
            $row = ['key' => $key, 'name' => $name, 'unit' => $unit, 'per_app' => $key === 'max_forms_per_system', 'need' => $need, 'used' => $used, 'limit' => $limit,
                'remain' => $limit >= 0 && $used !== null ? max(0, $limit - $used) : null, 'ok' => true, 'short' => 0];
            if ($limit >= 0) {
                if ($used === null) {
                    $unknown[] = $name;
                    $row['ok'] = $need <= $limit;
                } else {
                    $row['ok'] = $used + $need <= $limit;
                }
                if (! $row['ok']) {
                    $row['short'] = ($used ?? 0) + $need - $limit;
                    $short[] = $row;
                }
            }
            $rows[] = $row;
        }
        foreach ($demand['counts'] as $type => $need) {
            [$name, $unit] = self::COUNT_ONLY[$type];
            $rows[] = ['key' => $type, 'name' => $name, 'unit' => $unit, 'per_app' => false, 'need' => $need, 'used' => null, 'limit' => -1, 'remain' => null, 'ok' => true, 'short' => 0];
        }
        $missing = [];
        foreach ($demand['features'] as $type) {
            [$f, $name] = self::FEATURES[$type];
            if ($limited && isset($ent['features'][$f]) && (int) $ent['features'][$f] !== 1) {
                $missing[] = ['key' => $f, 'name' => $name];
            }
        }
        $out = ['ok' => $short === [] && $missing === [], 'limited' => $limited, 'plan' => $limited ? (string) ($ent['edition_name'] ?? '当前套餐') : null,
            'rows' => $rows, 'missing' => $missing, 'unknown' => $unknown, 'advice' => null, 'upgrade_to' => null];
        if (! $out['ok']) {
            $needs = [];
            foreach ($rows as $r) {
                if (isset(self::METERS[$r['key']])) {
                    $needs[$r['key']] = ($r['used'] ?? 0) + $r['need'];
                }
            }
            foreach ($demand['features'] as $type) {
                $needs[self::FEATURES[$type][0]] = 1;
            }
            $fit = $this->plan->fit($company, $needs);
            $out['upgrade_to'] = $fit['edition'] ?? null;
            $out['advice'] = self::advice($short, $missing, $fit);
        }

        return $out;
    }

    /** 真要装时用：放不下 → 412；上限或已用量查不到 → 503（不猜、不放行） */
    public function guard(int $company, array $demand, int $systemId = 0): void
    {
        if ($demand['meters'] === [] && $demand['features'] === []) {
            return;
        }
        if ($this->plan->unavailable($company)) {
            throw new InstallerException('UPSTREAM_UNAVAILABLE', '暂时查不到企业套餐的用量，这次先不装，请过一会儿再试', 503, ['service' => 'billing']);
        }
        $r = $this->look($company, $demand, $systemId);
        if (! $r['ok']) {
            throw new InstallerException('INSTALL_PRECHECK_FAILED', self::sentence($r), 412, ['items' => self::items($r), 'usage' => $r]);
        }
        if ($r['unknown'] !== []) {
            throw new InstallerException('UPSTREAM_UNAVAILABLE', '暂时查不到已经用了多少（'.implode('、', $r['unknown']).'），这次先不装，请过一会儿再试', 503, ['service' => 'usage']);
        }
    }

    /**
     * 预检条目（market 和前端按 level=error 挡住安装；data 与计费「额度不足」同形，前端可直接弹升级框）
     *
     * @return list<array<string, mixed>>
     */
    public static function items(array $r): array
    {
        $out = [];
        $plan = '「'.($r['plan'] ?? '当前套餐').'」';
        foreach ($r['rows'] as $row) {
            if (! $row['ok']) {
                $out[] = ['key' => 'quota:'.$row['key'], 'level' => 'error', 'msg' => self::line($row, $plan), 'fix_url' => '/plan-center',
                    'data' => ['meter' => $row['key'], 'name' => $row['name'], 'unit' => $row['unit'], 'limit' => $row['limit'], 'used' => $row['used'], 'need' => ($row['used'] ?? 0) + $row['need'],
                        'can_overage' => false, 'upgrade_to' => $r['upgrade_to']['code'] ?? null]];
            }
        }
        foreach ($r['missing'] as $m) {
            $out[] = ['key' => 'feature:'.$m['key'], 'level' => 'error', 'msg' => '这个应用要用「'.$m['name'].'」，'.$plan.'没有这个功能', 'fix_url' => '/plan-center',
                'data' => ['feature' => $m['key'], 'name' => $m['name'], 'upgrade_to' => $r['upgrade_to']['code'] ?? null]];
        }
        foreach ($r['unknown'] as $name) {
            $out[] = ['key' => 'usage_unknown', 'level' => 'warn', 'msg' => '暂时查不到'.$name.'已经用了多少，安装时会再检查一次', 'fix_url' => null];
        }

        return $out;
    }

    /** 拒绝时的一整句（任务失败原因、接口报错直接给人看；「装不下」开头，market 据此原样显示） */
    public static function sentence(array $r): string
    {
        $msgs = array_column(array_filter(self::items($r), static fn ($i) => $i['level'] === 'error'), 'msg');

        return '装不下：'.implode('；', $msgs).'。'.($r['advice'] ?? '');
    }

    /** 装到一半被别的服务以「数量超了」挡下来的（预检之后又被别人占掉）：这种半成品不能留 */
    public static function refusedByQuota(array $errors): bool
    {
        foreach ($errors as $e) {
            if ((int) ($e['http_status'] ?? 0) === 402 || preg_match('/HTTP 402|QUOTA_EXCEEDED|FEATURE_NOT_IN_PLAN|额度不足|套餐上限|规则数量会超过上限|没有开通这个功能|未开通该功能/u', (string) ($e['message'] ?? '')) === 1) {
                return true;
            }
        }

        return false;
    }

    private static function line(array $row, string $plan): string
    {
        $u = ' '.$row['unit'];
        if ($row['per_app']) {
            $used = (int) ($row['used'] ?? 0);

            return ($used > 0 ? '要加 '.$row['need'].$u.'表单，目标应用里已有 '.$used.$u : '这个应用有 '.$row['need'].$u.'表单').'，'.$plan.'每个应用最多 '.$row['limit'].$u.'，多出 '.$row['short'].$u;
        }

        return $row['name'].'要 '.$row['need'].$u.'，'.$plan.'最多 '.$row['limit'].$u.'，已用 '.(int) ($row['used'] ?? 0).$u.'，还差 '.$row['short'].$u;
    }

    /** 怎么办：腾得出来才说「删掉不用的」；升级只推荐每一项都放得下的那一档 */
    private static function advice(array $short, array $missing, ?array $fit): string
    {
        $free = [];
        $canFree = $missing === [];
        foreach ($short as $r) {
            if (($r['used'] ?? 0) >= $r['short'] && $r['need'] <= $r['limit']) {
                $free[] = $r['short'].' '.$r['unit'].'不用的'.$r['name'];
            } else {
                $canFree = false; // 全删光也放不下
            }
        }
        $up = match (true) {
            $fit === null => '升级套餐',
            isset($fit['edition']) => '升级到「'.$fit['edition']['name'].'」',
            default => null,
        };
        $del = $canFree && $free !== [] ? '删掉 '.implode('、', $free) : null;

        return match (true) {
            $del !== null && $up !== null => '可以先'.$del.'，或者'.$up.'，再来安装。',
            $del !== null => '可以先'.$del.'，再来安装。',
            $up !== null => '需要'.$up.'才能装。',
            default => '目前在售的套餐都放不下，请联系平台。',
        };
    }

    /** 计费权益快照要的三项（计费自己数不了）：现在用了多少；null = 查不到。@return array<string, int|null> */
    public function live(int $company): array
    {
        $out = [];
        foreach (['max_reports', 'data_factory_cards', 'max_docgen_rules'] as $k) {
            $out[$k] = $this->used($company, $k, 0, null);
        }

        return $out;
    }

    /** 已经用了多少；null = 查不到 */
    private function used(int $company, string $key, int $systemId, ?array $ent): ?int
    {
        try {
            return match ($key) {
                'max_cube_systems' => $this->count($company, 'SELECT COUNT(*) AS n FROM system_apps'),
                'max_forms_per_system' => $systemId > 0 ? $this->forms($company, $systemId) : 0,
                'max_reports' => $this->reports($company),
                'data_factory_cards', 'max_docgen_rules' => $this->ports->usage(new PortContext($company, 0, 0), $key),
                default => is_numeric($ent['meters'][$key]['used'] ?? null) ? (int) $ent['meters'][$key]['used'] : 0, // 没上报过 = 还没用
            };
        } catch (\Throwable $e) {
            Log::warning('installer.usage_unknown', ['company_id' => $company, 'meter' => $key, 'error' => mb_substr($e->getMessage(), 0, 200)]);

            return null;
        }
    }

    private function count(int $company, string $sql): int
    {
        return (int) ($this->tenants->db($company)->select($sql)[0]['n'] ?? 0);
    }

    /** 与 forms-service 的拦截同口径：有定义的表单栏目数 */
    private function forms(int $company, int $systemId): int
    {
        $db = $this->tenants->db($company);
        $t = $this->tenants->names()->definitions($systemId);

        return $db->hasTable($t) ? $this->count($company, 'SELECT COUNT(DISTINCT column_id) AS n FROM '.$db->q($t).' WHERE system_id = '.$systemId) : 0;
    }

    /** 与 company-service 的拦截（Jdy2Billing\ReportQuota）同口径：还在用的栏目里，设计过内容的仪表盘 + 聚合表 */
    private function reports(int $company): int
    {
        $db = $this->tenants->db($company);
        $n = 0;
        foreach (['dashboard' => 'dashboard_definitions', 'aggregate' => 'aggregate_definitions'] as $type => $t) {
            if ($db->hasTable($t)) {
                $n += $this->count($company, 'SELECT COUNT(DISTINCT c.id) AS n FROM system_columns c JOIN '.$db->q($t)." d ON d.column_id = c.id AND d.system_app_id = c.system_app_id WHERE c.deleted_at IS NULL AND c.node_type = '".$type."'");
            }
        }

        return $n;
    }
}
