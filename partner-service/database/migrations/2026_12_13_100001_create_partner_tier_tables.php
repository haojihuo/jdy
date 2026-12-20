<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 服务商体系 V2 · N1：合作等级（product/20 §1.2、§2 V4/V5）。
 *   pt_tiers              等级配置（基础 / 成长 / 核心 / 战略）：门槛（有效推广组织数）、默认分成比例、对应的权益套餐 plan_code。平台可改
 *   pt_tier_versions      等级配置的版本快照：每次改门槛 / 比例 / 权益都 +1，PartnerTier::tierAt() 按时间取当时的版本
 *   pt_partner_tiers      每个伙伴主体当前的等级（引擎状态：有效客户数、手工指定的保底等级、待生效的降级）
 *   pt_tier_history       等级变化时间线（只插入），tierAt() 的事实来源；手工指定写明原因与两位审核人
 * 迁移前缀按契约 §3：2026_12_13_1*。
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('pt_tiers')) {
            Schema::create('pt_tiers', function (Blueprint $t) {
                $t->id();
                $t->string('code', 16)->unique();                     // BASIC / GROWTH / CORE / STRATEGIC
                $t->string('name', 32);
                $t->unsignedSmallInteger('rank');                     // 1..4，越大越高
                $t->string('plan_code', 32);                          // 权益表 = 角色 PARTNER 下这个 code 的 pt_plans 行的 pt_plan_entitlements
                $t->unsignedInteger('min_effective_clients')->default(0); // 门槛：过去 N 个月有效推广组织数；基础档 0 = 申请通过即可
                $t->unsignedInteger('first_rate_bp')->default(0);     // 首购分成（万分比，1500 = 15%）
                $t->unsignedInteger('renew_rate_bp')->default(0);     // 续费分成
                $t->unsignedInteger('app_rate_bp')->default(0);       // 官方专业收费应用分成
                $t->string('description', 500)->nullable();
                $t->unsignedInteger('version')->default(1);
                $t->timestamps();
            });
        }

        if (! Schema::hasTable('pt_tier_versions')) {
            Schema::create('pt_tier_versions', function (Blueprint $t) {
                $t->id();
                $t->string('tier_code', 16);
                $t->unsignedInteger('version');
                $t->json('snapshot');                                 // 当时的 pt_tiers 行 + 权益表
                $t->timestamp('effective_from');
                $t->unsignedBigInteger('changed_by')->default(0);
                $t->unsignedBigInteger('admin_request_id')->nullable();
                $t->string('reason', 500)->nullable();
                $t->timestamp('created_at')->nullable();
                $t->unique(['tier_code', 'version'], 'uk_pt_tier_versions');
                $t->index(['tier_code', 'effective_from']);
            });
        }

        if (! Schema::hasTable('pt_partner_tiers')) {
            Schema::create('pt_partner_tiers', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('subject_id')->unique();
                $t->string('tier_code', 16);                          // 当前生效的等级
                $t->string('auto_tier_code', 16)->nullable();         // 最近一次按有效客户数算出的等级
                $t->string('floor_tier_code', 16)->nullable();        // 平台手工指定的保底等级（为空 = 全自动）
                $t->unsignedInteger('effective_clients')->default(0); // 最近一次计数（滚动窗口）
                $t->timestamp('evaluated_at')->nullable();
                $t->timestamp('reviewed_at')->nullable();             // 最近一次月度复核
                $t->string('pending_tier_code', 16)->nullable();      // 已通知、待生效的降级目标
                $t->timestamp('pending_notified_at')->nullable();
                $t->timestamp('pending_effective_at')->nullable();
                $t->timestamps();
                $t->index('tier_code');
                $t->index('pending_effective_at');
            });
        }

        if (! Schema::hasTable('pt_tier_history')) {
            Schema::create('pt_tier_history', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('subject_id');
                $t->string('action', 24);                             // INIT / PROMOTE / DOWNGRADE_NOTICE / DOWNGRADE_CANCEL / DOWNGRADE / MANUAL_SET / MANUAL_CLEAR / EXIT
                $t->string('from_code', 16)->nullable();
                $t->string('to_code', 16)->nullable();                // 改变生效等级的动作才有；NONE = 不再是伙伴
                $t->boolean('changes_tier')->default(false);          // tierAt() 只看这些行
                $t->timestamp('effective_at');
                $t->unsignedInteger('effective_clients')->default(0);
                $t->string('reason', 500)->nullable();
                $t->unsignedBigInteger('requested_by')->nullable();   // 手工指定：发起人（第一位审核人）
                $t->unsignedBigInteger('reviewed_by')->nullable();    // 手工指定：复核人
                $t->unsignedBigInteger('admin_request_id')->nullable();
                $t->json('payload')->nullable();
                $t->timestamp('created_at')->nullable();
                $t->index(['subject_id', 'effective_at']);
                $t->index(['subject_id', 'changes_tier', 'effective_at']);
            });
        }
    }

    public function down(): void
    {
        foreach (['pt_tier_history', 'pt_partner_tiers', 'pt_tier_versions', 'pt_tiers'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
