<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * 自定义页面一期的两张表。
 *   pg_pages     一个「自定义页面」栏目一行：现在编辑到哪一版、发布的是哪一版。
 *   pg_versions  一版 = 数据清单 + 源码 + 编译出来的东西在哪 + 构建结果。存了不改，改就是新的一版。
 * 以后的分享链接（pg_shares）、AI 会话（pg_ai_sessions / pg_ai_turns）、动作日志（pg_action_logs）
 * 都按 page_id / version_id 挂在这两张表上，各建各的表，这两张不用改：
 *   - 版本上的 origin（manual / ai）和 note 是给 AI 那一期留的；
 *   - 清单里的 actions 位置留着（这一期收到就拒绝），resolved 里也留了 actions 这个键。
 * 每张表都带 company_id，模型用 BelongsToCompany，查询自动限定在当前企业。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pg_pages', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('system_id');
            $t->unsignedBigInteger('column_id');
            $t->string('name', 100);
            // draft：还没发布过或者下线了；published：有一版在线上
            $t->string('status', 16)->default('draft');
            $t->unsignedBigInteger('current_version_id')->nullable();
            $t->unsignedBigInteger('published_version_id')->nullable();
            $t->timestamp('published_at')->nullable();
            $t->unsignedBigInteger('published_by')->nullable();
            $t->unsignedBigInteger('created_by');
            $t->unsignedBigInteger('updated_by');
            $t->timestamps();

            // 一个栏目只有一个页面
            $t->unique(['company_id', 'system_id', 'column_id'], 'uq_pg_pages_column');
        });

        Schema::create('pg_versions', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('page_id');
            $t->unsignedInteger('version_no');
            // manifest：人（或 AI）写的清单原样；resolved：检查过、换成存储标识以后的，取数只认这一份
            $t->json('manifest');
            $t->json('resolved');
            $t->longText('source');
            $t->char('source_digest', 64);
            // pending：还没编译；ok：编译和自检都过了；failed：没过，原因在 build_errors
            $t->string('build_status', 16)->default('pending');
            $t->json('build_errors')->nullable();
            // 编译出来的文件在 <bundle_dir>/<bundle_key>/page.js、page.css；bundle_key 是猜不出来的随机串
            $t->string('bundle_key', 64)->nullable();
            $t->char('bundle_digest', 64)->nullable();
            $t->unsignedInteger('bundle_bytes')->default(0);
            $t->string('runtime_version', 32)->nullable();
            $t->string('origin', 16)->default('manual');
            $t->string('note', 200)->nullable();
            $t->unsignedBigInteger('created_by');
            $t->timestamps();

            $t->unique(['page_id', 'version_no'], 'uq_pg_versions_no');
            $t->unique('bundle_key', 'uq_pg_versions_bundle');
            $t->index(['company_id', 'page_id'], 'idx_pg_versions_page');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pg_versions');
        Schema::dropIfExists('pg_pages');
    }
};
