<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * MB · Discovery（契约 §4.1，表前缀 mks_）：搜索索引与字段词表、同义词、搜索词统计（零结果 / 需求热词）、离线打分、
 * 坑位与专题、评价（含追评、回复、有用、举报）、问答、到货通知、发现配置（排序权重）。
 * 搜索用 MySQL 8 InnoDB FULLTEXT + ngram（M3 §7 / T1）；sqlite（单测）没有全文索引，查询层自动退回 LIKE。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mks_search_docs', function (Blueprint $t) {
            $t->unsignedBigInteger('product_id')->primary();
            $t->unsignedBigInteger('version_id')->nullable();
            $t->string('product_type', 16)->index();
            $t->string('bundle_kind', 16)->nullable();
            $t->string('title', 128);
            $t->string('subtitle', 255)->nullable();
            $t->text('tags')->nullable();                       // 行业 / 场景标签名，空格分隔
            $t->string('category_path', 512)->nullable();       // 前台类目名，空格分隔
            $t->string('category_ids', 255)->nullable();        // ",1,5,9,"：LIKE 过滤用（千级商品够用）
            $t->string('industry_tags', 255)->nullable();       // ",制造,化工,"
            $t->string('partner_name', 128)->nullable();
            $t->unsignedBigInteger('owner_partner_id')->default(0)->index();
            $t->longText('body')->nullable();                   // 摘要 + 栏目 / 表单 / 流程节点 / 打印模板 / 看板 / AI 小工具说明
            $t->unsignedBigInteger('min_price_cents')->default(0);
            $t->string('pricing_modes', 128)->nullable();       // ",ONE_TIME,SUBSCRIPTION,"
            $t->string('install_mode', 8)->nullable();
            $t->longText('depends')->nullable();
            $t->unsignedInteger('form_count')->default(0);
            $t->unsignedInteger('field_count')->default(0);
            $t->timestamp('listed_at')->nullable();
            $t->timestamps();
        });
        if (DB::getDriverName() === 'mysql') {
            // M3 §7：ngram 二元切分（ngram_token_size=2 默认），中文「隐患等级」「整改通知书」能召回
            DB::statement('ALTER TABLE mks_search_docs ADD FULLTEXT INDEX ft_mks_docs (title, subtitle, tags, body) WITH PARSER ngram');
        }
        Schema::create('mks_search_terms', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('product_id')->index();
            $t->string('term', 128);
            $t->string('norm_term', 128)->index();              // 精确 / 前缀匹配走 B-tree（LIKE '隐患等级%'）
            $t->string('source', 12);                           // field / form / flow_node / print / tool / option / page
            $t->string('location', 128)->nullable();            // 在哪张表单（结果卡片「含字段：隐患等级（在『隐患登记』表）」）
            $t->unsignedSmallInteger('weight')->default(1);
        });
        Schema::create('mks_synonyms', function (Blueprint $t) {
            $t->id();
            $t->string('term', 64)->unique();                   // 归一后的主词
            $t->text('synonyms');                               // JSON 数组
            $t->unsignedBigInteger('updated_by')->default(0);
            $t->timestamps();
        });
        Schema::create('mks_query_stats', function (Blueprint $t) {
            $t->id();
            $t->string('day', 10);
            $t->string('norm_term', 64);
            $t->string('term', 64);
            $t->unsignedInteger('searches')->default(0);
            $t->unsignedInteger('zero_count')->default(0);      // 零结果次数（M3 的 search_misses）
            $t->unsignedInteger('low_count')->default(0);       // 结果 < 3 次（低结果词，同样进需求热词）
            $t->unsignedInteger('companies')->default(0);       // 当天搜索的去重企业数（热词只给词和热度，不给企业）
            $t->text('company_hashes')->nullable();             // 去重用的企业哈希（不出接口）
            $t->timestamps();
            $t->unique(['day', 'norm_term']);
        });
        Schema::create('mks_rank_scores', function (Blueprint $t) {
            $t->unsignedBigInteger('product_id')->primary();
            $t->decimal('heat', 8, 4)->default(0);
            $t->decimal('quality', 8, 4)->default(0);
            $t->decimal('rating', 8, 4)->default(0);
            $t->decimal('partner', 8, 4)->default(0);
            $t->decimal('freshness', 8, 4)->default(0);
            $t->decimal('penalty', 8, 4)->default(0);
            $t->decimal('base_score', 8, 4)->nullable();       // 除文本相关度、企业匹配外的离线部分（已乘权重）
            $t->decimal('bayes_rating', 4, 2)->nullable();
            $t->unsignedInteger('rating_count')->default(0);
            $t->unsignedInteger('installs_30d')->default(0);
            $t->unsignedInteger('install_companies')->default(0);
            $t->timestamp('computed_at')->nullable();
        });
        Schema::create('mks_settings', function (Blueprint $t) {
            $t->string('key', 64)->primary();
            $t->text('value');
            $t->unsignedBigInteger('updated_by')->default(0);
            $t->timestamps();
        });
        Schema::create('mks_slots', function (Blueprint $t) {
            $t->id();
            $t->string('placement', 16)->index();               // BANNER / RECOMMEND / TOPIC
            $t->string('title', 128);
            $t->string('image', 255)->nullable();
            $t->string('link', 255)->nullable();
            $t->unsignedBigInteger('product_id')->nullable();
            $t->unsignedBigInteger('topic_id')->nullable();
            $t->integer('sort')->default(0);
            $t->text('targeting')->nullable();                  // {industries:[], editions:[], new_company_days:int}
            $t->boolean('is_promoted')->default(false);         // 付费推广位：必须标「推广」
            $t->string('status', 12)->default('ACTIVE');        // ACTIVE / DISABLED
            $t->timestamp('starts_at')->nullable();
            $t->timestamp('ends_at')->nullable();
            $t->unsignedBigInteger('created_by')->default(0);
            $t->timestamps();
        });
        Schema::create('mks_topics', function (Blueprint $t) {
            $t->id();
            $t->string('code', 64)->unique();
            $t->string('title', 128);
            $t->string('subtitle', 255)->nullable();
            $t->string('cover', 255)->nullable();
            $t->longText('body')->nullable();
            $t->text('items');                                  // [{kind: product|partner|text, id?, text?}]
            $t->string('status', 12)->default('DRAFT');         // DRAFT / ONLINE / OFFLINE
            $t->integer('sort')->default(0);
            $t->text('targeting')->nullable();
            $t->timestamp('starts_at')->nullable();
            $t->timestamp('ends_at')->nullable();
            $t->unsignedBigInteger('created_by')->default(0);
            $t->timestamps();
        });
        Schema::create('mks_reviews', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('product_id')->index();
            $t->unsignedBigInteger('owner_partner_id')->default(0)->index();
            $t->unsignedBigInteger('company_id')->index();
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('license_id')->nullable();
            $t->string('major_version', 16)->default('1');      // 出新大版本后可再评一次
            $t->unsignedTinyInteger('stars');
            $t->text('dims')->nullable();                       // {ease, match, response}
            $t->text('content')->nullable();
            $t->text('images')->nullable();
            $t->text('badges')->nullable();                     // 自动附「已使用 N 天」「行业」
            $t->string('status', 12)->default('PUBLISHED');     // PENDING（机审命中待人审）/ PUBLISHED / HIDDEN / REJECTED
            $t->string('moderation', 255)->nullable();
            $t->boolean('counted')->default(true);              // 是否计入星级与伙伴评分（同企业 180 天只算一份）
            $t->unsignedInteger('helpful_count')->default(0);
            $t->text('append_content')->nullable();
            $t->timestamp('appended_at')->nullable();
            $t->text('reply')->nullable();
            $t->unsignedBigInteger('replied_by')->nullable();
            $t->timestamp('replied_at')->nullable();
            $t->string('hidden_reason', 255)->nullable();
            $t->unsignedBigInteger('hidden_by')->nullable();
            $t->timestamps();
            $t->unique(['product_id', 'company_id', 'major_version']);
        });
        Schema::create('mks_review_helpful', function (Blueprint $t) {
            $t->unsignedBigInteger('review_id');
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('user_id');
            $t->timestamp('created_at')->nullable();
            $t->primary(['review_id', 'company_id', 'user_id']);
        });
        Schema::create('mks_review_reports', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('review_id')->index();
            $t->unsignedBigInteger('reporter_partner_id')->default(0);
            $t->unsignedBigInteger('reporter_company_id');
            $t->string('reason', 32);
            $t->text('detail')->nullable();
            $t->string('status', 12)->default('PENDING');       // PENDING / UPHELD / DISMISSED
            $t->unsignedBigInteger('decided_by')->nullable();
            $t->string('decision_note', 255)->nullable();
            $t->timestamp('decided_at')->nullable();
            $t->timestamps();
            $t->unique(['review_id', 'reporter_company_id']);
        });
        Schema::create('mks_questions', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('product_id')->index();
            $t->unsignedBigInteger('owner_partner_id')->default(0);
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('user_id');
            $t->text('content');
            $t->string('status', 12)->default('PUBLISHED');     // PENDING / PUBLISHED / HIDDEN
            $t->unsignedInteger('answer_count')->default(0);
            $t->timestamp('owner_answered_at')->nullable();
            $t->timestamp('timeout_emitted_at')->nullable();
            $t->timestamps();
        });
        Schema::create('mks_answers', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('question_id')->index();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('user_id');
            $t->boolean('is_owner')->default(false);
            $t->text('content');
            $t->string('status', 12)->default('PUBLISHED');
            $t->timestamps();
        });
        Schema::create('mks_notify_subscriptions', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->index();
            $t->unsignedBigInteger('user_id');
            $t->string('kind', 8);                              // KEYWORD（有了通知我）/ PRODUCT（暂停商品恢复在售时通知）
            $t->string('keyword', 64)->nullable();
            $t->string('norm_term', 64)->nullable()->index();
            $t->unsignedBigInteger('product_id')->nullable()->index();
            $t->string('status', 12)->default('ACTIVE');        // ACTIVE / NOTIFIED / CANCELLED
            $t->unsignedBigInteger('notified_product_id')->nullable();
            $t->timestamp('notified_at')->nullable();
            $t->string('dedupe_key', 160)->unique();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['mks_notify_subscriptions', 'mks_answers', 'mks_questions', 'mks_review_reports', 'mks_review_helpful', 'mks_reviews', 'mks_topics', 'mks_slots',
            'mks_settings', 'mks_rank_scores', 'mks_query_stats', 'mks_synonyms', 'mks_search_terms', 'mks_search_docs'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
