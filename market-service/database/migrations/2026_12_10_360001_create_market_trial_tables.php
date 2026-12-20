<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * MS2 · Trial（总控补充：演示环境与试装）：在 partner Sandbox 建的沙箱企业里装一份只读演示，72 小时后自动销毁。
 * 迁移号沿用 MS2 的 2026_12_10_3*（36 段）；表前缀 mkd_（demo）。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mkd_trials', function (Blueprint $t) {
            $t->id();
            $t->string('trial_no', 32)->unique();
            $t->unsignedBigInteger('company_id')->index();         // 发起试装的企业
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('product_id')->index();
            $t->unsignedBigInteger('version_id');
            $t->string('package_sha256', 64);
            $t->string('status', 16)->index();                     // REQUESTED / INSTALLING / READY / FAILED / DESTROYING / DESTROYED
            $t->unsignedBigInteger('sandbox_company_id')->nullable();
            $t->unsignedBigInteger('license_id')->nullable()->index();
            $t->string('task_id', 64)->nullable();
            $t->string('installation_id', 64)->nullable();
            $t->timestamp('expires_at')->index();
            $t->timestamp('ready_at')->nullable();
            $t->timestamp('destroyed_at')->nullable();
            $t->string('error', 500)->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mkd_trials');
    }
};
