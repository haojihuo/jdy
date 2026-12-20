<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 公众号自动登录的「本人确认」记录（XG，S02-1）。只有本人在那个微信里输过自己的密码才会有一行；
 * 企业库里的绑定记录（weixin_member_bind）管理员能写，只用来收通知，不能单独拿来登录。
 * 存 openid 和密码的指纹，不存原文。重复执行安全。
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('jdy2_oa_login_confirms')) {
            return;
        }
        Schema::create('jdy2_oa_login_confirms', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('user_id');
            $table->char('openid_hash', 64);
            $table->char('password_proof', 64);
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'user_id'], 'uk_jdy2_oa_confirm');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('jdy2_oa_login_confirms');
    }
};
