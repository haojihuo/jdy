<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * 平台后台 X5（契约 product/23 X5；方案 admin-plan/A4 C4、C10）。两张平台级的表（不带 company_id，不分企业）：
 *   pg_settings   平台对页面服务的在线配置。现在只有一项 assist_access（页面助手开放范围：全开 / 按套餐 / 按名单）。
 *                 没有这一行 = 用 .env 的 PAGE_AI_COMPANIES（回退兼容：部署前后行为一样）。version 做乐观锁。
 *   pg_templates  平台示例页：平台企业里做好的页面拿一版（清单 + 源码）存成模板，发布后各企业在工作台一键复制到自己的页面。
 *                 存的是快照：源页面以后改了、删了，模板不变。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pg_settings', function (Blueprint $t) {
            $t->id();
            $t->string('key', 64);
            $t->json('value');
            $t->unsignedInteger('version')->default(1);
            $t->string('reason', 200)->nullable();
            $t->unsignedBigInteger('updated_by')->default(0);
            $t->timestamps();

            $t->unique('key', 'uq_pg_settings_key');
        });

        Schema::create('pg_templates', function (Blueprint $t) {
            $t->id();
            $t->string('name', 100);
            $t->string('category', 40)->default('general');
            $t->string('description', 500)->nullable();
            $t->json('manifest');
            $t->longText('source');
            $t->char('source_digest', 64);
            $t->string('runtime_version', 32)->nullable();
            // draft：存了还没发布；published：企业能看到、能复制；offline：下架了（企业看不到，已复制走的不受影响）
            $t->string('status', 16)->default('draft');
            $t->integer('sort')->default(0);
            $t->unsignedInteger('use_count')->default(0);
            $t->unsignedBigInteger('source_company_id')->default(0);
            $t->unsignedBigInteger('source_page_id')->default(0);
            $t->unsignedBigInteger('source_version_id')->default(0);
            $t->unsignedBigInteger('created_by')->default(0);
            $t->unsignedBigInteger('updated_by')->default(0);
            $t->unsignedBigInteger('published_by')->nullable();
            $t->timestamp('published_at')->nullable();
            $t->timestamps();

            $t->index(['status', 'sort'], 'idx_pg_templates_status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pg_templates');
        Schema::dropIfExists('pg_settings');
    }
};
