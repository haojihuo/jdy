<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * jdy2 overlay 新增迁移（G5，缺口第 7 项）：表单分享链接。放在网关库（链接打开时还不知道是哪家企业，要按 token 全局查）。
 *
 *   jdy2_form_shares             一条链接：token（32 字节随机，base64url 43 位）、企业、应用、栏目、创建人、有效期、启用、份数上限、已收份数
 *   jdy2_form_share_submissions  每次匿名提交一行：哪条链接、记录号、来源 IP 的哈希（加盐），用于按 IP + 链接限流和追溯「来自分享链接」
 *
 * 回滚：php artisan migrate:rollback --path=database/migrations/2026_12_19_500001_create_jdy2_form_shares_tables.php（删两张表，链接全部失效）。
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('jdy2_form_shares')) {
            Schema::create('jdy2_form_shares', function (Blueprint $t): void {
                $t->id();
                $t->string('token', 64)->unique();
                $t->unsignedBigInteger('company_id');
                $t->unsignedBigInteger('system_id');
                $t->unsignedBigInteger('column_id');
                $t->string('form_title', 200)->default('');
                $t->unsignedBigInteger('created_by');
                $t->timestamp('expires_at')->nullable();
                $t->boolean('enabled')->default(true);
                $t->unsignedInteger('max_submissions')->nullable();
                $t->unsignedInteger('submit_count')->default(0);
                $t->timestamp('disabled_at')->nullable();
                $t->unsignedBigInteger('disabled_by')->nullable();
                $t->timestamps();
                $t->index(['company_id', 'system_id', 'column_id'], 'idx_jdy2_fs_form');
            });
        }
        if (! Schema::hasTable('jdy2_form_share_submissions')) {
            Schema::create('jdy2_form_share_submissions', function (Blueprint $t): void {
                $t->id();
                $t->unsignedBigInteger('share_id');
                $t->unsignedBigInteger('company_id');
                $t->unsignedBigInteger('system_id');
                $t->unsignedBigInteger('column_id');
                $t->string('mongo_instance_id', 24)->nullable();
                $t->char('ip_hash', 64);
                $t->timestamp('created_at')->nullable();
                $t->index(['share_id', 'created_at'], 'idx_jdy2_fss_share');
                $t->index(['ip_hash', 'created_at'], 'idx_jdy2_fss_ip');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('jdy2_form_share_submissions');
        Schema::dropIfExists('jdy2_form_shares');
    }
};
