<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 企业官网 S5 的表（时间戳段 2026_12_10_500000–599999，S1-接口 §6；表名前缀 site_admin_* / site_safety_* / site_content_*）。
 * 不改 S1 的表：sites.review_status / review_reason / offline* 列是 S1 建好、留给 S5 写的。
 */
return new class extends Migration
{
    public function up(): void
    {
        // 下线 / 恢复双审单（X4 同形，L3）
        Schema::create('site_admin_changes', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('site_id');
            $t->unsignedBigInteger('company_id');
            $t->string('action', 16);                               // offline / restore
            $t->string('status', 16)->default('pending');           // pending / approved / rejected / withdrawn / expired
            $t->string('reason', 500);
            $t->string('base_state', 64);                           // 提交时的站点状态指纹（offline + status + published_version_id），复核时变了 → STALE_VERSION
            $t->unsignedBigInteger('requested_by');
            $t->unsignedBigInteger('requested_by_staff_id')->nullable();
            $t->string('requested_by_name', 64)->nullable();
            $t->unsignedBigInteger('reviewed_by')->nullable();
            $t->unsignedBigInteger('reviewed_by_staff_id')->nullable();
            $t->string('reviewed_by_name', 64)->nullable();
            $t->timestamp('reviewed_at')->nullable();
            $t->string('review_note', 500)->nullable();
            $t->string('result', 200)->nullable();
            $t->timestamps();
            $t->index(['site_id', 'status']);
            $t->index(['status', 'id']);
        });

        // 代客调整记录（审计另进 log-service；这里给页面列「最近的代客调整」）
        Schema::create('site_admin_assists', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('site_id');
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('staff_id')->nullable();
            $t->string('staff_name', 64)->nullable();
            $t->unsignedBigInteger('grant_id')->nullable();
            $t->string('grant_no', 64)->nullable();
            $t->string('reason', 500);
            $t->string('summary', 500)->nullable();
            $t->char('before_hash', 64)->nullable();
            $t->char('after_hash', 64)->nullable();
            $t->timestamps();
            $t->index(['site_id', 'id']);
        });

        // 内容安全：敏感词库（平台维护）
        Schema::create('site_safety_words', function (Blueprint $t): void {
            $t->id();
            $t->string('word', 50)->unique();
            $t->string('level', 8)->default('review');               // block = 禁止（仍转人工，审核人只能驳回或放行）/ review = 需人工审核
            $t->string('category', 32)->nullable();
            $t->boolean('enabled')->default(true);
            $t->unsignedBigInteger('created_by')->default(0);
            $t->timestamps();
        });

        // 内容安全：外链规则（allow 放行 / deny 禁止；含子域名）
        Schema::create('site_safety_domains', function (Blueprint $t): void {
            $t->id();
            $t->string('domain', 253)->unique();
            $t->string('kind', 8);
            $t->string('note', 200)->nullable();
            $t->unsignedBigInteger('created_by')->default(0);
            $t->timestamps();
        });

        // 内容安全：发布审核单（发布前检查命中 → pending；平台通过 → Publisher::activate；驳回 → rejectReview，客户看到原因）
        Schema::create('site_safety_reviews', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('site_id');
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('version_id')->nullable();         // 命中时还没有版本号，activate 前按站点最新 pending_review 版本回填
            $t->char('config_hash', 64);
            $t->string('status', 16)->default('pending');            // pending / approved / rejected / cancelled
            $t->string('verdict', 8)->default('review');             // review / block（有 block 级命中）
            $t->json('hits');
            $t->unsignedInteger('hit_count')->default(0);
            $t->unsignedBigInteger('submitted_by')->default(0);
            $t->string('actor_type', 16)->default('tenant');
            $t->unsignedBigInteger('reviewed_by')->nullable();
            $t->string('reviewed_by_name', 64)->nullable();
            $t->timestamp('reviewed_at')->nullable();
            $t->string('reason', 500)->nullable();                   // 驳回原因（客户可见）
            $t->string('note', 500)->nullable();                     // 通过备注
            $t->string('publish_result', 200)->nullable();
            $t->timestamps();
            $t->index(['site_id', 'status']);
            $t->index(['status', 'id']);
        });

        // 内容开通：5 张表单的绑定（开通时自动建 / 企业选已有表单）
        Schema::create('site_content_bindings', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->string('kind', 16);                                  // news / cases / disclosure / certs / leads
            $t->unsignedBigInteger('system_id');
            $t->unsignedBigInteger('column_id');
            $t->unsignedBigInteger('definition_id')->nullable();
            $t->string('source', 16);                                // provisioned / selected
            $t->string('name', 100)->nullable();
            $t->json('field_map')->nullable();                       // 建表时的字段 id（区块 source.map / lead_form.map 的建议值）
            $t->unsignedBigInteger('updated_by')->default(0);
            $t->timestamps();
            $t->unique(['company_id', 'kind']);
        });

        // 内容开通：每家企业一行进度（幂等续建：app / 栏目 / 定义各步的 id 都记下，失败重试从断点继续）
        Schema::create('site_content_provisions', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('company_id')->unique();
            $t->string('status', 16)->default('none');               // none / running / done / partial / failed
            $t->unsignedBigInteger('app_id')->nullable();
            $t->json('steps')->nullable();                           // {kind: {column_id, definition_id, published}}
            $t->string('error', 500)->nullable();
            $t->unsignedBigInteger('user_id')->default(0);
            $t->unsignedInteger('attempts')->default(0);
            $t->timestamps();
        });

        // 起步词库（很少的一组明确违规词，平台可在后台增删；外链白名单放政府备案与常见公众号域名）
        $now = now();
        $words = [
            ['赌博', 'block', '赌博'], ['博彩', 'block', '赌博'], ['六合彩', 'block', '赌博'], ['网络赌场', 'block', '赌博'],
            ['代开发票', 'block', '违法'], ['办证刻章', 'block', '违法'], ['枪支出售', 'block', '违法'], ['毒品', 'block', '违法'],
            ['裸聊', 'block', '色情'], ['色情', 'review', '色情'],
            ['国家级', 'review', '广告法'], ['最高级', 'review', '广告法'], ['第一品牌', 'review', '广告法'], ['100%通过', 'review', '广告法'], ['包过', 'review', '广告法'],
        ];
        DB::table('site_safety_words')->insert(array_map(fn ($w) => [
            'word' => $w[0], 'level' => $w[1], 'category' => $w[2], 'enabled' => true, 'created_by' => 0, 'created_at' => $now, 'updated_at' => $now,
        ], $words));
        $domains = [
            ['beian.miit.gov.cn', 'allow', 'ICP 备案查询'], ['beian.gov.cn', 'allow', '公安备案'], ['gov.cn', 'allow', '政府网站'],
            ['mp.weixin.qq.com', 'allow', '微信公众号文章'], ['map.baidu.com', 'allow', '百度地图'], ['uri.amap.com', 'allow', '高德地图'],
        ];
        DB::table('site_safety_domains')->insert(array_map(fn ($d) => [
            'domain' => $d[0], 'kind' => $d[1], 'note' => $d[2], 'created_by' => 0, 'created_at' => $now, 'updated_at' => $now,
        ], $domains));
    }

    public function down(): void
    {
        foreach (['site_content_provisions', 'site_content_bindings', 'site_safety_reviews', 'site_safety_domains', 'site_safety_words', 'site_admin_assists', 'site_admin_changes'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
