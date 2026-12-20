<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * FD7 联调（Q3.md §5.3）：授权的被授权方类型。
 *   partner         服务商代建（原有，默认）：partner_subject_id / partner_company_id 是服务商
 *   platform_staff  平台员工代客调整（S5）：partner_subject_id = 0、partner_company_id = 0（服务商通道永远对不上），
 *                   只能从平台端入口（平台身份 + ops 权限点 + 2FA）使用
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('site_delegate_grants', 'grantee_type')) {
            Schema::table('site_delegate_grants', function (Blueprint $t): void {
                $t->string('grantee_type', 16)->default('partner')->after('grant_no');
                $t->index(['company_id', 'grantee_type', 'status'], 'sdg_company_grantee_status');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('site_delegate_grants', 'grantee_type')) {
            Schema::table('site_delegate_grants', function (Blueprint $t): void {
                $t->dropIndex('sdg_company_grantee_status');
                $t->dropColumn('grantee_type');
            });
        }
    }
};
