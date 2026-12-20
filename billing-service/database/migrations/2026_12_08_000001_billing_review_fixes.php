<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 复核（product/billing-handoff/R-review.md）修复用到的表和列。只加不改：不删表、不改已有列、不动已有唯一索引，
 * 已有数据原样保留；重跑安全（每一步都先判断是否已存在）。
 *
 *  1. subscription_periods（P1-1）：每笔已付订单覆盖的一段时间和实付金额。升级抵扣只按这里的「实付 × 剩余比例」算，
 *     不再用当前价目表。平台指派 / 试用 / 回落免费 / 存量迁移会把已有的段作废（抵扣为 0）。
 *     存量回填：来源是订单（ORDER / DOWNGRADE）且未到期的订阅，按 started_at 之后已付订单的实付合计补一段。
 *  2. stock_report_values（P1-4）：存量上报按 (企业, 计量项, 上报服务) 各存一行，used = 各服务之和。
 *     旧表 stock_reports（按企业 + 计量项一行）保留不删，把已有的行搬过来。
 *  3. wallets.overage_held_micros + reservations.overage_hold_micros（P2-5）：预留时按续用单价预占的余额，
 *     可用余额要扣掉它，commit / release / 过期时退回。
 *  4. gift_lots（P2-2）：带有效期的赠送金批次，过期没花完的部分记一笔 GIFT_EXPIRE 流水扣回（借 赠送金 贷 调账）。
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('subscription_periods')) {
            Schema::create('subscription_periods', function (Blueprint $t): void {
                $t->id();
                $t->unsignedBigInteger('company_id');
                $t->string('order_no', 40)->nullable();
                $t->string('edition_code', 32);
                $t->timestamp('starts_at');
                $t->timestamp('ends_at');
                // 这一段实际付了多少（现金 + 赠送金；升级段 = 带过来的抵扣 + 升级实付）
                $t->bigInteger('paid_cents')->default(0);
                $t->timestamp('voided_at')->nullable();
                $t->string('void_reason', 64)->nullable();
                $t->timestamps();
                $t->index(['company_id', 'voided_at']);
            });
            $this->backfillPeriods();
        }

        if (! Schema::hasTable('stock_report_values')) {
            Schema::create('stock_report_values', function (Blueprint $t): void {
                $t->id();
                $t->unsignedBigInteger('company_id');
                $t->string('meter_key', 48);
                $t->string('service', 48)->default('');
                // 向上取整后的整数（MB、条、个）
                $t->bigInteger('value');
                // 原样上报的值（最多 4 位小数），只做展示 / 排查
                $t->string('value_input', 32)->nullable();
                $t->timestamp('reported_at')->nullable();
                $t->timestamps();
                $t->unique(['company_id', 'meter_key', 'service']);
            });
            if (Schema::hasTable('stock_reports')) {
                foreach (DB::table('stock_reports')->orderBy('id')->cursor() as $r) {
                    DB::table('stock_report_values')->insertOrIgnore([
                        'company_id' => $r->company_id, 'meter_key' => $r->meter_key, 'service' => (string) $r->service,
                        'value' => (int) $r->value, 'value_input' => (string) $r->value, 'reported_at' => $r->reported_at,
                        'created_at' => $r->created_at, 'updated_at' => $r->updated_at,
                    ]);
                }
            }
        }

        if (! Schema::hasColumn('wallets', 'overage_held_micros')) {
            Schema::table('wallets', function (Blueprint $t): void {
                $t->bigInteger('overage_held_micros')->default(0);
            });
        }
        if (! Schema::hasColumn('reservations', 'overage_hold_micros')) {
            Schema::table('reservations', function (Blueprint $t): void {
                $t->bigInteger('overage_hold_micros')->default(0);
            });
        }

        if (! Schema::hasTable('gift_lots')) {
            Schema::create('gift_lots', function (Blueprint $t): void {
                $t->id();
                $t->unsignedBigInteger('company_id');
                $t->string('source_no', 40)->nullable();
                $t->bigInteger('amount_cents');
                $t->bigInteger('remaining_cents');
                $t->timestamp('expires_at');
                $t->timestamp('expired_at')->nullable();
                $t->string('expire_txn_no', 40)->nullable();
                $t->timestamps();
                $t->index(['company_id', 'expires_at']);
                $t->index(['expires_at', 'expired_at']);
            });
            // 已批准、带有效期、还没过期的赠送金调增：按原额补一批（之后花掉的部分按先到期先用从批次里扣）
            if (Schema::hasTable('wallet_adjustments')) {
                $rows = DB::table('wallet_adjustments')->where('status', 'APPROVED')->where('account', 'GIFT')
                    ->where(fn ($q) => $q->where('direction', 'INCREASE')->orWhere('kind', 'ADMIN_CREDIT'))
                    ->whereNotNull('gift_expires_at')->get();
                foreach ($rows as $a) {
                    $gift = (int) DB::table('wallets')->where('company_id', $a->company_id)->value('gift_cents');
                    $already = (int) DB::table('gift_lots')->where('company_id', $a->company_id)->sum('remaining_cents');
                    $amt = max(0, min((int) $a->amount_cents, $gift - $already));
                    if ($amt > 0) {
                        DB::table('gift_lots')->insert([
                            'company_id' => $a->company_id, 'source_no' => $a->adj_no, 'amount_cents' => $amt, 'remaining_cents' => $amt,
                            'expires_at' => $a->gift_expires_at, 'created_at' => now(), 'updated_at' => now(),
                        ]);
                    }
                }
            }
        }
    }

    /** 存量回填：只给来源是订单、还没到期的订阅补一段（几乎没有；新服务上线当天） */
    private function backfillPeriods(): void
    {
        $subs = DB::table('subscriptions')->whereIn('source', ['ORDER', 'DOWNGRADE'])->whereNotNull('expires_at')
            ->where('expires_at', '>', now())->get();
        foreach ($subs as $s) {
            $start = $s->started_at ?? $s->created_at;
            $paid = (int) DB::table('orders')->where('company_id', $s->company_id)->where('status', 'PAID')
                ->whereIn('type', ['NEW', 'RENEW', 'UPGRADE', 'DOWNGRADE'])
                ->where(fn ($q) => $q->where('paid_at', '>=', $start)->orWhere('order_no', $s->last_order_no))
                ->sum(DB::raw('paid_gift_cents + paid_cash_cents'));
            if ($paid <= 0 || $start === null) {
                continue;
            }
            DB::table('subscription_periods')->insert([
                'company_id' => $s->company_id, 'order_no' => $s->last_order_no, 'edition_code' => $s->edition_code,
                'starts_at' => $start, 'ends_at' => $s->expires_at, 'paid_cents' => $paid,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        // 只回退本迁移加的东西；旧表 stock_reports 不动
        Schema::dropIfExists('gift_lots');
        Schema::dropIfExists('stock_report_values');
        Schema::dropIfExists('subscription_periods');
        if (Schema::hasColumn('reservations', 'overage_hold_micros')) {
            Schema::table('reservations', fn (Blueprint $t) => $t->dropColumn('overage_hold_micros'));
        }
        if (Schema::hasColumn('wallets', 'overage_held_micros')) {
            Schema::table('wallets', fn (Blueprint $t) => $t->dropColumn('overage_held_micros'));
        }
    }
};
