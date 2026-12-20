<?php

use App\Scoring\RuleSet;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * X3（契约 23 C6）：画像评分规则版本、规则变更待审单（E2 双审）、健康分日快照。
 *   cs_score_rules         规则版本（只增不改；同一时刻只有一个 active）。迁移时写入 v1 = 第一波写死的口径
 *   cs_score_rule_changes  规则变更待审单：提交 → 另一位平台管理员复核通过才生成新版本并生效；可拒绝 / 撤回
 *   cs_health_daily        企业 × 日的评分快照（趋势、回溯；记用了哪个规则版本）
 *   cs_customer_snapshot.score_parts  五个子分（A/U/B/P/E）
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cs_score_rules', function (Blueprint $t): void {
            $t->id();
            $t->unsignedInteger('version')->unique();
            $t->string('name', 64)->default('');
            $t->string('note', 500)->nullable();
            $t->json('config');
            $t->string('status', 16)->default('retired');     // active / retired
            $t->string('source', 16)->default('change');      // seed / change / rollback
            $t->unsignedBigInteger('change_id')->nullable();
            $t->unsignedBigInteger('created_by')->default(0);  // 提交人
            $t->unsignedBigInteger('approved_by')->default(0); // 复核人
            $t->timestamp('activated_at')->nullable();
            $t->timestamp('retired_at')->nullable();
            $t->timestamps();
            $t->index('status');
        });

        Schema::create('cs_score_rule_changes', function (Blueprint $t): void {
            $t->id();
            $t->string('kind', 16)->default('update');        // update / rollback
            $t->unsignedInteger('base_version');               // 提交时生效的版本；复核时不一致 → 409 STALE_BASE
            $t->unsignedInteger('rollback_to')->nullable();
            $t->string('title', 100)->default('');
            $t->json('config');                                // 提交的完整规则（已校验、补全）
            $t->json('diff');                                  // 相对 base 的逐项变化
            $t->json('preview')->nullable();                   // 提交时按当前快照试算的分布变化（摘要）
            $t->string('reason', 500)->default('');
            $t->string('status', 16)->default('pending');      // pending / approved / rejected / withdrawn
            $t->unsignedBigInteger('submitted_by');
            $t->timestamp('submitted_at')->nullable();
            $t->unsignedBigInteger('reviewed_by')->nullable();
            $t->timestamp('reviewed_at')->nullable();
            $t->string('review_note', 500)->nullable();
            $t->unsignedInteger('result_version')->nullable();
            $t->timestamps();
            $t->index(['status', 'id']);
        });

        Schema::create('cs_health_daily', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->date('day');
            $t->unsignedInteger('rules_version')->default(1);
            $t->unsignedTinyInteger('health_score')->nullable();
            $t->string('health_color', 8)->default('gray');
            $t->string('activity', 16)->default('unknown');
            $t->unsignedTinyInteger('activity_score')->nullable();
            $t->string('risk', 8)->default('low');
            $t->string('potential', 8)->default('low');
            $t->json('risk_reasons')->nullable();
            $t->json('parts')->nullable();                     // {A,U,B,P,E}
            $t->timestamps();
            $t->unique(['company_id', 'day']);
            $t->index('day');
        });

        Schema::table('cs_customer_snapshot', function (Blueprint $t): void {
            $t->json('score_parts')->nullable();
        });

        $now = now()->format('Y-m-d H:i:s');
        DB::table('cs_score_rules')->insert([
            'version' => 1, 'name' => 'v1 初始规则', 'note' => 'A2 §3.3 口径（第一波写死的权重与阈值）', 'config' => json_encode(RuleSet::defaults()),
            'status' => 'active', 'source' => 'seed', 'created_by' => 0, 'approved_by' => 0, 'activated_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    public function down(): void
    {
        Schema::table('cs_customer_snapshot', function (Blueprint $t): void {
            $t->dropColumn('score_parts');
        });
        foreach (['cs_health_daily', 'cs_score_rule_changes', 'cs_score_rules'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
