<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * R18 / S13-2：两人审核按「人」判断。员工档记下核对过的证件摘要（HMAC，不存原号），
 * 由另一位平台超管提交、再一位超管复核后写入（ops_role_changes kind = staff.identity），或运维在服务器上用 ops:staff-identity 引导前两位。
 * 只加列，旧代码不受影响。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ops_staff', function (Blueprint $t) {
            $t->char('identity_digest', 64)->nullable()->index();
            $t->string('identity_hint', 40)->nullable();          // 例：身份证 ****1234
            $t->unsignedBigInteger('identity_set_by')->nullable(); // 提交登记的员工 id（命令行引导 = null）
            $t->unsignedBigInteger('identity_approved_by')->nullable();
            $t->unsignedBigInteger('identity_change_id')->nullable();
            $t->string('identity_via', 16)->nullable();           // review | cli
            $t->timestamp('identity_set_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('ops_staff', function (Blueprint $t) {
            $t->dropIndex(['identity_digest']);
            $t->dropColumn(['identity_digest', 'identity_hint', 'identity_set_by', 'identity_approved_by', 'identity_change_id', 'identity_via', 'identity_set_at']);
        });
    }
};
