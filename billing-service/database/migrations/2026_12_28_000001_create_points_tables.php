<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 统一点数（product/44；交接单 product/billing-handoff/PT-统一点数.md）：
 *   point_prices   价目表（带生效时间，每改一次加一行；行 id 就是价目版本号，扣点时记下用的哪一行）
 *   point_monthly  套餐每月送多少点（按版本，平台后台改，改了当月起生效）
 *   point_settings 企业的自动续点开关
 *   point_events   点数流水（客户看的白话明细；也是成本核算器关联真实成本的入口：action / request_id / service / cost_*）
 *   reservations   加几列：冻结时锁定的价目（动作、每单位点数、价目行、单位数、请求号、说明）
 * 同时补计量项 points、4 档点数包、价目表和月送点数的初始值（只补缺，后台改过的不动）。
 * 只建表、补目录，不改任何企业的数据；开关 BILLING_POINTS_MODE 关着时这些都不起作用。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('point_prices', function (Blueprint $t): void {
            $t->id();
            $t->string('action', 48);
            $t->string('name', 64);
            $t->string('category', 32)->default('');
            $t->string('unit', 16)->default('次');
            // 每单位扣多少点；min_points = 起步点数（AI 搭系统 20）
            $t->unsignedInteger('points')->default(0);
            $t->unsignedInteger('min_points')->default(0);
            // 超长加点：每多 extra_per_chars 字加 extra_points 点，最多加 extra_max 点（0 = 不加）
            $t->unsignedInteger('extra_per_chars')->default(0);
            $t->unsignedInteger('extra_points')->default(0);
            $t->unsignedInteger('extra_max')->default(0);
            // false = 不扣点（价目表上显示「不扣点」）
            $t->boolean('billable')->default(true);
            $t->string('note', 255)->nullable();
            $t->integer('sort')->default(0);
            $t->timestamp('effective_at');
            // 1 = 有效；0 = 生效前撤销
            $t->unsignedTinyInteger('status')->default(1);
            $t->unsignedBigInteger('created_by')->default(0);
            $t->timestamps();
            $t->index(['action', 'effective_at']);
        });

        Schema::create('point_monthly', function (Blueprint $t): void {
            $t->id();
            $t->string('edition_code', 32)->unique();
            // -1 = 不限（内部无限版）
            $t->bigInteger('points')->default(0);
            $t->unsignedBigInteger('updated_by')->default(0);
            $t->timestamps();
        });

        Schema::create('point_settings', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('company_id')->unique();
            $t->boolean('auto_topup')->default(false);
            $t->string('topup_pack_code', 48)->nullable();
            $t->timestamp('last_topup_at')->nullable();
            $t->unsignedBigInteger('updated_by')->default(0);
            $t->timestamps();
        });

        Schema::create('point_events', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('user_id')->default(0);
            // HOLD 冻结 / CHARGE 扣点 / RELEASE 退回冻结 / PURCHASE 买包 / TOPUP 自动续点 / MIGRATE 迁移折算 / GRANT 平台赠送
            $t->string('kind', 16);
            $t->string('action', 48)->nullable();
            $t->decimal('units', 20, 4)->default(0);
            // 余额变动（扣点为负，买包为正）；held = 这次冻结 / 退回的点数
            $t->decimal('points', 20, 4)->default(0);
            $t->bigInteger('held')->default(0);
            // 这一笔之后还能用的点数（不限为空）
            $t->decimal('balance_after', 20, 4)->nullable();
            $t->unsignedBigInteger('price_id')->nullable();
            $t->string('service', 48)->default('');
            $t->string('request_id', 128)->nullable();
            $t->string('ref_type', 48)->nullable();
            $t->string('ref_id', 128)->nullable();
            $t->unsignedBigInteger('reservation_id')->nullable();
            $t->unsignedBigInteger('ledger_id')->nullable();
            $t->string('order_no', 40)->nullable();
            $t->unsignedBigInteger('origin_company_id')->nullable();
            $t->string('delegation_id', 64)->nullable();
            $t->string('description', 255)->default('');
            $t->string('idempotency_key', 160)->nullable();
            $t->boolean('exempt')->default(false);
            // 成本核算器回填：这一笔的真实成本（微元）和明细
            $t->bigInteger('cost_micros')->nullable();
            $t->json('cost_detail')->nullable();
            $t->timestamp('cost_recorded_at')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->unique(['company_id', 'idempotency_key']);
            $t->index(['company_id', 'created_at']);
            $t->index(['company_id', 'action']);
            $t->index(['request_id']);
        });

        Schema::table('reservations', function (Blueprint $t): void {
            $t->string('pt_action', 48)->nullable();
            $t->unsignedInteger('pt_unit_points')->nullable();
            $t->unsignedBigInteger('pt_price_id')->nullable();
            $t->decimal('pt_units', 20, 4)->nullable();
            $t->string('pt_request_id', 128)->nullable();
            $t->string('pt_description', 255)->nullable();
        });

        $now = now();
        if (! DB::table('meters')->where('key', 'points')->exists()) {
            DB::table('meters')->insert([
                'key' => 'points', 'name' => '点数', 'type' => 'FLOW', 'unit' => '点', 'unit_price_micros' => 0, 'unit_cost_micros' => 0,
                'enforce' => true, 'reverse' => false, 'executors' => 'billing', 'sort' => 1, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        foreach (self::packs() as $i => [$code, $name, $amount, $price]) {
            if (! DB::table('packs')->where('code', $code)->exists()) {
                DB::table('packs')->insert([
                    'code' => $code, 'name' => $name, 'meter_key' => 'points', 'amount' => $amount, 'price_cents' => $price,
                    'validity' => '12M', 'min_edition_rank' => 0, 'status' => 1, 'sort' => 1 + $i, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }

        foreach (['FREE' => 200, 'BASIC' => 1500, 'PRO' => 5000, 'FLAGSHIP' => 10000, 'INTERNAL' => -1, 'SANDBOX' => 0] as $code => $pts) {
            if (! DB::table('point_monthly')->where('edition_code', $code)->exists()) {
                DB::table('point_monthly')->insert(['edition_code' => $code, 'points' => $pts, 'created_at' => $now, 'updated_at' => $now]);
            }
        }

        if (! DB::table('point_prices')->exists()) {
            $start = $now->copy()->startOfDay()->subDay();
            foreach (self::prices() as $i => $p) {
                DB::table('point_prices')->insert($p + [
                    'sort' => ($i + 1) * 10, 'effective_at' => $start, 'status' => 1, 'created_by' => 0, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }
    }

    /** @return list<array{0:string,1:string,2:int,3:int}> */
    public static function packs(): array
    {
        return [
            ['PACK_PTS_500', '点数包 500 点', 500, 5000],
            ['PACK_PTS_2000', '点数包 2000 点', 2000, 18000],
            ['PACK_PTS_10000', '点数包 10000 点', 10000, 80000],
            ['PACK_PTS_50000', '点数包 50000 点', 50000, 350000],
        ];
    }

    /** product/44 §2.3 价目表 @return list<array<string, mixed>> */
    public static function prices(): array
    {
        $row = static fn (string $action, string $name, string $category, string $unit, int $points, array $more = []): array => $more + [
            'action' => $action, 'name' => $name, 'category' => $category, 'unit' => $unit, 'points' => $points,
            'min_points' => 0, 'extra_per_chars' => 0, 'extra_points' => 0, 'extra_max' => 0, 'billable' => true, 'note' => null,
        ];

        return [
            $row('ai_ask', '问 AI 一个问题（问数、对话、小工具）', 'AI 问答', '次', 1, ['extra_per_chars' => 10000, 'extra_points' => 1, 'extra_max' => 20, 'note' => '一次读写超过 1 万字的，每多 1 万字加 1 点']),
            $row('ai_modify', '让 AI 改一处系统', 'AI 改系统', '次', 2, ['extra_per_chars' => 10000, 'extra_points' => 1, 'extra_max' => 20, 'note' => '超长同样加点']),
            $row('ai_build', 'AI 搭一套系统', 'AI 搭系统', '张表单', 2, ['min_points' => 20, 'note' => '开工前告诉你总价；规划、演示数据、联网查资料、自动修错都包含，失败重试不加钱']),
            $row('ai_report', 'AI 生成一份报告', 'AI 报告', '份', 5),
            $row('page_assist', 'AI 做 / 改一个页面', '页面助手', '次', 50, ['note' => '包含它自己截图检查、编译预览']),
            $row('site_draft', 'AI 写官网（起稿）', '官网 AI', '次', 10),
            $row('site_rewrite', 'AI 改写官网一段文字', '官网 AI', '次', 1),
            $row('asr_minute', '语音转文字', '语音', '分钟', 1, ['note' => '不满 1 分钟累计到下次']),
            $row('ai_vision', 'AI 看一张图', 'AI 看图', '张', 1),
            $row('ocr', '识别一张证照 / 发票', '证照票据识别', '张', 5),
            $row('hazard', '识别一张隐患照片', '隐患识别', '张', 5),
            $row('sms', '发一条短信（验证码除外）', '短信', '条', 2),
            $row('wps_open', '打开一次在线文档编辑', '在线文档', '次', 2),
            $row('free_docgen', '单据生成', '不扣点', '份', 0, ['billable' => false]),
            $row('free_page_build', '页面编译、发布、截图', '不扣点', '次', 0, ['billable' => false]),
            $row('free_df', '数据工厂运行', '不扣点', '次', 0, ['billable' => false]),
            $row('free_message', '站内消息推送', '不扣点', '条', 0, ['billable' => false]),
            $row('free_survey', '问卷答卷', '不扣点', '份', 0, ['billable' => false]),
            $row('free_io', '表单导入导出', '不扣点', '行', 0, ['billable' => false]),
            $row('free_autofix', '平台出错后的自动修复', '不扣点', '次', 0, ['billable' => false]),
        ];
    }

    public function down(): void
    {
        Schema::table('reservations', function (Blueprint $t): void {
            $t->dropColumn(['pt_action', 'pt_unit_points', 'pt_price_id', 'pt_units', 'pt_request_id', 'pt_description']);
        });
        foreach (['point_events', 'point_settings', 'point_monthly', 'point_prices'] as $table) {
            Schema::dropIfExists($table);
        }
        DB::table('packs')->where('meter_key', 'points')->delete();
        DB::table('meters')->where('key', 'points')->delete();
    }
};
