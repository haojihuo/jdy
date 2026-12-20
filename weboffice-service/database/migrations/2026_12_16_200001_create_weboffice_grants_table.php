<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** 文档授权（S06-3）：默认只有创建人和企业超管能看，其他人要有一行授权 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('weboffice_grants')) {
            return;
        }
        Schema::create('weboffice_grants', function (Blueprint $table) {
            $table->id();
            $table->string('file_id', 47);
            $table->unsignedBigInteger('user_id');
            $table->string('user_name', 60)->default('');   // 只用来在分享名单里显示
            $table->boolean('can_edit')->default(false);
            $table->string('basis', 20)->default('shared');   // shared 创建人分享 / source 手里有同一份源文件（能看到对应单据）
            $table->unsignedBigInteger('granted_by')->default(0);
            $table->timestamps();

            $table->unique(['file_id', 'user_id']);
            $table->index('user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('weboffice_grants');
    }
};
