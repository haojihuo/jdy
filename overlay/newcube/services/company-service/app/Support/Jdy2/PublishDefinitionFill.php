<?php

namespace App\Support\Jdy2;

use App\Models\Tenant\FormPublish;
use App\Models\Tenant\SystemColumn;
use App\Services\Tenant\AppObjectNames;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * jdy2 overlay 新增文件（FD8 修复 E03 P1-2）：表单 / 流程表单栏目的发布记录补上 definition_id。
 *
 * 上游 FormPublishService::save() 只认请求体里的 definition_id，缺省写 NULL；而 PC 端「发布表单」弹窗只发
 * {form_key, scopes}，所以手工搭建的表单发布后 form_publish.definition_id 都是 NULL（AI 生成 / 导入的系统才有值）。
 * 下游按它找「已发布的那一版」：docgen CompanyClient::publishedDefinitionId 要求 > 0（否则 422 DOCGEN_NOT_PUBLISHED，
 * 生成规则、自动化被挡住）。
 *
 * 补的值 = 该栏目当前最新一版表单定义（id 最大的一行，和数据管理页运行时用的那一版一致）。
 * 只补 NULL / 0 的；看板、聚合页、自定义页面不补（它们的发布本来就带自己的定义号）。没有任何定义的栏目保持 NULL。
 * 调用前租户库连接要已经切到这家企业（TenantConnectionManager::configureMysql）。
 */
final class PublishDefinitionFill
{
    public function __construct(private readonly AppObjectNames $names) {}

    /** 栏目最新一版表单定义号；不是表单类栏目或还没有定义返回 null */
    public function latestFormDefinitionId(int $systemAppId, int $columnId): ?int
    {
        $conn = TenantConnectionManager::MYSQL_CONNECTION;
        $column = new SystemColumn;
        if ($this->names->appDbEnabled()) {
            $column->setTable($this->names->columns($systemAppId));
        }
        if (! Schema::connection($conn)->hasTable($column->getTable())) {
            return null;
        }
        $type = (string) $column->newQuery()->whereKey($columnId)->where('system_app_id', $systemAppId)->value('node_type');
        if (! in_array($type, [SystemColumn::TYPE_FORM, SystemColumn::TYPE_FLOW_FORM], true)) {
            return null;
        }
        $table = $this->names->formDefinitions($systemAppId);
        if (! Schema::connection($conn)->hasTable($table)) {
            return null;
        }
        $id = (int) DB::connection($conn)->table($table)
            ->where('system_id', $systemAppId)->where('column_id', $columnId)->max('id');

        return $id > 0 ? $id : null;
    }

    /**
     * 这家企业这个栏目的发布记录 definition_id 为空时补上。返回补上的定义号；没补返回 null。幂等。
     */
    public function fill(int $companyId, int $systemAppId, int $columnId): ?int
    {
        $row = FormPublish::query()->where('company_id', $companyId)
            ->where('system_app_id', $systemAppId)->where('column_id', $columnId)->first();
        if ($row === null || (int) ($row->definition_id ?? 0) > 0) {
            return null;
        }
        $defId = $this->latestFormDefinitionId($systemAppId, $columnId);
        if ($defId === null) {
            return null;
        }
        // 条件更新：并发时别覆盖别人刚写上的值
        $n = FormPublish::query()->whereKey($row->id)
            ->where(fn ($q) => $q->whereNull('definition_id')->orWhere('definition_id', 0))
            ->update(['definition_id' => $defId]);

        return $n > 0 ? $defId : null;
    }
}
