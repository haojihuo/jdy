<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** 退款规则（契约 69）：首次安装成功记录、退款准备（停用、卸载）、特批退款、付款时同意的规则。只加表加列，旧程序不受影响 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('lic_first_installs')) {
            Schema::create('lic_first_installs', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('license_id');       // 一份授权只记第一次，之后不改不删
                $t->unsignedBigInteger('company_id');
                $t->string('order_no', 32)->nullable();
                $t->unsignedInteger('line_no')->nullable();
                $t->string('installation_id', 64)->nullable();
                $t->string('task_id', 64)->nullable();
                $t->string('source', 16);                             // EVENT / RECONCILE / PROOF / BACKFILL
                $t->timestamp('installed_at')->nullable();
                $t->timestamp('created_at')->nullable();
            });
        }
        // 一列一列加：框架给每列单独发一条语句，断在中间时重跑只补没有的
        foreach ([
            'category' => fn (Blueprint $t) => $t->string('category', 32)->nullable(),
            'phase' => fn (Blueprint $t) => $t->string('phase', 16)->nullable(),   // 空 = 不用卸载或旧单；HELD / CLEANING / CLEAN_BLOCKED / CLEAN / RELEASED
            'prep' => fn (Blueprint $t) => $t->longText('prep')->nullable(),
            'prep_at' => fn (Blueprint $t) => $t->timestamp('prep_at')->nullable(),
        ] as $col => $add) {
            if (! Schema::hasColumn('mkt_refunds', $col)) {
                Schema::table('mkt_refunds', $add);
            }
        }
        if (! Schema::hasTable('mka_special_refunds')) {
            Schema::create('mka_special_refunds', function (Blueprint $t) {
                $t->id();
                $t->string('special_no', 32);
                $t->string('order_no', 32);
                $t->unsignedBigInteger('company_id');
                $t->longText('lines');                                // [{line_no, amount_cents}]
                $t->unsignedBigInteger('amount_cents');
                $t->string('mode', 16);                               // REVOKE / MONEY_ONLY
                $t->string('reason_code', 32);
                $t->string('reason', 500);
                $t->text('internal_note')->nullable();
                $t->longText('evidence')->nullable();
                $t->string('responsible', 16);                        // PARTNER / PLATFORM
                $t->string('status', 16);                    // PENDING_REVIEW / PAYING / DONE / REJECTED / FAILED
                $t->unsignedBigInteger('review_id')->nullable();
                $t->string('refund_key', 64)->nullable();
                $t->unsignedBigInteger('requested_by');
                $t->unsignedBigInteger('approved_by')->nullable();
                $t->timestamp('finished_at')->nullable();
                $t->timestamps();
            });
        }
        if (! Schema::hasTable('mkt_order_consents')) {
            Schema::create('mkt_order_consents', function (Blueprint $t) {
                $t->id();
                $t->string('order_no', 32);
                $t->unsignedBigInteger('company_id');
                $t->unsignedBigInteger('user_id');
                $t->string('terms_version', 32);
                $t->text('terms_text');
                $t->string('terms_sha256', 64);
                $t->timestamp('agreed_at')->nullable();
                $t->timestamp('created_at')->nullable();
            });
        }
        // 索引单独补：表刚建好就断掉的话，重跑时表已经在了，索引还得加上
        foreach ([
            ['lic_first_installs', 'license_id', true], ['lic_first_installs', 'company_id'], ['lic_first_installs', 'order_no'],
            ['mkt_refunds', 'phase'],
            ['mka_special_refunds', 'special_no', true], ['mka_special_refunds', 'order_no'], ['mka_special_refunds', 'company_id'], ['mka_special_refunds', 'reason_code'], ['mka_special_refunds', 'status'],
            ['mkt_order_consents', 'order_no', true], ['mkt_order_consents', 'company_id'],
        ] as $ix) {
            [$table, $col, $unique] = $ix + [2 => false];
            if (! Schema::hasIndex($table, [$col])) {
                Schema::table($table, fn (Blueprint $t) => $unique ? $t->unique($col) : $t->index($col));
            }
        }
        // 从这一刻起付款的订单按新规则；之前的按旧规则。重跑不改
        DB::table('mkt_settings')->insertOrIgnore([
            ['key' => 'refund_rules.effective_at', 'value' => \App\Support\Clock::ts(), 'updated_at' => now()],
        ]);
        // 以前装成功过的补上：订单行有安装成功时间 / 日志到过「已交付」/ 本地有装好的实例
        $now = now();
        $put = static function (iterable $rows) use ($now): void {
            foreach ($rows as $r) {
                DB::table('lic_first_installs')->insertOrIgnore(['license_id' => $r->license_id, 'company_id' => $r->company_id, 'order_no' => $r->order_no ?? null, 'line_no' => $r->line_no ?? null,
                    'installation_id' => $r->installation_id ?? null, 'task_id' => $r->task_id ?? null, 'source' => 'BACKFILL', 'installed_at' => $r->at ?? null, 'created_at' => $now]);
            }
        };
        $cols = ['l.license_id', 'l.company_id', 'l.order_no', 'l.line_no', 'l.installation_id', 'l.task_id'];
        $put(DB::table('mkt_order_lines as l')->whereNotNull('l.license_id')->where('l.fulfill_type', 'INSTALL')->whereNotNull('l.installed_at')->orderBy('l.id')->select([...$cols, 'l.installed_at as at'])->cursor());
        $put(DB::table('mkt_order_lines as l')->join('mkt_order_logs as g', fn ($j) => $j->on('g.order_no', '=', 'l.order_no')->on('g.line_no', '=', 'l.line_no'))
            ->whereNotNull('l.license_id')->where('l.fulfill_type', 'INSTALL')->where('g.to', 'DELIVERED')->orderBy('g.id')->select([...$cols, 'g.created_at as at'])->cursor());
        $put(DB::table('lic_installations as l')->where(fn ($q) => $q->where('l.state', 'ACTIVE')->orWhereNotNull('l.installed_at'))->orderBy('l.id')
            ->select(['l.license_id', 'l.company_id', 'l.installation_id', 'l.task_id', 'l.installed_at as at'])->cursor());
    }

    public function down(): void
    {
        // 首次安装成功、同意记录、特批记录都是凭据，退回程序时留着，旧程序用不到
    }
};
