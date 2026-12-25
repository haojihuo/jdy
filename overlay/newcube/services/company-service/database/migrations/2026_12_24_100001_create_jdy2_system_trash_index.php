<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** jdy2 overlay 新增文件（系统关闭与删除，契约 product/60 §2.2）：平台看留底用的目录和保留期设置；真相在各企业库 jdy2_system_trash。 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('jdy2_system_trash_index')) {
            Schema::create('jdy2_system_trash_index', function (Blueprint $t): void {
                $t->id();
                $t->unsignedBigInteger('company_id');
                $t->unsignedBigInteger('trash_id');
                $t->unsignedBigInteger('system_id');
                $t->string('name', 100);
                $t->unsignedBigInteger('deleted_by')->nullable();
                $t->string('deleted_by_name', 100)->nullable();
                $t->dateTime('deleted_at');
                $t->dateTime('expires_at');
                $t->unsignedInteger('column_count')->default(0);
                $t->unsignedInteger('form_count')->default(0);
                $t->unsignedBigInteger('record_count')->default(0);
                $t->unsignedBigInteger('file_count')->nullable();
                $t->unsignedBigInteger('file_bytes')->nullable();
                $t->string('status', 16);
                $t->boolean('oss_synced')->default(false);
                $t->timestamps();
                $t->unique(['company_id', 'trash_id']);
                $t->index(['status', 'expires_at']);
            });
        }
        if (! Schema::hasTable('jdy2_system_trash_settings')) {
            Schema::create('jdy2_system_trash_settings', function (Blueprint $t): void {
                $t->id();
                $t->unsignedInteger('months');
                $t->unsignedBigInteger('updated_by')->nullable();
                $t->string('reason', 500)->nullable();
                $t->timestamps();
            });
        }
    }

    public function down(): void {}
};
