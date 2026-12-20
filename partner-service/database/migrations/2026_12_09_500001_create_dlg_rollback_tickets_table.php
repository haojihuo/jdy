<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * X2（复核 R1 P1-5 的 forms 回滚部分）：数据维护回滚的一次性票据。
 *
 * 为什么：forms-service 的 restore / revert / soft-delete 只认 PARTNER_INTERNAL_TOKEN，而这把口令网关、users、billing 也有，
 * 原来 company_id、实例、回退值全取自请求体——拿到口令就能改写任意企业的表单数据。现在 partner-service 在企业发起回滚时，
 * 按变更账本算好「对哪家企业、哪张表单、哪条实例、做什么、回到什么值」存成票据，只把随机票据发给 forms；
 * forms 回来兑换（一次性、2 分钟有效），一切参数以票据为准。票据只在企业登录态发起的回滚流程里生成，内部口令换不出票据。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dlg_rollback_tickets', function (Blueprint $t) {
            $t->id();
            $t->char('ticket_hash', 64)->unique();       // 只存 sha256，票据原文只在 partner → forms 的那一次请求里
            $t->unsignedBigInteger('delegation_id')->index();
            $t->unsignedBigInteger('company_id');
            $t->string('action', 16);                    // restore / revert / soft-delete
            $t->json('payload_json');                    // 交给 forms 的全部参数（company_id、system_id、definition_id、实例、回退值…）
            $t->timestamp('expires_at');
            $t->timestamp('used_at')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dlg_rollback_tickets');
    }
};
