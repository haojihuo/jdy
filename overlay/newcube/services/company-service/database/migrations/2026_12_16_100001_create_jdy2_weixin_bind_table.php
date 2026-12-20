<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * jdy2 overlay 新增文件（公众号绑定向导，契约 product/31 第 5 节）：一家企业一行，记向导走到哪一步。
 *
 * AppID / 密钥不在这里（仍在 company_weixin_config）；这里只有它们的单向指纹 credentials_hash。
 * 从任何入口改了 AppID 或密钥，指纹就对不上，读取时（BindService）把凭据、域名、菜单、登录四项一律当失效，不靠事件通知。
 * 建表前先看有没有：可以重复执行。
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('jdy2_weixin_bind')) {
            return;
        }
        Schema::create('jdy2_weixin_bind', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('company_id')->unique('uk_jdy2_weixin_bind_company')->comment('企业 id（companies.id）');
            $table->string('account_kind', 16)->nullable()->comment('service | subscription | unsure');
            $table->timestamp('credentials_ok_at')->nullable()->comment('AppID + 密钥向微信验证通过的时间');
            $table->char('credentials_hash', 64)->nullable()->comment('AppID + 密钥的单向指纹');
            $table->timestamp('domain_ok_at')->nullable()->comment('域名校验文件自检通过的时间');
            $table->string('menu_mode', 16)->nullable()->comment('default | manual');
            $table->longText('menu_backup')->nullable()->comment('json：{appid, first:{at,raw}, last:{at,raw}|null}');
            $table->timestamp('menu_published_at')->nullable();
            $table->timestamp('login_verified_at')->nullable()->comment('扫码测试通过的时间');
            $table->boolean('login_enabled')->default(false);
            $table->string('last_error_code', 64)->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->unsignedInteger('version')->default(0)->comment('乐观锁');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('jdy2_weixin_bind');
    }
};
