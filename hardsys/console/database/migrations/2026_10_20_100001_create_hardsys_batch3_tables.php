<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 第 3 批：设计级原型。
 * 一条记录 = 一版原型（生成 → 构建 → 截图 → 打分 → 修正 … → ready → approved）；文件在 workspaces/{slug}/proto/v{n}/，表里只存相对路径与分数。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hs_prototypes', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('system_id')->index();
            $t->unsignedBigInteger('session_id')->nullable();
            $t->unsignedBigInteger('plan_id')->nullable();
            $t->unsignedInteger('version')->default(1);
            // generating / building / shooting / judging / fixing / ready / approved / failed / superseded
            $t->string('status', 16)->default('generating')->index();
            $t->json('spec')->nullable();                 // 生成前的页面 / 实体 / 角色规格（schema 步的输出）
            $t->json('pages')->nullable();                // [{key, path, title, icon, roles[], actions[], file}]
            $t->json('roles')->nullable();                // [{key, name, level, data_scope, permissions[]}]
            $t->json('files')->nullable();                // 生成文件清单 [{path, bytes}]
            $t->string('dist_path', 255)->nullable();     // 相对 workspaces 根：{slug}/proto/v{n}/dist
            $t->json('shots')->nullable();                // [{page, role, file, w, h}]
            $t->json('scores')->nullable();               // {lint:{ok,errors[]}, build:{ok,ms}, judge:{avg, pages:{key:{similarity,usability,issues[]}}}}
            $t->unsignedTinyInteger('rounds')->default(0);
            $t->text('revision_note')->nullable();        // 对话改原型时用户的话
            $t->string('error', 500)->nullable();
            $t->unsignedBigInteger('approved_by')->nullable();
            $t->timestamp('approved_at')->nullable();
            $t->timestamps();
        });

        Schema::table('hs_systems', function (Blueprint $t): void {
            $t->unsignedBigInteger('current_prototype_id')->nullable()->after('current_plan_id');
        });
    }

    public function down(): void
    {
        Schema::table('hs_systems', function (Blueprint $t): void {
            $t->dropColumn(['current_prototype_id']);
        });
        Schema::dropIfExists('hs_prototypes');
    }
};
