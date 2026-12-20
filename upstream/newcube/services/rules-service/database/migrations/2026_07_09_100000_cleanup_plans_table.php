<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 套餐表清理：
 * 1) 移除历史内置「收费客户标准套餐」「VIP客户套餐」及其限额、模块开关数据。
 * 2) 移除 plans.customer_type 列（与套餐名称/编码语义重复，业务不再使用）。
 *
 * 平台默认仅保留试用(1) / 免费潜在(2)；其余套餐由运营在「套餐配置」按需新增。
 * 若 newcube_company.companies 存在 plan_id=3/4 的引用，请先置空后再执行本迁移。
 */
return new class extends Migration
{
    /** @var list<int> */
    private const OBSOLETE_PLAN_IDS = [3, 4];

    /** @var list<string> */
    private const OBSOLETE_PLAN_CODES = ['PAID-STANDARD', 'VIP'];

    public function up(): void
    {
        $this->purgeObsoletePlans();

        if (Schema::hasColumn('plans', 'customer_type')) {
            Schema::table('plans', function (Blueprint $table): void {
                $table->dropIndex('idx_plans_customer_type');
                $table->dropColumn('customer_type');
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasColumn('plans', 'customer_type')) {
            Schema::table('plans', function (Blueprint $table): void {
                $table->string('customer_type', 32)
                    ->default('paid')
                    ->comment('客户类型：trial/freeVerified/paid/vip')
                    ->after('name');
                $table->index('customer_type', 'idx_plans_customer_type');
            });
        }

        // 有意不恢复收费/VIP 套餐数据：历史内置套餐请通过运营后台新建或查阅 Git 历史 PlanSeeder。
    }

    private function purgeObsoletePlans(): void
    {
        $planIds = DB::table('plans')
            ->where(function ($query): void {
                $query->whereIn('id', self::OBSOLETE_PLAN_IDS)
                    ->orWhereIn('code', self::OBSOLETE_PLAN_CODES);
            })
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();

        if ($planIds === []) {
            return;
        }

        DB::table('plan_features')->whereIn('plan_id', $planIds)->delete();
        DB::table('plan_quotas')->whereIn('plan_id', $planIds)->delete();
        DB::table('plans')->whereIn('id', $planIds)->delete();
    }
};
