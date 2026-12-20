<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * jdy2 overlay 新增文件（合作伙伴 F 包）：委托身份的三张表（users-service 主库）。
 *
 *  - jdy2_delegate_grants：谁（平台账号）可以以哪张委托单进哪家企业（沙箱 / 生产）。
 *    不写 user_companies —— 所以目标企业不会出现在伙伴员工的登录页企业列表里，也不能用普通登录进入。
 *    委托 token 每次鉴权都按 (user_id, delegation_id, company_id) 查这张表（DelegateTokenPolicy），
 *    partner-service 宕机也挡得住到期和收回。
 *  - jdy2_delegate_enter_codes：一次性换取码（只存 sha256）。partner-service 预登记，伙伴本人带自己的 Bearer 来换 token，
 *    这样 token 明文只出现在伙伴浏览器里，partner-service 从头到尾拿不到。
 *  - jdy2_sandbox_company_marks：沙箱企业标记（G 包建沙箱时调内部口写入）。被标记的企业不允许建普通成员关系。
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('jdy2_delegate_grants')) {
            Schema::create('jdy2_delegate_grants', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('user_id');
                $table->unsignedBigInteger('company_id');
                $table->unsignedBigInteger('delegation_id');
                $table->string('delegation_no', 64)->default('');
                $table->string('target_kind', 16); // sandbox | production
                $table->string('role', 32)->default('');
                $table->string('status', 16)->default('active'); // active | suspended | revoked
                $table->unsignedBigInteger('partner_subject_id')->default(0);
                $table->string('partner_name', 128)->default('');
                $table->unsignedInteger('scope_version')->default(0);
                $table->timestamp('not_before')->nullable();
                $table->timestamp('expires_at')->nullable();
                $table->timestamp('revoked_at')->nullable();
                $table->string('revoke_reason', 64)->nullable();
                $table->timestamps();
                $table->unique(['user_id', 'delegation_id', 'target_kind'], 'jdy2_dlg_grants_unique');
                $table->index(['delegation_id', 'target_kind'], 'jdy2_dlg_grants_delegation');
                $table->index(['company_id', 'target_kind'], 'jdy2_dlg_grants_company');
            });
        }

        if (! Schema::hasTable('jdy2_delegate_enter_codes')) {
            Schema::create('jdy2_delegate_enter_codes', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->char('code_hash', 64)->unique('jdy2_dlg_codes_hash');
                $table->unsignedBigInteger('delegation_id');
                $table->unsignedBigInteger('user_id');
                $table->string('target_kind', 16);
                $table->timestamp('expires_at');
                $table->timestamp('used_at')->nullable();
                $table->unsignedBigInteger('token_id')->nullable();
                $table->timestamps();
                $table->index(['user_id', 'expires_at'], 'jdy2_dlg_codes_user');
            });
        }

        if (! Schema::hasTable('jdy2_sandbox_company_marks')) {
            Schema::create('jdy2_sandbox_company_marks', function (Blueprint $table) {
                $table->unsignedBigInteger('company_id')->primary();
                $table->unsignedBigInteger('delegation_id')->default(0);
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('jdy2_sandbox_company_marks');
        Schema::dropIfExists('jdy2_delegate_enter_codes');
        Schema::dropIfExists('jdy2_delegate_grants');
    }
};
