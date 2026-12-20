<?php

namespace App\Support\Jdy2\Delegation;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * jdy2 overlay 新增文件（合作伙伴 F 包）：委托影子成员不占成员名额。
 *
 * 名额有两处计数，都是「iam_user where permission_level = ? … lockForUpdate()」：
 *   上游 CompanyRoleQuotaService::countRoleSeats、套餐钱包 C 包 SeatQuota::activeSeats。
 * 两个文件都不归本包管，所以不改它们，而是给 IamUser 挂一个全局作用域：**只有**同时满足
 * 「带行锁」+「按 permission_level 过滤」的查询（全服务只有这两处是这个形状，已 grep 核对）才把影子行排除掉。
 * 其他所有查询（权限解析、成员列表、按 user_id 找人）一律不受影响 —— 否则影子成员会在下游「查无此人」。
 * 如果以后上游名额计数改了写法（不再加锁），影子成员会被算进名额：偏严，不会越权。
 */
final class ShadowSeatScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $query = $builder->getQuery();
        if ($query->lock === null || $query->lock === false) {
            return;
        }
        $byLevel = false;
        foreach ((array) $query->wheres as $where) {
            $column = is_array($where) ? (string) ($where['column'] ?? '') : '';
            if ($column === 'permission_level' || str_ends_with($column, '.permission_level')) {
                $byLevel = true;
                break;
            }
        }
        if (! $byLevel) {
            return;
        }
        $builder->where(static function ($q): void {
            $q->whereNull('remark')->orWhere('remark', 'not like', 'jdy2-delegate:%');
        });
    }
}
