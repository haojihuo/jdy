<?php

namespace App\Hs;

use Illuminate\Database\Eloquent\Builder;

/**
 * 业务代码的入口门面（ai-locked）：
 *   Hs::user()                      当前身份
 *   Hs::can('hazard.review')        有没有权限点
 *   Hs::authorize('hazard.review')  没有就 403
 *   Hs::scope('hazard.view')        self / dept / all
 *   Hs::scopeQuery($q, 'hazard.view')  给查询套数据范围
 *   Hs::platform()                  平台 SDK
 *   Hs::audit('hazard.create', 'hazard:12', ['title' => ...])
 *   Hs::nextNo('HZ')                单据号
 */
final class Hs
{
    public static function user(): Identity
    {
        $id = app()->bound(Identity::class) ? app(Identity::class) : null;
        if (! $id instanceof Identity) {
            throw new HsException('HS_UNAUTHENTICATED', '没有身份', 401);
        }

        return $id;
    }

    public static function userOrNull(): ?Identity
    {
        return app()->bound(Identity::class) ? app(Identity::class) : null;
    }

    public static function can(string $permission): bool
    {
        return app(Gate::class)->allows(self::user(), $permission);
    }

    public static function authorize(string $permission): void
    {
        app(Gate::class)->authorize(self::user(), $permission);
    }

    public static function scope(string $permission): ?string
    {
        return app(Gate::class)->scope(self::user(), $permission);
    }

    /** @return array<string, string> */
    public static function permissions(): array
    {
        return app(Gate::class)->permissionsOf(self::user());
    }

    /**
     * 按权限点的数据范围过滤查询：self → 只看自己建的；dept → 自己部门的或自己建的；all → 不过滤。
     * 列名默认 created_by / dept_id，模型可定义静态 $scopeUserColumn / $scopeDeptColumn 覆盖。
     */
    public static function scopeQuery(Builder $query, string $permission): Builder
    {
        $id = self::user();
        $scope = self::scope($permission);
        if ($scope === null) {
            app(Gate::class)->authorize($id, $permission);
        }
        if ($scope === Gate::SCOPE_ALL) {
            return $query;
        }
        $model = $query->getModel();
        $userCol = $model::$scopeUserColumn ?? config('hs.data_scope.user_column');
        $deptCol = $model::$scopeDeptColumn ?? config('hs.data_scope.dept_column');
        $table = $model->getTable();

        if ($scope === Gate::SCOPE_DEPT && $id->deptIds !== []) {
            return $query->where(function (Builder $q) use ($table, $userCol, $deptCol, $id) {
                $q->where("{$table}.{$userCol}", $id->userId)
                    ->orWhereIn("{$table}.{$deptCol}", $id->deptIds);
            });
        }

        return $query->where("{$table}.{$userCol}", $id->userId);
    }

    /** 判断一条记录在该权限点下是否可见（与 scopeQuery 同口径） */
    public static function canAccess(object $row, string $permission): bool
    {
        $id = self::user();
        $scope = self::scope($permission);
        if ($scope === null) {
            return false;
        }
        if ($scope === Gate::SCOPE_ALL) {
            return true;
        }
        $userCol = $row::$scopeUserColumn ?? config('hs.data_scope.user_column');
        $deptCol = $row::$scopeDeptColumn ?? config('hs.data_scope.dept_column');
        if ((int) ($row->{$userCol} ?? 0) === $id->userId) {
            return true;
        }

        return $scope === Gate::SCOPE_DEPT && $id->inDept((int) ($row->{$deptCol} ?? 0));
    }

    public static function platform(): PlatformClient
    {
        return app(PlatformClient::class);
    }

    /** @param array<string, mixed> $detail */
    public static function audit(string $action, ?string $resource = null, array $detail = [], string $result = 'ok'): void
    {
        app(Audit::class)->record($action, $resource, $detail, $result);
    }

    public static function nextNo(string $prefix, ?string $date = null): string
    {
        return app(DocNumber::class)->next($prefix, $date);
    }

    public static function manifest(): Manifest
    {
        return app(Manifest::class);
    }
}
