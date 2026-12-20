<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * B 包 · 门槛条件（P2 §2、§5；表前缀 pe_，契约 §4）。
 * 指标本身在代码里注册（MetricCatalog），这里只存平台配置的门槛集、挂载关系和每日快照。
 */
return new class extends Migration
{
    public function up(): void
    {
        // 门槛集：一棵 AND/OR 两层的条件树（P2 §2.3）。用 code 引用，套餐 / 绑定都按 code 挂
        Schema::create('pe_threshold_sets', function (Blueprint $t): void {
            $t->id();
            $t->string('code', 48)->unique();
            $t->string('name', 100);
            $t->longText('rule_tree');
            $t->boolean('block_apply')->default(true);          // 不满足时禁止点申请
            $t->unsignedInteger('reapply_cooldown_days')->default(30); // 被驳回后冷却期
            $t->text('guide_overrides')->nullable();            // {metric_key: {text, route}}
            $t->string('status', 16)->default('ACTIVE');        // ACTIVE / DISABLED
            $t->string('remark', 255)->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
        });

        // 挂载点：角色类型 × 套餐（空串 = 该角色全部套餐）× 用途 → 门槛集
        Schema::create('pe_threshold_bindings', function (Blueprint $t): void {
            $t->id();
            $t->string('role_type_code', 48);
            $t->string('plan_code', 48)->default('');
            $t->string('purpose', 24);
            $t->string('set_code', 48);
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
            $t->unique(['role_type_code', 'plan_code', 'purpose'], 'pe_tb_uniq');
        });

        // D 类指标快照：每家企业每个（指标, 参数）只留最新一行
        Schema::create('pe_metric_snapshots', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->string('metric_key', 48);
            $t->string('params_hash', 40);
            $t->text('value_json')->nullable();
            $t->boolean('available')->default(true);
            $t->string('note', 255)->nullable();
            $t->timestamp('computed_at');
            $t->unique(['company_id', 'metric_key', 'params_hash'], 'pe_ms_uniq');
        });

        // 企业打开伙伴中心 / 点刷新的记录：决定 02:30 预计算扫谁、补算限频
        Schema::create('pe_refresh_marks', function (Blueprint $t): void {
            $t->unsignedBigInteger('company_id')->primary();
            $t->timestamp('last_viewed_at')->nullable();
            $t->timestamp('last_refresh_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pe_refresh_marks');
        Schema::dropIfExists('pe_metric_snapshots');
        Schema::dropIfExists('pe_threshold_bindings');
        Schema::dropIfExists('pe_threshold_sets');
    }
};
