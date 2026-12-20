<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 「AI 生成表单（Beta）」工作台所需的会话字段。
 *
 * 老流程（左侧栏「AI 系统生成」向导）创建的会话 mode = wizard，行为一律不变；
 * 新流程的会话 mode = studio，只有它走自动确认、phase 生命周期与发布后同步。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_gen_sessions', function (Blueprint $table): void {
            $table->string('mode', 16)->default('wizard')->after('user_id')
                ->comment('wizard = 老向导流程，studio = CUBE AI 工作台');
            $table->string('phase', 32)->nullable()->after('status')
                ->comment('仅 studio 会话使用，见 SessionPhase 枚举');
            $table->string('system_name', 128)->nullable()->after('title')
                ->comment('用户在新建弹窗里填的系统名，留空由 AI 命名');
            $table->unsignedBigInteger('target_system_app_id')->nullable()->after('domain')
                ->comment('发布后对应的租户库 system_apps.id');
            $table->unsignedBigInteger('published_blueprint_id')->nullable()->after('target_system_app_id')
                ->comment('最近一次成功落库的蓝图版本，差异同步的比较基准');

            $table->index(['company_id', 'mode', 'phase'], 'idx_ags_company_mode_phase');
        });

        Schema::table('ai_gen_messages', function (Blueprint $table): void {
            $table->unsignedBigInteger('blueprint_id')->nullable()->after('model')
                ->comment('该消息产出的蓝图版本，撤回时定位用');
            $table->json('selection_json')->nullable()->after('blueprint_id')
                ->comment('用户发指令时选中的字段/审批节点/栏目');
            $table->json('ops_json')->nullable()->after('selection_json')
                ->comment('AI 返回并实际应用的结构化操作集');
        });

        Schema::table('ai_gen_import_runs', function (Blueprint $table): void {
            // 发布（import）与发布后的差异同步（sync）共用这张表：两者的进度、
            // id 映射、错误清单结构完全一样，分表只会让「这套系统最后一次落库
            // 到底是哪一趟」要去两个地方查。
            $table->string('kind', 16)->default('import')->after('company_id')
                ->comment('import = 首次发布落库，sync = 发布后的差异同步');
            $table->json('changes_json')->nullable()->after('progress_json')
                ->comment('仅 sync：这一趟改了什么，给用户看的清单');
        });
    }

    public function down(): void
    {
        Schema::table('ai_gen_import_runs', function (Blueprint $table): void {
            $table->dropColumn(['kind', 'changes_json']);
        });

        Schema::table('ai_gen_messages', function (Blueprint $table): void {
            $table->dropColumn(['blueprint_id', 'selection_json', 'ops_json']);
        });

        Schema::table('ai_gen_sessions', function (Blueprint $table): void {
            $table->dropIndex('idx_ags_company_mode_phase');
            $table->dropColumn([
                'mode',
                'phase',
                'system_name',
                'target_system_app_id',
                'published_blueprint_id',
            ]);
        });
    }
};
