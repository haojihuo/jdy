<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * P0：短信验证码（注册、找回密码等场景）。
     */
    public function up(): void
    {
        Schema::create('sms_verification_codes', function (Blueprint $table) {
            $table->id();
            $table->string('mobile', 20)->comment('接收验证码的手机号');
            $table->string('scene', 32)->comment('业务场景：register=注册 reset_password=找回密码');
            $table->string('code_hash')->comment('验证码哈希（bcrypt）');
            $table->timestamp('expires_at')->comment('过期时间');
            $table->timestamp('used_at')->nullable()->comment('核销时间；非空表示已使用');
            $table->timestamp('created_at')->useCurrent()->comment('创建时间');

            $table->index(['mobile', 'scene', 'expires_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sms_verification_codes');
    }
};
