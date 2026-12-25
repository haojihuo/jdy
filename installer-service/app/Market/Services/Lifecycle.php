<?php

namespace App\Market\Services;

use App\Market\Ports\PortContext;
use App\Market\Ports\PortFactory;
use App\Market\Support\PackageRepository;
use App\Tenant\TenantConnections;
use Jdy2\TenantKit\Adapters\InstallContext;
use Jdy2\TenantKit\Package\LogicalPackage;
use Jdy2\TenantKit\Portable\ExportScope;
use Jdy2\TenantKit\Portable\InstallScope;
use Jdy2\TenantKit\Portable\PortablePackage;
use Jdy2\TenantKit\Portable\Portabilizer;
use Jdy2\TenantKit\Portable\PortableRefs;
use Jdy2\TenantKit\Reader\TenantReader;

/**
 * 已装实例的公共动作（升级、回滚、修复、卸载、导出共用）：读现状、镜像导出（客户现状 = ours）、只补装缺的适配器对象。
 */
class Lifecycle
{
    public function __construct(
        private readonly TenantConnections $tenants,
        private readonly PackageRepository $repo,
        private readonly PortFactory $ports,
        private readonly Installations $installations,
    ) {}

    public function reader(int $company): TenantReader
    {
        return new TenantReader($this->tenants->db($company), $this->tenants->docs($company), $this->tenants->names());
    }

    /** 实例装的那个包（不验签：装的时候验过；仓库每次读都核 sha256） */
    public function installedPackage(object $inst): PortablePackage
    {
        return $this->repo->read((string) $inst->package_sha256, false)['package'];
    }

    public function prodNow(object $inst): LogicalPackage
    {
        $sys = (int) $inst->system_id;

        return $this->reader((int) $inst->company_id)->read($sys > 0 ? [$sys] : []);
    }

    /** 角色定义（镜像导出要用）：包里的角色 + 本实例的绑定成员 */
    public function roles(PortablePackage $pkg, object $inst): array
    {
        $b = (array) (json_decode((string) ($inst->bindings_json ?? ''), true) ?: []);
        $out = [];
        foreach ((array) ($pkg->manifest['roles'] ?? []) as $r) {
            $k = (string) ($r['key'] ?? '');
            if ($k !== '') {
                $out[] = ['key' => $k, 'name' => (string) ($r['name'] ?? $k), 'members' => array_values(array_filter(array_map(static fn ($m) => (int) (is_array($m) ? ($m['id'] ?? 0) : $m), (array) ($b[$k] ?? []))))];
            }
        }

        return $out;
    }

    /** 客户现状的镜像包（沿用安装时的业务键，COPY 升级的 ours、升级前快照、数据导出的配置快照都用它） */
    public function mirror(object $inst, PortablePackage $base, PortContext $pc, ?LogicalPackage $prodNow = null, bool $ownById = false): PortablePackage
    {
        $prodNow ??= $this->prodNow($inst);
        $installed = $this->installations->keys((int) $inst->id);
        $res = (new Portabilizer($this->ports->assets($pc)))->export($prodNow, [
            'mode' => ExportScope::MIRROR, 'kind' => $base->kind() === 'template.form' ? 'template.form' : 'system', 'previous_keys' => $installed, 'own_by_id' => $ownById, 'roles' => $this->roles($base, $inst),
            'package' => (array) ($base->manifest['package'] ?? []),
        ], $this->ports->registry($pc, true)->all());

        return $res['package'];
    }

    /**
     * 只补装「包里有、实例里没有」的适配器对象（升级新加的数据流 / 消息…、修复部分成功的安装）。
     * kit 的适配器 install() 会装包里该类型的全部对象，所以先克隆一个只剩缺失对象的包再交给它们。
     *
     * @return array{installed: array<string, string>, journal: list<array>, changes: list<string>, errors: list<array>, added: list<string>}
     */
    public function topUp(PortablePackage $pkg, array $installed, int $sysId, PortContext $pc, array $opt, ?callable $log = null): array
    {
        $registry = $this->ports->registry($pc);
        $types = array_map(static fn ($a) => $a->type(), $registry->all());
        $sub = clone $pkg;
        $missing = [];
        foreach ($sub->objects as $k => $o) {
            if (in_array($o['type'], $types, true)) {
                if (isset($installed[$k])) {
                    unset($sub->objects[$k]);
                } else {
                    $missing[] = $k;
                }
            }
        }
        $out = ['installed' => $installed, 'journal' => [], 'changes' => [], 'errors' => [], 'added' => []];
        if ($missing === []) {
            return $out;
        }
        $scope = new InstallScope($installed, (array) ($opt['bindings'] ?? []), (array) ($opt['field_map'] ?? []), [], InstallScope::ID);
        $refs = new PortableRefs();
        foreach (['pre', 'post', 'final'] as $phase) {
            $ctx = new InstallContext($sub, $out['installed'], $scope, $refs, $sysId, $opt);
            foreach ($registry->phase($phase) as $a) {
                $a->install($ctx);
            }
            foreach ($ctx->journal as $i => $e) {
                $out['journal'][] = $e;
                $out['changes'][] = $ctx->changes[$i] ?? $e['op'];
                if ($log !== null) {
                    $log($ctx->changes[$i] ?? $e['op'], (string) $e['op'], $e);
                }
            }
            $out['errors'] = array_merge($out['errors'], $ctx->errors);
            $out['installed'] = $ctx->installed;
        }
        $out['added'] = array_values(array_intersect($missing, array_keys($out['installed'])));

        return $out;
    }

    /** 表单最新定义里 字段 code → 字段 id（数据迁移用） */
    public function fieldIdsFn(int $company): callable
    {
        return function (int $sys, int $col) use ($company): array {
            $f = $this->reader($company)->read([$sys])->get('form:'.$col);
            $out = [];
            foreach ((array) ($f['data']['fieldSchema'] ?? []) as $fd) {
                if (isset($fd['code'])) {
                    $out[(string) $fd['code']] = (string) ($fd['id'] ?? $fd['fieldId'] ?? $fd['code']);
                }
            }

            return $out;
        };
    }

    /** 安装实例名下全部表单栏目 id（数据导出 / 数据量） */
    public function formColumns(object $inst): array
    {
        $cols = [];
        try {
            $pkg = $this->installedPackage($inst);
        } catch (\Throwable) {
            $pkg = null;
        }
        foreach ($this->installations->keys((int) $inst->id) as $biz => $logical) {
            // 只要真有表单的栏目（分组、看板栏目也会分到 col:x，但包里没有 form:x）
            if (str_starts_with((string) $biz, 'col:') && str_starts_with($logical, 'col:') && ($pkg === null || $pkg->has('form:'.substr((string) $biz, 4)))) {
                $cols[(string) $biz] = (int) substr($logical, 4);
            }
        }
        if ($cols === [] && in_array($inst->target_kind, ['onto_form'], true)) {
            $a = json_decode((string) $inst->anchor_ids_json, true) ?: [];
            if (! empty($a['column_id'])) {
                $cols['target'] = (int) $a['column_id'];
            }
        }

        return $cols;
    }
}
