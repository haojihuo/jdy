<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * jdy2 overlay 新增文件：单据生成「目标栏目只能由程序生成」的锁表（company-service 主库，不在各企业的库里）。
 * 一行 = 一家企业的一个栏目现在不许手工新建。内容由 docgen-service 同步，这边只读它来改 effective-access 的 can_create。
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('docgen_column_locks')) {
            return;
        }
        Schema::create('docgen_column_locks', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('system_app_id');
            $table->unsignedBigInteger('column_id');
            $table->timestamps();
            $table->unique(['company_id', 'system_app_id', 'column_id'], 'docgen_column_locks_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('docgen_column_locks');
    }
};
