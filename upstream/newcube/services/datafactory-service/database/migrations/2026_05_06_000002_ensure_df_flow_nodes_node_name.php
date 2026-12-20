<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 兼容旧库：df_flow_nodes 在完整建表迁移中已含 node_name；若历史环境缺列则补齐。
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('df_flow_nodes')) {
            return;
        }
        if (! Schema::hasColumn('df_flow_nodes', 'node_name')) {
            Schema::table('df_flow_nodes', function (Blueprint $table) {
                $table->string('node_name', 128)->default('')->comment('节点显示名称');
            });
        }
    }

    public function down(): void
    {
        // 不在回滚中删除 node_name：正式环境该列可能为业务必需，避免误删。
    }
};
