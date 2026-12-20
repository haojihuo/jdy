<?php

namespace App\Support\Jdy2;

use App\Models\Tenant\AdminPermGroup;
use App\Models\Tenant\AdminPermGroupMember;
use App\Models\Tenant\FormPublishScopeMember;
use App\Models\Tenant\IamUser;
use App\Models\Tenant\MemberMenuGrant;
use App\Models\Tenant\SysAppAccessMember;
use App\Models\Tenant\SystemApp;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

/**
 * jdy2 overlay 新增文件（XC 管理员权限）：成员被移除、角色变了以后，旧授权不再留着。
 *
 * 上游移除成员只软删 iam_user，重新加入时复用同一行、同一个编号，于是以前的权限组、系统成员、发布范围、员工菜单全部自动复活；
 * 降级后权限组成员也留着，再升回管理员就直接拿回原来的权限。
 *
 * 挂在 IamUser 的模型事件上（和上游的写入在同一个事务里），所以单个移除、重新添加、批量导入、委托影子成员都管得到：
 *  - deleted    收回四类授权；
 *  - restoring  重新加入前再清一遍（补上这个修复上线之前移除的人）；
 *  - updated    角色变了：收回权限组和员工菜单。系统成员和发布范围**不动**——员工本来就要靠它们用系统，收掉等于停了他的日常工作。
 *
 * 收回了什么记在 take() 里，由 Jdy2OrgGuard 放进响应（revoked_grants），网关记进企业操作日志，管理员看得到。
 */
final class StaleGrants
{
    /** @var list<array<string, mixed>> */
    private static array $log = [];

    public static function register(): void
    {
        IamUser::deleted(static fn (IamUser $iam) => self::clear($iam, 'removed', true));
        IamUser::restoring(static fn (IamUser $iam) => self::clear($iam, 'rejoined', true));
        IamUser::updated(static function (IamUser $iam): void {
            if ($iam->wasChanged('permission_level')) {
                self::clear($iam, 'level_changed', false);
            }
        });
    }

    /** @return list<array<string, mixed>> 取走并清空 */
    public static function take(): array
    {
        [$out, self::$log] = [self::$log, []];

        return $out;
    }

    private static function clear(IamUser $iam, string $reason, bool $all): void
    {
        $companyId = (int) $iam->company_id;
        $iamId = (int) $iam->getKey();
        if ($companyId <= 0 || $iamId <= 0) {
            return;
        }
        $groupIds = self::drop(AdminPermGroupMember::class, $companyId, $iamId, 'group_id');
        $menus = self::drop(MemberMenuGrant::class, $companyId, $iamId, 'route_key');
        $systemIds = $all ? self::drop(SysAppAccessMember::class, $companyId, $iamId, 'system_app_id') : [];
        $publishIds = $all ? self::drop(FormPublishScopeMember::class, $companyId, $iamId, 'publish_id') : [];
        if ($groupIds === [] && $menus === [] && $systemIds === [] && $publishIds === []) {
            return;
        }
        self::$log[] = [
            'iam_user_id' => $iamId,
            'user_id' => (int) $iam->user_id,
            'display_name' => (string) $iam->display_name,
            'reason' => $reason,
            'perm_groups' => $groupIds === [] ? [] : AdminPermGroup::query()->whereIn('id', $groupIds)->pluck('name')->map('strval')->all(),
            'systems' => $systemIds === [] ? [] : SystemApp::query()->whereIn('id', $systemIds)->pluck('name')->map('strval')->all(),
            'publish_scopes' => count($publishIds),
            'menus' => count($menus),
        ];
    }

    /**
     * @param  class-string<Model>  $model
     * @return list<int|string>
     */
    private static function drop(string $model, int $companyId, int $iamId, string $column): array
    {
        /** @var Model $instance */
        $instance = new $model();
        // 老租户库可能还没有后来加的表；没有表就没有授权
        if (! Schema::connection($instance->getConnectionName())->hasTable($instance->getTable())) {
            return [];
        }
        $query = $model::query()->where('company_id', $companyId)->where('iam_user_id', $iamId);
        $found = (clone $query)->pluck($column)->unique()->values()->all();
        if ($found !== []) {
            $query->delete();
        }

        return $found;
    }
}
