<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 登记到 WebOffice 的文档（一份文档 = 一个 WPS file_id）
        Schema::create('weboffice_files', function (Blueprint $table) {
            $table->id();
            $table->string('file_id', 47)->unique();          // WPS 规定：数字 / 字母 / 下划线，不以下划线开头，≤ 47
            $table->unsignedBigInteger('company_id')->index();
            $table->string('dedupe_key', 120)->nullable();    // 同一业务对象反复打开复用同一份文档，如 ai-report:3
            $table->string('name', 255);                      // 含扩展名
            $table->char('office_type', 1);                   // w 文字 / s 表格 / p 演示 / f pdf
            $table->string('source_type', 20);                // url / upload
            $table->json('source')->nullable();               // 来源描述（url、上传者…）
            $table->unsignedInteger('version')->default(1);
            $table->unsignedBigInteger('size')->default(0);
            $table->string('sha1', 40)->nullable();
            $table->unsignedBigInteger('creator_id')->default(0);
            $table->unsignedBigInteger('modifier_id')->default(0);
            $table->timestamps();

            $table->unique(['company_id', 'dedupe_key']);
        });

        // 每次保存一个版本；version 1 是登记时的原件
        Schema::create('weboffice_versions', function (Blueprint $table) {
            $table->id();
            $table->string('file_id', 47)->index();
            $table->unsignedInteger('version');
            $table->string('path', 255);                      // 磁盘相对路径
            $table->unsignedBigInteger('size')->default(0);
            $table->string('sha1', 40)->nullable();
            $table->unsignedBigInteger('modifier_id')->default(0);
            $table->boolean('is_manual')->default(true);
            $table->timestamps();

            $table->unique(['file_id', 'version']);
        });

        // 签给前端 / 透传给 WPS 的用户凭证（X-WebOffice-Token）
        Schema::create('weboffice_tokens', function (Blueprint $table) {
            $table->id();
            $table->string('token', 64)->unique();
            $table->string('file_id', 47)->index();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('user_id');
            $table->string('user_name', 100)->nullable();
            $table->string('avatar_url', 500)->nullable();
            $table->boolean('can_edit')->default(false);
            $table->timestamp('expires_at')->index();
            $table->timestamps();
        });

        // 三阶段保存里 WPS PUT 过来的待确认文件（complete 之后转正为版本）
        Schema::create('weboffice_uploads', function (Blueprint $table) {
            $table->id();
            $table->string('upload_id', 40)->unique();
            $table->string('file_id', 47)->index();
            $table->unsignedBigInteger('user_id')->default(0);
            $table->string('path', 255)->nullable();
            $table->unsignedBigInteger('size')->default(0);
            $table->string('sha1', 40)->nullable();
            $table->string('status', 20)->default('pending'); // pending / received / completed / failed
            $table->timestamp('expires_at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('weboffice_uploads');
        Schema::dropIfExists('weboffice_tokens');
        Schema::dropIfExists('weboffice_versions');
        Schema::dropIfExists('weboffice_files');
    }
};
