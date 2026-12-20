<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 成本核算器（product/billing-handoff/CC-成本核算器.md）：后台按真实成本记账，前台只看点数。
 * 全部是新表（cost_ 前缀），不改任何已有表。金额一律「微元」（1 元 = 1,000,000）。
 */
return new class extends Migration
{
    public function up(): void
    {
        // 单价表：同一个 rate_key 可以有多条，按生效日期取「生效日 ≤ 发生时间」里最新的一条
        Schema::create('cost_rates', function (Blueprint $t): void {
            $t->id();
            $t->string('rate_key', 64);
            $t->string('category', 16);            // model 模型 / api 第三方接口 / storage 存储
            $t->string('name', 64);
            $t->string('pricing', 8);              // tokens 按词元 / unit 按次（条、张、分钟、G·月）
            $t->string('unit_label', 32)->default('');
            $t->bigInteger('in_miss_micros')->default(0);   // 每百万词元：输入·没命中缓存
            $t->bigInteger('in_hit_micros')->default(0);    // 每百万词元：输入·命中缓存
            $t->bigInteger('out_micros')->default(0);       // 每百万词元：输出
            $t->bigInteger('unit_micros')->default(0);      // 每次 / 每单位
            $t->decimal('peak_multiplier', 5, 2)->default(1);
            $t->string('peak_windows', 64)->nullable();     // 例：1-5 09:00-12:00,14:00-18:00（北京时间，周一到周五）
            $t->date('effective_from');
            $t->boolean('is_estimate')->default(false);
            $t->string('source_note', 255)->nullable();
            $t->unsignedBigInteger('created_by')->default(0);
            $t->timestamps();
            $t->unique(['rate_key', 'effective_from']);
        });

        // 成本明细：每条来源记录一行（模型调用一次、OCR 一次、语音一段……）；自家服务器的免费动作按 企业 + 天 合并成一行
        Schema::create('cost_entries', function (Blueprint $t): void {
            $t->id();
            $t->string('source', 16);              // ai 模型账本 / usage 计量账本 / storage 存储 / event 埋点上报
            $t->string('source_id', 96);
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('user_id')->default(0);
            $t->dateTime('occurred_at');
            $t->date('day');
            $t->char('month', 6);
            $t->string('service', 48)->default('');
            $t->string('action_key', 48);
            $t->string('run_base', 160);
            $t->string('run_key', 160);
            $t->string('model', 64)->nullable();
            $t->string('rate_key', 64)->nullable();
            $t->unsignedBigInteger('rate_id')->nullable();
            $t->decimal('qty', 20, 4)->default(0);          // 业务量：次、张、分钟、条、G
            $t->decimal('cost_units', 20, 4)->default(0);   // 按次计价时的计价数量（语音按段，不按分钟；存储按 G·月）
            $t->unsignedBigInteger('tokens_in')->default(0);
            $t->unsignedBigInteger('tokens_hit')->default(0);
            $t->unsignedBigInteger('tokens_out')->default(0);
            $t->bigInteger('cost_micros')->default(0);
            $t->boolean('peak')->default(false);
            $t->boolean('priced')->default(true);
            $t->string('ref_type', 48)->nullable();
            $t->string('ref_id', 128)->nullable();
            $t->json('detail')->nullable();
            $t->timestamps();
            $t->unique(['source', 'source_id']);
            $t->index(['month', 'company_id']);
            $t->index(['month', 'action_key']);
            $t->index(['run_base', 'occurred_at']);
            $t->index(['run_key']);
            $t->index(['rate_key', 'occurred_at']);
        });

        // 动作：客户眼里的「一次」（问一个问题、搭一套系统、识别一张证照），成本是它下面所有明细之和，点数按参考价目表估
        Schema::create('cost_runs', function (Blueprint $t): void {
            $t->id();
            $t->string('run_key', 160)->unique();
            $t->unsignedBigInteger('company_id');
            $t->string('action_key', 48);
            $t->string('service', 48)->default('');
            $t->char('month', 6);
            $t->date('day');
            $t->dateTime('started_at');
            $t->dateTime('ended_at');
            $t->unsignedInteger('entries')->default(0);
            $t->decimal('qty', 20, 4)->default(0);
            $t->unsignedBigInteger('tokens')->default(0);
            $t->bigInteger('cost_micros')->default(0);
            $t->decimal('points', 14, 2)->default(0);
            $t->string('points_basis', 255)->nullable();
            $t->string('ref_type', 48)->nullable();
            $t->string('ref_id', 128)->nullable();
            $t->timestamps();
            $t->index(['month', 'company_id']);
            $t->index(['month', 'action_key']);
        });

        // 参考价目表（方案 44 §2.3）：统一点数上线前用它估「这一次该扣几点」
        Schema::create('cost_actions', function (Blueprint $t): void {
            $t->id();
            $t->string('action_key', 48)->unique();
            $t->string('name', 64);
            $t->string('category', 32)->default('');
            $t->string('basis', 8);                  // run 每次 / form 每张表单 / qty 按数量 / free 不扣点
            $t->decimal('points', 10, 2)->default(0);
            $t->decimal('min_points', 10, 2)->default(0);
            $t->decimal('extra_per_10k', 10, 2)->default(0);   // 超过 1 万词元后，每多 1 万加几点
            $t->string('unit_label', 16)->default('次');
            $t->string('note', 255)->nullable();
            $t->unsignedInteger('sort')->default(0);
            $t->unsignedBigInteger('updated_by')->default(0);
            $t->timestamps();
        });

        Schema::create('cost_settings', function (Blueprint $t): void {
            $t->id();
            $t->string('key', 64)->unique();
            $t->json('value')->nullable();
            $t->unsignedBigInteger('updated_by')->default(0);
            $t->timestamps();
        });

        Schema::create('cost_alerts', function (Blueprint $t): void {
            $t->id();
            $t->string('kind', 32);
            $t->char('month', 6);
            $t->string('subject', 96);
            $t->string('level', 8)->default('warn');   // info / warn / danger
            $t->string('title', 255);
            $t->text('message')->nullable();
            $t->json('data')->nullable();
            $t->string('status', 8)->default('open');  // open / done
            $t->unsignedBigInteger('handled_by')->default(0);
            $t->timestamp('handled_at')->nullable();
            $t->timestamps();
            $t->unique(['kind', 'month', 'subject']);
            $t->index(['status', 'created_at']);
        });

        Schema::create('cost_reports', function (Blueprint $t): void {
            $t->id();
            $t->char('month', 6)->unique();
            $t->json('summary');
            $t->timestamp('generated_at');
            $t->timestamps();
        });

        // 统一点数上线后：从扣点流水搬过来的「实际扣点」（对接点，见 CC 交接单 §4）
        Schema::create('cost_points_facts', function (Blueprint $t): void {
            $t->id();
            $t->string('source_id', 96)->unique();
            $t->unsignedBigInteger('company_id');
            $t->string('action_key', 48);
            $t->string('service', 48)->default('');
            $t->string('request_id', 128)->nullable();
            $t->date('day');
            $t->char('month', 6);
            $t->decimal('points', 14, 2)->default(0);
            $t->timestamps();
            $t->index(['month', 'company_id']);
            $t->index(['month', 'action_key']);
        });
    }

    public function down(): void
    {
        foreach (['cost_points_facts', 'cost_reports', 'cost_alerts', 'cost_settings', 'cost_actions', 'cost_runs', 'cost_entries', 'cost_rates'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
