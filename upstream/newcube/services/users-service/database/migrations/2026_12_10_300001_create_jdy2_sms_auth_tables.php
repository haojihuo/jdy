<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * jdy2 overlay 新增迁移（SL 包）：短信验证码登录 / 找回密码用的两张表。
 *
 * 不复用上游 sms_verification_codes：这边要给「未注册的号码」也落一条不可能验过的占位记录（ghost），
 * 让冷却、每日上限、错误次数的表现和已注册号码完全一样（不泄露是否注册）；上游表没有这个概念。
 * 验证码只存 HMAC（密钥 = APP_KEY），不存明文。
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('jdy2_sms_auth_codes')) {
            Schema::create('jdy2_sms_auth_codes', function (Blueprint $table): void {
                $table->id();
                $table->string('mobile', 20);
                $table->string('scene', 32);
                $table->string('code_hash', 64);
                $table->boolean('ghost')->default(false)->comment('1=号码未注册，占位记录，永远验不过，也没有真正发短信');
                $table->unsignedBigInteger('user_id')->nullable();
                $table->unsignedTinyInteger('failed_attempts')->default(0);
                $table->string('client_ip', 64)->nullable();
                $table->timestamp('expires_at');
                $table->timestamp('used_at')->nullable();
                $table->timestamp('created_at')->nullable();
                $table->index(['mobile', 'created_at']);
                $table->index(['mobile', 'scene', 'id']);
                $table->index(['client_ip', 'created_at']);
                $table->index('created_at');
            });
        }

        if (! Schema::hasTable('jdy2_sms_auth_logs')) {
            Schema::create('jdy2_sms_auth_logs', function (Blueprint $table): void {
                $table->id();
                $table->string('event', 32)->comment('send / deliver / verify / login / reset');
                $table->string('scene', 32)->nullable();
                $table->string('result', 48);
                $table->string('mobile_masked', 20)->nullable();
                $table->string('mobile_hash', 64)->nullable()->comment('HMAC(APP_KEY, 手机号)，便于按号码查而不存明文');
                $table->unsignedBigInteger('user_id')->nullable();
                $table->unsignedBigInteger('company_id')->nullable();
                $table->string('client', 16)->nullable();
                $table->string('client_ip', 64)->nullable();
                $table->string('user_agent', 255)->nullable();
                $table->string('detail', 255)->nullable();
                $table->timestamp('created_at')->nullable();
                $table->index('created_at');
                $table->index(['mobile_hash', 'created_at']);
                $table->index(['user_id', 'created_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('jdy2_sms_auth_logs');
        Schema::dropIfExists('jdy2_sms_auth_codes');
    }
};
