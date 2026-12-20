<?php

namespace App\Domain\SystemApps;

use App\Domain\SystemColumns\SystemColumnService;
use App\Models\Tenant\SysAppAccessMember;
use App\Models\Tenant\SystemApp;
use App\Services\Tenant\ProvisionAppDatabaseService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

class SystemAppService
{
    public function __construct(
        private readonly ProvisionAppDatabaseService $provisionAppDatabaseService,
        private readonly CompanyCubeSystemQuotaService $cubeSystemQuotas,
        private readonly SystemColumnService $systemColumns,
    ) {}

    /**
     * @return Collection<int, SystemApp>
     */
    public function list(?string $keyword = null): Collection
    {
        $q = SystemApp::query()->orderByDesc('id');

        if (is_string($keyword) && $keyword !== '') {
            // 仅按名称检索：code 形如 app_{id}，在 ci 排序规则下 LIKE '%A%' 会匹配 app 中的 a，导致单字母关键词返回全表。
            $kw = '%'.addcslashes($keyword, '%_\\').'%';
            $q->where('name', 'like', $kw);
        }

        return $q->get();
    }

    /**
     * @param  array{name: string, icon?: string|null}  $data
     *
     * @throws CubeSystemQuotaExceededException
     * @throws \RuntimeException when plan / rules catalog cannot be resolved
     */
    public function create(array $data, int $createdByUserId, int $companyId): SystemApp
    {
        $connection = SystemApp::query()->getModel()->getConnectionName();

        /** @var SystemApp $app */
        $app = DB::connection($connection)->transaction(function () use ($data, $createdByUserId, $companyId): SystemApp {
            $this->cubeSystemQuotas->assertCanCreateSystemApp($companyId);

            /** @var SystemApp $created */
            $created = SystemApp::query()->create([
                'name' => $data['name'],
                'icon' => $data['icon'] ?? null,
                'code' => null,
                'created_by_user_id' => $createdByUserId,
            ]);

            if ($created->code === null || $created->code === '') {
                $created->forceFill(['code' => 'app_'.$created->id])->save();
            }

            return $created;
        });

        // DDL must stay outside the create transaction (MySQL DDL implicit commit).
        $this->provisionAppDatabaseService->provision((int) $app->id);

        return $app->fresh() ?? $app;
    }

    /**
     * 仅允许修改名称与图标；**code**、**created_by_user_id** 不变。
     *
     * @param  array{name: string, icon?: string|null}  $data
     */
    public function update(int $id, array $data): ?SystemApp
    {
        /** @var SystemApp|null $app */
        $app = SystemApp::query()->find($id);
        if ($app === null) {
            return null;
        }

        $app->name = $data['name'];
        if (array_key_exists('icon', $data)) {
            $app->icon = $data['icon'];
        }
        $app->save();

        return $app->fresh();
    }

    public function find(int $id): ?SystemApp
    {
        /** @var SystemApp|null */
        return SystemApp::query()->find($id);
    }

    /**
     * 删除系统应用：任一栏目下有表单业务数据则拒绝；否则物理删除空栏目树并硬删系统。
     *
     * @throws SystemAppDeletionBlockedException
     */
    public function delete(int $id): bool
    {
        return $this->deleteWithFormColumnIds($id) !== null;
    }

    /**
     * 删除成功返回原表单栏目 ID；不存在返回 null。
     *
     * @return list<int>|null
     */
    public function deleteWithFormColumnIds(int $id): ?array
    {
        /** @var SystemApp|null $app */
        $app = SystemApp::query()->find($id);
        if ($app === null) {
            return null;
        }

        if ($this->systemColumns->hasAnyFormInstanceData($id)) {
            throw new SystemAppDeletionBlockedException('存在栏目数据，暂时不能删除');
        }

        $connection = SystemApp::query()->getModel()->getConnectionName();

        return DB::connection($connection)->transaction(function () use ($id): array {
            $formColumnIds = $this->systemColumns->formColumnIdsForApp($id);
            $this->systemColumns->forceDeleteAllForApp($id);
            SysAppAccessMember::query()->where('system_app_id', $id)->delete();
            SystemApp::query()->whereKey($id)->delete();

            return $formColumnIds;
        });
    }
}
