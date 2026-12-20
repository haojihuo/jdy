<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 平台 AI 配置助手（product/34 第 7 节）。
 *   ai_guide_cards        确认卡，同时也是「本功能审核单」：只有一行状态，撤回和审核通过抢的是同一行
 *   ai_guide_card_events  审计：谁、说了什么、AI 提了什么、谁同意、谁复核、改前改后、结果（只增不改）
 *   ai_guide_attachments  跟着消息发的附件；message_id = 发出它的那一轮；extract_text 加密
 *   ai_guide_attachment_blobs  附件原文件：分块、加密存库（AI 服务没有各机共用的盘），任何一台机器都能读；读完就删
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_guide_cards', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->index();
            $t->unsignedBigInteger('session_id')->index();
            $t->unsignedBigInteger('turn_id')->index();
            $t->unsignedBigInteger('user_id')->index();
            $t->unsignedBigInteger('staff_id')->nullable();
            $t->string('user_name', 64)->nullable();
            $t->unsignedSmallInteger('step')->default(1);
            $t->unsignedSmallInteger('steps')->default(1);
            $t->string('action', 40);
            $t->string('target', 120);
            $t->string('object_key', 160)->index();
            // 同一个对象同时只能有一张卡在执行或等审核：开始执行时写入，结束时清空
            $t->string('open_key', 160)->nullable()->unique();
            $t->unsignedTinyInteger('level');
            $t->string('status', 20)->default('pending')->index();
            $t->unsignedInteger('version')->default(1);
            $t->json('before');
            $t->json('after');
            $t->json('view');
            $t->string('reason', 300);
            $t->string('review_channel', 20)->nullable();
            $t->string('review_ref', 40)->nullable();
            $t->timestamp('review_at')->nullable();
            $t->unsignedBigInteger('reviewer_id')->nullable();
            $t->unsignedBigInteger('reviewer_staff_id')->nullable();
            $t->string('reviewer_name', 64)->nullable();
            $t->timestamp('reviewed_at')->nullable();
            $t->string('review_note', 500)->nullable();
            $t->json('result')->nullable();
            $t->string('error', 500)->nullable();
            $t->string('next', 300)->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->timestamp('decided_at')->nullable();
            $t->timestamp('sent_at')->nullable();
            $t->timestamps();
            $t->index(['review_channel', 'status']);
        });
        Schema::create('ai_guide_card_events', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('card_id')->index();
            $t->unsignedBigInteger('session_id')->index();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->unsignedBigInteger('staff_id')->nullable();
            $t->string('user_name', 64)->nullable();
            $t->string('event', 30);
            $t->json('detail')->nullable();
            $t->timestamp('created_at')->nullable();
        });
        Schema::create('ai_guide_attachments', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->index();
            $t->unsignedBigInteger('session_id')->index();
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('message_id')->nullable()->index();
            $t->string('kind', 12);
            $t->string('filename', 200);
            $t->string('ext', 10);
            $t->string('mime', 100)->nullable();
            $t->unsignedBigInteger('size_bytes');
            $t->string('sha256', 64)->nullable();
            $t->string('status', 12)->default('pending');
            $t->json('digest_json')->nullable();
            $t->mediumText('extract_text')->nullable();
            $t->json('read_ranges')->nullable(); // AI 看过哪些行：{表序号: [[起, 止]]}
            $t->string('extractor', 30)->nullable();
            $t->string('endpoint', 60)->nullable();
            $t->string('model', 64)->nullable();
            $t->string('error', 500)->nullable();
            $t->timestamps();
            $t->index(['message_id', 'created_at']);
        });
        Schema::create('ai_guide_attachment_blobs', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('attachment_id');
            $t->unsignedSmallInteger('seq');
            $t->mediumText('data');
            $t->unique(['attachment_id', 'seq']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_guide_attachment_blobs');
        Schema::dropIfExists('ai_guide_attachments');
        Schema::dropIfExists('ai_guide_card_events');
        Schema::dropIfExists('ai_guide_cards');
    }
};
