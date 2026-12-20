<?php

use App\Rbac\BuiltinRoles;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * R18 / RT1 补测：「平台管理员（过渡）」角色收回动钱的权限点（调账、充值授信、对公转账确认、退款、结算付款、佣金审批、赠送额度、市场双审）。
 * 只删不加；下线回退不加回（要加回请走角色变更双审）。执行前请按 product/fix-handoff/XF-付款和路径.md 的步骤确认财务角色已经有人。
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('ops_roles') && Schema::hasTable('ops_role_permissions')) {
            BuiltinRoles::revokeMoneyFromPlatformAdmin();
        }
    }

    public function down(): void {}
};
