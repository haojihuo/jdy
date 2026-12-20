<?php

namespace App\Jdy2;

use App\Services\Tenant\AppObjectNames;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Support\Facades\DB;

/**
 * jdy2 overlay 新增文件（审计 Z-018）：按 definition_id 查出这张表单定义真正属于哪个应用、哪个栏目。
 *
 * 为什么要有：表单实例接口按 definition_id 读写数据，而数据权限是按「请求里带的 column_id」算的，
 * 两者从来没有比对过——传「自己有权的栏目 A」加「栏目 B 的 definition_id」，就能用 A 的权限读写 B 的数据。
 * 网关和本服务都要用同一个答案来核对，所以单独放一个类。
 *
 * 查法和 FormInstanceService::resolveDefinitionColumnScope 一样（同一张定义表、按主键），只是不抛异常。
 */
class DefinitionScopeResolver
{
    public function __construct(
        private readonly TenantConnectionManager $connections,
        private readonly AppObjectNames $appObjectNames,
    ) {}

    /**
     * @param  int  $headerSystemId  请求头 X-System-Id（应用隔离模式下用它定位定义表；关闭时不用）
     * @return array{system_id: int, column_id: int}|null  查不到、租户库不可用都返回 null，由调用方决定怎么办
     */
    public function resolve(int $companyId, int $headerSystemId, int $definitionId): ?array
    {
        if ($companyId <= 0 || $definitionId <= 0 || ! config('tenant.enabled')) {
            return null;
        }

        $conn = TenantConnectionManager::MYSQL_CONNECTION;
        try {
            $this->connections->configureMysql($companyId);
            $def = DB::connection($conn)
                ->table($this->appObjectNames->formDefinitions($headerSystemId))
                ->where('id', $definitionId)
                ->first(['id', 'system_id', 'column_id']);
        } catch (\Throwable) {
            return null;
        } finally {
            DB::purge($conn);
        }

        if ($def === null) {
            return null;
        }
        $systemId = (int) ($def->system_id ?? 0);
        $columnId = (int) ($def->column_id ?? 0);

        return $systemId > 0 && $columnId > 0 ? ['system_id' => $systemId, 'column_id' => $columnId] : null;
    }
}
