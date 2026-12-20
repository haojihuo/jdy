<?php

namespace App\Market\Services;

use App\Support\InstallerException;
use Illuminate\Support\Facades\DB;
use Jdy2\TenantKit\Portable\PortablePackage;

/**
 * 安装实例（ins_installations / ins_objects / ins_residuals）的读写。安装实例号对 market 是字符串（lic_installations.installation_id），这里是自增 id 的字符串形式。
 */
final class Installations
{
    public const LIVE = ['INSTALLING', 'ACTIVE', 'PARTIAL', 'SUSPENDED'];

    public function create(array $row): int
    {
        return (int) DB::table('ins_installations')->insertGetId($row + ['status' => 'INSTALLING', 'created_at' => now(), 'updated_at' => now()]);
    }

    public function find(int $id): ?object
    {
        return DB::table('ins_installations')->where('id', $id)->first();
    }

    /** 本企业的实例，否则 404（跨企业一律看不到） */
    public function forCompany(int $id, int $companyId): object
    {
        $i = $this->find($id);
        if ($i === null || (int) $i->company_id !== $companyId) {
            throw new InstallerException('NOT_FOUND', '安装实例不存在', 404);
        }

        return $i;
    }

    public function update(int $id, array $cols): void
    {
        DB::table('ins_installations')->where('id', $id)->update($cols + ['updated_at' => now()]);
    }

    /** @return array<string, string> 业务键 → 目标逻辑键 */
    public function keys(int $id): array
    {
        return DB::table('ins_objects')->where('installation_id', $id)->pluck('platform_id', 'object_key')->map(fn ($v) => (string) $v)->all();
    }

    /** 安装 / 升级成功后登记对象（base_hash = 包内对象哈希，升级时据此判定客户有没有改过） */
    public function saveObjects(int $id, array $installedKeys, PortablePackage $pkg): void
    {
        $ver = (string) ($pkg->manifest['package']['version'] ?? '');
        foreach ($installedKeys as $biz => $logical) {
            $o = $pkg->get((string) $biz);
            $kind = $o !== null ? (string) $o['type'] : (string) strstr((string) $biz.':', ':', true);
            DB::table('ins_objects')->updateOrInsert(['installation_id' => $id, 'object_key' => (string) $biz],
                ['kind' => mb_substr($kind, 0, 24), 'platform_id' => (string) $logical, 'base_version' => $ver, 'base_hash' => $o !== null ? PortablePackage::objectHash($o) : null, 'updated_at' => now(), 'created_at' => now()]);
        }
    }

    public function replaceObjects(int $id, array $rows): void
    {
        DB::table('ins_objects')->where('installation_id', $id)->delete();
        foreach ($rows as $r) {
            DB::table('ins_objects')->insert((array) $r + ['installation_id' => $id]);
        }
    }

    /** @return list<array<string, mixed>> */
    public function journal(object $inst): array
    {
        $j = json_decode((string) ($inst->journal_json ?? ''), true);

        return is_array($j) ? $j : [];
    }

    /** 回滚撤不掉的补偿记录进残留队列（平台「残留清理」页，市场 admin/installer/residuals 读） */
    public function residuals(int $installationId, int $taskId, int $companyId, array $incompleteEntries): int
    {
        foreach ($incompleteEntries as $e) {
            DB::table('ins_residuals')->insert(['installation_id' => $installationId, 'task_id' => $taskId, 'company_id' => $companyId,
                'label' => mb_substr((string) ($e['label'] ?? 'residual'), 0, 128), 'message' => mb_substr((string) ($e['message'] ?? ''), 0, 2000),
                'entry_json' => isset($e['entry']) ? json_encode($e['entry'], JSON_UNESCAPED_UNICODE) : null, 'status' => 'OPEN', 'created_at' => now(), 'updated_at' => now()]);
        }

        return count($incompleteEntries);
    }

    /** 事件 / 接口里给 market 的实例摘要 */
    public function brief(object $i): array
    {
        $keys = $this->keys((int) $i->id);
        $tools = [];
        foreach ($keys as $biz => $logical) {
            if (str_starts_with($logical, 'tool:')) {
                $tools[] = (int) substr($logical, 5);
            }
        }

        return ['installation_id' => (string) $i->id, 'company_id' => (int) $i->company_id, 'license_id' => $i->license_id !== null ? (int) $i->license_id : null,
            'product_code' => $i->product_code, 'version' => $i->version, 'version_id' => $i->version_id !== null ? (int) $i->version_id : null,
            'target_kind' => $i->target_kind, 'mode' => $i->mode, 'status' => $i->status, 'sandbox' => (bool) $i->sandbox, 'demo' => (bool) ($i->demo ?? false), 'readonly' => (bool) ($i->readonly ?? false),
            'system_ids' => (int) $i->system_id > 0 ? [(int) $i->system_id] : [], 'tool_ids' => array_values(array_unique($tools)),
            'todo' => json_decode((string) ($i->todo_json ?? '[]'), true) ?: []] + $this->upgradeInfo($i);
    }

    /**
     * MKI：企业端「我的应用」要回显已有绑定、最近升级时间与可回滚截止（MF1 §4）。
     * bindings 与安装入参同形（"role:x" => [{id,name}]、"dept:dN" => [部门 id]），前端直接回填向导；
     * rollback_until 取最近一份未用、未过期的升级前快照（与 UpgradeRollbackHandler 的判定一致），没有 = 不能回滚。
     */
    private function upgradeInfo(object $i): array
    {
        $roles = json_decode((string) ($i->bindings_json ?? ''), true);
        $depts = json_decode((string) ($i->dept_bindings_json ?? ''), true);
        $last = DB::table('ins_snapshots')->where('installation_id', $i->id)->where('purpose', 'pre_upgrade')->orderByDesc('id')->first(['created_at', 'expires_at', 'used_at']);
        $open = $last !== null && $last->used_at === null && $last->expires_at !== null && now()->lt($last->expires_at);

        return ['bindings' => (is_array($roles) ? $roles : []) + (is_array($depts) ? $depts : []),
            'upgraded_at' => $last?->created_at !== null ? (string) $last->created_at : null,
            'rollback_until' => $open ? (string) $last->expires_at : null];
    }
}
