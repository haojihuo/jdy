<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 应用市场管理整理（契约 product/61 §2）：商品删除标记、双人单补充列、平台限制、伙伴申诉。
 * 只加不改；每一列、每个索引、每张表都先看有没有，中途断了可以直接重跑。旧程序不认识这些列，照常工作。
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->columns('mkt_products', [
            'deleted_at' => fn (Blueprint $t) => $t->timestamp('deleted_at')->nullable(),
            'deleted_by' => fn (Blueprint $t) => $t->unsignedBigInteger('deleted_by')->nullable(),
            'delete_reason' => fn (Blueprint $t) => $t->string('delete_reason', 500)->nullable(),
            'delete_review_id' => fn (Blueprint $t) => $t->unsignedBigInteger('delete_review_id')->nullable(),
        ]);
        $this->index('mkt_products', ['owner_partner_id', 'status', 'updated_at'], 'mkt_products_owner_status_upd');
        $this->index('mkt_products', ['back_category_id'], 'mkt_products_back_category');
        $this->index('mkt_products', ['first_listed_at'], 'mkt_products_first_listed');
        $this->index('mkt_products', ['deleted_at'], 'mkt_products_deleted');
        $this->index('lic_installations', ['product_id', 'state'], 'lic_installations_product_state');

        $this->columns('mkt_dual_reviews', [
            'product_id' => fn (Blueprint $t) => $t->unsignedBigInteger('product_id')->nullable(),
            'guard_key' => fn (Blueprint $t) => $t->string('guard_key', 80)->nullable(),   // 未结束 = product:<编号>，结束置空：一个商品同时只能有一张处理单
            'reason_code' => fn (Blueprint $t) => $t->string('reason_code', 32)->nullable(),
            'level' => fn (Blueprint $t) => $t->string('level', 12)->nullable(),           // NONE / GENERAL / SEVERE
            'internal_note' => fn (Blueprint $t) => $t->string('internal_note', 500)->nullable(),
            'evidence' => fn (Blueprint $t) => $t->longText('evidence')->nullable(),
            'snapshot' => fn (Blueprint $t) => $t->longText('snapshot')->nullable(),
            'urgent' => fn (Blueprint $t) => $t->unsignedTinyInteger('urgent')->default(0),
            'expires_at' => fn (Blueprint $t) => $t->timestamp('expires_at')->nullable(),   // 空 = 不过期（旧的 9 类动作）
            'reminded_at' => fn (Blueprint $t) => $t->timestamp('reminded_at')->nullable(),
        ]);
        $this->index('mkt_dual_reviews', ['product_id'], 'mkt_dual_reviews_product');
        $this->index('mkt_dual_reviews', ['expires_at'], 'mkt_dual_reviews_expires');
        $this->index('mkt_dual_reviews', ['guard_key'], 'mkt_dual_reviews_guard', true);

        if (! Schema::hasTable('mkt_product_holds')) {
            Schema::create('mkt_product_holds', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('product_id');
                $t->string('kind', 12);                                 // OFF / PAUSE / EMERGENCY / DELETE
                $t->string('status', 12)->default('ACTIVE');            // ACTIVE / LIFTED / DONE
                $t->unsignedTinyInteger('open_key')->nullable();        // 生效中 = 1，结束置空
                $t->unsignedBigInteger('review_id')->nullable()->index();
                $t->boolean('install_stop')->default(false);            // 真：任何版本都不能新装、升级、试用（DONE 以后仍然算数，LIFTED 才解除）
                $t->string('reason_code', 32)->nullable();
                $t->string('reason', 500)->nullable();                  // 会给伙伴看
                $t->string('level', 12)->nullable();
                $t->timestamp('until_at')->nullable();                  // 紧急暂停到期
                $t->timestamp('appeal_due_at')->nullable();
                $t->timestamp('delete_due_at')->nullable();
                $t->string('prev_status', 16)->nullable();
                $t->unsignedBigInteger('created_by')->default(0);
                $t->timestamp('lifted_at')->nullable();
                $t->unsignedBigInteger('lifted_by')->nullable();
                $t->string('lift_reason', 500)->nullable();
                $t->timestamps();
                $t->unique(['product_id', 'kind', 'open_key'], 'mkt_product_holds_open');
                $t->index(['status', 'until_at'], 'mkt_product_holds_until');
                $t->index(['status', 'delete_due_at'], 'mkt_product_holds_del_due');
            });
        }
        if (! Schema::hasTable('mkt_product_appeals')) {
            Schema::create('mkt_product_appeals', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('hold_id');
                $t->unsignedBigInteger('product_id')->index();
                $t->unsignedBigInteger('owner_company_id')->index();
                $t->string('kind', 12);                                 // APPEAL 申诉 / RECTIFY 已整改，申请恢复
                $t->string('content', 2000);
                $t->longText('evidence')->nullable();
                $t->unsignedBigInteger('submitted_by')->default(0);
                $t->string('status', 12)->default('OPEN');              // OPEN / ACCEPTED / REJECTED / WITHDRAWN
                $t->unsignedTinyInteger('open_key')->nullable();
                $t->unsignedBigInteger('handled_by')->nullable();
                $t->timestamp('handled_at')->nullable();
                $t->string('reply', 500)->nullable();
                $t->unsignedTinyInteger('short_handed')->default(0);    // 1 = 人手不够，由原批准人处理
                $t->string('short_handed_reason', 500)->nullable();
                $t->timestamps();
                $t->unique(['hold_id', 'open_key'], 'mkt_product_appeals_open');
                $t->index(['status', 'created_at'], 'mkt_product_appeals_status');
            });
        }
    }

    /** 退回程序不撤表（契约 §15），down 只给本地测试用 */
    public function down(): void
    {
        Schema::dropIfExists('mkt_product_appeals');
        Schema::dropIfExists('mkt_product_holds');
        foreach (['mkt_dual_reviews_guard', 'mkt_dual_reviews_expires', 'mkt_dual_reviews_product'] as $i) {
            Schema::hasIndex('mkt_dual_reviews', $i) && Schema::table('mkt_dual_reviews', fn (Blueprint $t) => $t->dropIndex($i));
        }
        foreach (['mkt_products_owner_status_upd', 'mkt_products_back_category', 'mkt_products_first_listed', 'mkt_products_deleted'] as $i) {
            Schema::hasIndex('mkt_products', $i) && Schema::table('mkt_products', fn (Blueprint $t) => $t->dropIndex($i));
        }
        Schema::hasIndex('lic_installations', 'lic_installations_product_state') && Schema::table('lic_installations', fn (Blueprint $t) => $t->dropIndex('lic_installations_product_state'));
        Schema::table('mkt_dual_reviews', fn (Blueprint $t) => $t->dropColumn(['product_id', 'guard_key', 'reason_code', 'level', 'internal_note', 'evidence', 'snapshot', 'urgent', 'expires_at', 'reminded_at']));
        Schema::table('mkt_products', fn (Blueprint $t) => $t->dropColumn(['deleted_at', 'deleted_by', 'delete_reason', 'delete_review_id']));
    }

    /** @param array<string, callable> $cols */
    private function columns(string $table, array $cols): void
    {
        foreach ($cols as $name => $add) {
            Schema::hasColumn($table, $name) || Schema::table($table, function (Blueprint $t) use ($add): void {
                $add($t);
            });
        }
    }

    /** @param list<string> $cols */
    private function index(string $table, array $cols, string $name, bool $unique = false): void
    {
        Schema::hasIndex($table, $name) || Schema::table($table, function (Blueprint $t) use ($cols, $name, $unique): void {
            $unique ? $t->unique($cols, $name) : $t->index($cols, $name);
        });
    }
};
