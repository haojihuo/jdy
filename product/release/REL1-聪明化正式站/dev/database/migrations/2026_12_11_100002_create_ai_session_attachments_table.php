<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * studio 对话框上传的附件（契约 17 · A5，AG1）。文件本身存 ai-service 私有存储（storage_path），只本企业可见。
 *
 * status：pending（刚上传）→ processing → done | failed。
 * digest_json：附件摘要 {summary, forms:[{name, fields:[...]}], tables:[{name, columns:[...]}], flows:[{name, steps:[...]}],
 *              pages:[{name, elements:[...]}], notes:[...]}，由看图 / 文件抽取 + 模型整理得到。
 * extract_text：抽出来的正文（截断到 ai_models.attachments.max_text_chars）。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_session_attachments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('session_id');
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('kind', 16); // image | document
            $table->string('filename', 255);
            $table->string('ext', 16);
            $table->string('mime', 100)->nullable();
            $table->unsignedBigInteger('size_bytes')->default(0);
            $table->string('sha256', 64)->nullable();
            $table->string('storage_path', 500);
            $table->string('status', 16)->default('pending');
            $table->json('digest_json')->nullable();
            $table->mediumText('extract_text')->nullable();
            $table->string('extractor', 32)->nullable(); // kimi-file | local | vision
            $table->string('endpoint', 120)->nullable();
            $table->string('model', 64)->nullable();
            $table->string('error', 500)->nullable();
            $table->timestamps();
            $table->index(['company_id', 'session_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_session_attachments');
    }
};
