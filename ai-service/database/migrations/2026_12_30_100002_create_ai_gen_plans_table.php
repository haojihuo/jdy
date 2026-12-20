<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 计划模式（契约 43 · 2.2）：一版方案对应一份计划，存「试改出的候选蓝图 + 原型数据」。
 * 候选蓝图只在这里，不写蓝图版本、不写 working_json。company_id 冗余一份，查询一律带上（越权第二道闸）。
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('ai_gen_plans')) {
            return;
        }
        Schema::create('ai_gen_plans', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->index();
            $table->unsignedBigInteger('session_id');
            $table->unsignedBigInteger('proposal_id')->unique();
            $table->integer('version');
            $table->string('status', 12);
            $table->string('expired_reason', 24)->nullable();
            $table->unsignedBigInteger('base_blueprint_id')->nullable();
            $table->char('base_hash', 40);
            $table->longText('candidate_json')->nullable();
            $table->json('refs_before_json')->nullable();
            $table->json('refs_after_json')->nullable();
            $table->json('preview_json');
            $table->char('preview_hash', 40);
            $table->integer('preview_version')->default(1);
            $table->json('since_previous_json')->nullable();
            $table->json('resolutions_json')->nullable();
            $table->json('impact_json')->nullable();
            $table->json('platform_refs_json')->nullable();
            $table->json('reconcile_json')->nullable();
            $table->unsignedBigInteger('applied_blueprint_id')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('confirmed_by')->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamps();
            $table->index(['session_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_gen_plans');
    }
};
