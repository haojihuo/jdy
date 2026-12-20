<?php

namespace App\Modules\Core\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 跨租户只读查询（账号 jdy2_partner_ro，契约 §1）：企业名、认证信息、企业成员（超管）。
 * 只读库没配置（PARTNER_RO_DB_PASSWORD 为空）或查不到时一律返回 null / []，调用方按「不知道」降级，不报错。
 * 测试里可以直接 app()->instance(CompanyDirectory::class, $fake) 替换。
 */
class CompanyDirectory
{
    public function enabled(): bool
    {
        return (bool) config('partner.ro_enabled');
    }

    /** @return array{id:int, name:string, status:?string, credit_code:?string, enterprise_type:?string, certified:bool}|null */
    public function company(int $companyId): ?array
    {
        if (! $this->enabled() || $companyId <= 0) {
            return null;
        }

        return Cache::remember('pt:company:'.$companyId, 300, function () use ($companyId) {
            try {
                $c = DB::connection('central_ro')->table('companies')->where('id', $companyId)->first();
                if ($c === null) {
                    return null;
                }
                $cert = DB::connection('central_ro')->table('company_cert_profiles')->where('company_id', $companyId)->first();

                return [
                    'id' => (int) $c->id,
                    'name' => (string) $c->name,
                    'status' => isset($c->status) ? (string) $c->status : null,
                    'credit_code' => $cert && $cert->credit_code ? (string) $cert->credit_code : null,
                    'enterprise_type' => $cert && $cert->enterprise_type ? (string) $cert->enterprise_type : null,
                    'certified' => $cert !== null && ! empty($cert->certified_at),
                ];
            } catch (Throwable $e) {
                Log::warning('partner.ro_query_failed', ['what' => 'company', 'error' => $e->getMessage()]);

                return null;
            }
        });
    }

    /** @return list<int> 在职的企业超管 */
    public function superAdmins(int $companyId): array
    {
        return $this->membersByLevel($companyId, 'super_admin');
    }

    /** 在职的企业管理员（含超管）和姓名；查不到返回 null（上线准备选审核人用，不缓存：刚换的人要马上看到） @return list<array{user_id: int, name: string, super: bool}>|null */
    public function admins(int $companyId): ?array
    {
        $rows = $this->enabled() && $companyId > 0 ? $this->tenant($companyId, fn ($db) => $db->table('iam_user')->where('company_id', $companyId)->whereIn('permission_level', ['super_admin', 'admin'])
            ->whereNull('deleted_at')->where('employment_status', 1)->orderBy('user_id')->get(['user_id', 'display_name', 'permission_level'])
            ->map(fn ($u) => ['user_id' => (int) $u->user_id, 'name' => (string) ($u->display_name ?: '用户 '.$u->user_id), 'super' => $u->permission_level === 'super_admin'])->all()) : null;

        return is_array($rows) ? array_values($rows) : null;
    }

    public function isSuperAdmin(int $companyId, int $userId): ?bool
    {
        if (! $this->enabled()) {
            return null;
        }

        return in_array($userId, $this->superAdmins($companyId), true);
    }

    /** 用户是不是这家企业的在职成员；不知道时返回 null */
    public function isMember(int $companyId, int $userId): ?bool
    {
        if (! $this->enabled()) {
            return null;
        }
        $row = $this->tenant($companyId, fn ($db) => $db->table('iam_user')->where('company_id', $companyId)->where('user_id', $userId)
            ->whereNull('deleted_at')->where('employment_status', 1)->exists());

        return $row === null ? null : (bool) $row;
    }

    /** @return list<int> */
    private function membersByLevel(int $companyId, string $level): array
    {
        if (! $this->enabled() || $companyId <= 0) {
            return [];
        }

        return Cache::remember('pt:members:'.$companyId.':'.$level, 120, function () use ($companyId, $level) {
            $ids = $this->tenant($companyId, fn ($db) => $db->table('iam_user')->where('company_id', $companyId)->where('permission_level', $level)
                ->whereNull('deleted_at')->where('employment_status', 1)->pluck('user_id')->map(fn ($v) => (int) $v)->all());

            return is_array($ids) ? array_values($ids) : [];
        });
    }

    /** 在企业租户库上跑一个只读查询（连接按库名动态建，复用 central_ro 的账号） */
    private function tenant(int $companyId, callable $fn): mixed
    {
        $name = 'pt_tenant_ro';
        $database = config('partner.tenant_db_prefix').$companyId;
        try {
            if (config("database.connections.$name.database") !== $database) {
                Config::set("database.connections.$name", array_merge((array) config('database.connections.central_ro'), ['database' => $database]));
                DB::purge($name);
            }

            return $fn(DB::connection($name));
        } catch (Throwable $e) {
            Log::warning('partner.ro_query_failed', ['what' => 'tenant', 'company_id' => $companyId, 'error' => $e->getMessage()]);

            return null;
        }
    }
}
