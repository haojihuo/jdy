<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 联网调研笔记（契约 17 · A4，AG1）。一次搜索一行。
 *
 * status：pending → done | failed | skipped（企业关了联网 / Kimi 不可用 / 超出会话上限时记一行 skipped，说明原因）。
 * sources_json：[{title, url, snippet, site_name, date}]；points_json 记这一次按次计费的点数（模型整理按 token 另记账）。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_research_notes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('session_id');
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('origin', 16)->default('manual'); // manual | auto
            $table->string('query', 300);
            $table->string('status', 16)->default('pending');
            $table->text('summary')->nullable();
            $table->json('findings_json')->nullable();
            $table->json('sources_json')->nullable();
            $table->decimal('points', 10, 4)->default(0);
            $table->string('endpoint', 120)->nullable();
            $table->string('error', 500)->nullable();
            $table->timestamps();
            $table->index(['company_id', 'session_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_research_notes');
    }
};
