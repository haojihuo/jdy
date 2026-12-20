<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** C4：自动续费的客户同意记录 + 每个到期日一条扣款记录；报价成交记录（一份报价只能下一单）和需求单的婉拒 / 关闭原因 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('lic_auto_renewals')) {
            Schema::create('lic_auto_renewals', function (Blueprint $t): void {
                $t->id();
                $t->unsignedBigInteger('license_id')->unique();
                $t->unsignedBigInteger('company_id')->index();
                $t->string('status', 16)->index();                        // ON / OFF / NEEDS_CONSENT（涨价或换了周期，等客户重新同意）
                $t->unsignedBigInteger('sku_id');
                $t->unsignedInteger('period_months');
                $t->unsignedBigInteger('max_cents');                      // 客户同意的每期最高扣款（当时的标价，不含优惠）
                $t->string('terms_version', 16);
                $t->unsignedBigInteger('consent_by');
                $t->timestamp('consent_at')->nullable();
                $t->string('consent_ip', 64)->nullable();
                $t->unsignedBigInteger('off_by')->nullable();
                $t->timestamp('off_at')->nullable();
                $t->string('off_reason', 255)->nullable();
                $t->timestamps();
            });
        }
        if (! Schema::hasTable('lic_auto_renew_runs')) {
            Schema::create('lic_auto_renew_runs', function (Blueprint $t): void {
                $t->id();
                $t->unsignedBigInteger('license_id');
                $t->unsignedBigInteger('company_id')->index();
                $t->string('period_end', 19);                             // 本期到期时间；同一到期日只会有一条，防重复扣款
                $t->string('status', 16)->index();                        // REMINDED / CHARGING / CHARGED / FAILED / GAVE_UP / CANCELLED / SKIPPED / PRICE_CHANGED
                $t->unsignedBigInteger('amount_cents');
                $t->string('order_no', 32)->nullable();
                $t->unsignedInteger('attempts')->default(0);
                $t->timestamp('next_try_at')->nullable()->index();
                $t->timestamp('charging_at')->nullable();
                $t->string('last_error', 255)->nullable();
                $t->timestamps();
                $t->unique(['license_id', 'period_end']);
            });
        }
        // 老列没有同意记录可查，一律当作没开（这个开关从没在正式站打开过）
        DB::table('lic_licenses')->where('auto_renew', true)->update(['auto_renew' => false]);

        if (! Schema::hasColumn('mkq_quotes', 'order_no')) {
            Schema::table('mkq_quotes', fn (Blueprint $t) => $t->string('order_no', 32)->nullable()->index());
        }
        if (! Schema::hasColumn('mkq_requests', 'close_reason')) {
            Schema::table('mkq_requests', fn (Blueprint $t) => $t->string('close_reason', 500)->nullable());
        }
        // 上线前已经下过单的报价补上订单号，避免老报价再下一次
        // 只补专属规格上的报价（R18 / RT3：指向公开规格的报价不能占用公开规格）
        $private = DB::table('mkt_skus')->whereNotNull('private_company_id')->select('id');
        foreach (DB::table('mkq_quotes')->where('status', 'ACCEPTED')->whereIn('private_sku_id', $private)->whereNull('order_no')->orderBy('id')->get() as $q) {
            $o = DB::table('mkt_order_lines as l')->join('mkt_orders as o', 'o.id', '=', 'l.order_id')->where('l.sku_id', $q->private_sku_id)->whereNotIn('o.status', ['CLOSED'])
                ->orderByDesc('o.id')->first(['o.order_no', 'o.paid_at']);
            if ($o !== null) {
                DB::table('mkq_quotes')->where('id', $q->id)->update(['order_no' => $o->order_no, 'status' => $o->paid_at ? 'ORDERED' : 'ACCEPTED']);
                $o->paid_at && DB::table('mkq_requests')->where('id', $q->request_id)->update(['status' => 'ORDERED']);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('lic_auto_renew_runs');
        Schema::dropIfExists('lic_auto_renewals');
        if (Schema::hasColumn('mkq_quotes', 'order_no')) {
            Schema::table('mkq_quotes', function (Blueprint $t): void {
                $t->dropIndex(['order_no']);
                $t->dropColumn('order_no');
            });
        }
        if (Schema::hasColumn('mkq_requests', 'close_reason')) {
            Schema::table('mkq_requests', fn (Blueprint $t) => $t->dropColumn('close_reason'));
        }
    }
};
