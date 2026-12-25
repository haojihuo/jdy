<?php

namespace App\Market\Support;

use App\Tenant\HttpProductionWriter;
use App\Tenant\TenantConnections;
use Illuminate\Support\Facades\Http;
use Jdy2\TenantKit\Merge\ProductionWriter;
use Jdy2\TenantKit\Merge\WriteFailure;
use Jdy2\TenantKit\Store\Db;
use Jdy2\TenantKit\Store\TableNames;

/**
 * 市场安装 / 升级 / 试装用的写口：发布范围写入前，先把「自定义发布成员」补进该系统的访问成员。
 *
 * 上游 company-service 要求 member_scope=custom 的成员必须是该系统的访问成员（sys_app_access_member，status=1），否则整次发布 422
 * 「scopes[0].iam_user_id N is not in system access members」。包里的发布范围按角色绑定解析成成员，新装的系统还没有任何访问成员，
 * 所以带角色的表单一律发布失败（MD 端到端在真实 company-service 上发现；MI 的测试用 EmulatedWriter 不校验）。
 *
 * 做法（只在 MI 自己的代码里，不动 kit / 非 Market 的写口）：
 *  1. 发布前读租户库（只读连接）：该系统现有访问成员、这些成员里哪些是本企业在职的 iam 用户；
 *  2. 缺的、且是真实在职成员的 → PUT /api/v1/system-apps/{id}/access-members（整份替换 = 现有 ∪ 缺的，不删任何人）；
 *  3. 仍不是访问成员的 id（不存在 / 离职 / 审核沙箱的合成成员）从该条范围里去掉；一条范围的人全被去掉就整条不发；
 *     全部范围都不剩 → 栏目上已经限定过成员的保持不动；否则只发给安装人（没有就发给超管）。不能按上游默认发布：
 *     那是「全员」，包里写明只给财务 / 人事看的表单会变成人人能进。去掉的记在 $dropped 里。
 */
class AccessMembersWriter extends HttpProductionWriter
{
    /** @var list<array{app: int, column: int, iam_user_ids: list<int>}> 被去掉的成员（审核沙箱 G5 回环据此不比自定义范围） */
    public array $dropped = [];

    public function __construct(
        private readonly int $company,
        private readonly int $user,
        private readonly Db $db,
        TableNames $names,
    ) {
        parent::__construct($company, $user, $db, $names);
    }

    /** 工厂给的是 HTTP 写口时换成本类（同参数）；单测里的 EmulatedWriter 等原样返回 */
    public static function wrap(ProductionWriter $w, int $company, int $user): ProductionWriter
    {
        if ($w instanceof self || ! $w instanceof HttpProductionWriter) {
            return $w;
        }
        $tc = app(TenantConnections::class);

        return new self($company, $user, $tc->db($company), $tc->names());
    }

    public function publishForm(int $app, int $column, ?array $scopes): void
    {
        parent::publishForm($app, $column, $this->ensureMembers($app, $column, $scopes) ?? $this->closed($app, $column, $scopes));
    }

    public function publishPage(int $app, int $column, int $definitionId, ?array $scopes): void
    {
        parent::publishPage($app, $column, $definitionId, $this->ensureMembers($app, $column, $scopes) ?? $this->closed($app, $column, $scopes));
    }

    /** @return list<array<string, mixed>>|null */
    public function ensureMembers(int $app, int $column, ?array $scopes): ?array
    {
        if ($scopes === null) {
            return null;
        }
        $want = [];
        foreach ($scopes as $s) {
            if (($s['member_scope'] ?? '') === 'custom') {
                foreach ((array) ($s['iam_user_ids'] ?? []) as $id) {
                    if ((int) $id > 0) {
                        $want[(int) $id] = true;
                    }
                }
            }
        }
        if ($want === []) {
            return $scopes;
        }
        $current = $this->accessMembers($app);
        $missing = array_values(array_diff(array_keys($want), $current));
        if ($missing !== []) {
            $real = array_map('intval', array_column($this->db->select('SELECT id FROM iam_user WHERE company_id = ? AND employment_status = 1 AND deleted_at IS NULL AND id IN '.Db::in($missing), [$this->company]), 'id'));
            if ($real !== []) {
                $this->putMembers($app, array_values(array_unique(array_merge($current, $real))));
                $current = array_values(array_unique(array_merge($current, $real)));
            }
        }
        $allowed = array_fill_keys($current, true);
        $out = [];
        $dropped = [];
        foreach ($scopes as $s) {
            if (($s['member_scope'] ?? '') !== 'custom') {
                $out[] = $s;

                continue;
            }
            $keep = [];
            foreach ((array) ($s['iam_user_ids'] ?? []) as $id) {
                isset($allowed[(int) $id]) ? $keep[] = (int) $id : $dropped[] = (int) $id;
            }
            if ($keep !== []) {
                $out[] = array_replace($s, ['iam_user_ids' => $keep]);
            }
        }
        if ($dropped !== []) {
            $this->dropped[] = ['app' => $app, 'column' => $column, 'iam_user_ids' => array_values(array_unique($dropped))];
        }

        return $out === [] ? null : $out;
    }

    /**
     * 包里限定了成员、但一个都绑不上时的范围：只给安装人，没有就给在职超管。返回 null = 交给上游（调用方没给范围，或栏目上已有限定成员的范围）。
     *
     * @return list<array<string, mixed>>|null
     */
    public function closed(int $app, int $column, ?array $scopes): ?array
    {
        if ($scopes === null || $scopes === []) {
            return null;
        }
        if ($this->db->select("SELECT id FROM form_publish_scope WHERE company_id = ? AND system_app_id = ? AND column_id = ? AND member_scope = 'custom' LIMIT 1", [$this->company, $app, $column]) !== []) {
            return null;
        }
        $base = 'SELECT id FROM iam_user WHERE company_id = ? AND employment_status = 1 AND deleted_at IS NULL AND ';
        $ids = array_column($this->db->select($base.'user_id = ?', [$this->company, $this->user]), 'id')
            ?: array_column($this->db->select($base."permission_level = 'super_admin'", [$this->company]), 'id');
        if ($ids === []) {
            return null;
        }

        return $this->ensureMembers($app, $column, [['data_scope' => 'manage_all', 'member_scope' => 'custom', 'iam_user_ids' => array_map('intval', $ids), 'sort_order' => 0]]);
    }

    /**
     * 这个系统的访问成员里哪些人被冻结了：iam_user id => 名字。冻结记在账号库里，只能问企业服务。
     * 问不到返回 null，由调用方按没查处理（写的时候企业服务自己还会拦）。
     *
     * @return array<int, string>|null
     */
    public function frozenMembers(int $app): ?array
    {
        $token = (string) config('installer.services.internal_service_token', '');
        try {
            $r = Http::timeout((int) config('installer.services.timeout', 30))->acceptJson()->withHeaders(array_filter([
                'X-Company-Id' => (string) $this->company, 'X-User-Id' => (string) $this->user, 'X-Operator-Id' => (string) $this->user,
                'X-Internal-Service-Token' => $token !== '' ? $token : null, 'X-Service-Name' => 'installer-service',
            ]))->get(config('installer.services.company').'/api/v1/system-apps/'.$app.'/access-members');
        } catch (\Throwable) {
            return null;
        }
        if (! $r->successful() || ! is_array($r->json('items'))) {
            return null;
        }
        $out = [];
        foreach ($r->json('items') as $m) {
            if (is_array($m) && ($m['member_status'] ?? null) === 'frozen') {
                $out[(int) ($m['iam_user_id'] ?? 0)] = (string) ($m['display_name'] ?? '');
            }
        }

        return $out;
    }

    /** @return list<int> */
    private function accessMembers(int $app): array
    {
        return array_values(array_unique(array_map('intval', array_column(
            $this->db->select('SELECT iam_user_id FROM sys_app_access_member WHERE company_id = ? AND system_app_id = ? AND status = 1', [$this->company, $app]), 'iam_user_id'))));
    }

    /** @param list<int> $ids */
    private function putMembers(int $app, array $ids): void
    {
        $token = (string) config('installer.services.internal_service_token', '');
        try {
            $r = Http::timeout((int) config('installer.services.timeout', 30))->acceptJson()->withHeaders(array_filter([
                'X-Company-Id' => (string) $this->company, 'X-User-Id' => (string) $this->user, 'X-Operator-Id' => (string) $this->user,
                'X-Internal-Service-Token' => $token !== '' ? $token : null, 'X-Service-Name' => 'installer-service',
            ]))->put(config('installer.services.company').'/api/v1/system-apps/'.$app.'/access-members', ['iam_user_ids' => $ids]);
        } catch (\Throwable $e) {
            throw new WriteFailure('access_members', (string) $app, '服务不可达：'.$e->getMessage());
        }
        if ($r->failed()) {
            throw new WriteFailure('access_members', (string) $app, '补系统访问成员失败：'.(string) ($r->json('message') ?? 'HTTP '.$r->status()), $r->status());
        }
    }
}
