<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 并单（几条来源单据合成一张目标单据）、跟随来源、回写以后同步审批实例里存的那份单据内容：
 *
 *   dg_links.group_key     并单出来的关系：这几条关系是同一次合并（= 任务明细的 link_key）。别的关系是空的。
 *   dg_links.row_state     并单出来的关系：来源单据在目标子表里的那一行还在不在。空 = 在（跟着更新）；gone = 被人删了，不再跟。
 *   dg_links.status        多一种 pending：合并已经排上、目标单据还没建出来时占的位（防两个人同时把同一条来源并进两张单据）。
 *                          占位的关系 dst_record_id 是空串，上查下查、回写都不认它。
 *
 *   dg_follows             一行 = 一次「按来源更新」：来源单据被回写以后登记的，或者有人在关联单据里点的。
 *                          规则列表「运行记录」里的「跟随更新」看的是它；没成的能重试。
 *
 *   dg_snap_syncs          一行 = 一条被回写过的记录要同步到审批实例里的字段（审批详情页显示的是实例里存的那一份）。
 *                          回写写成了就登记（和回写的先后记号在同一个事务里），同步不成不影响回写，worker 接着补。
 *
 * 不建外键（和别的表一样，靠企业号 + 编号相连）。
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('dg_links', 'group_key')) {
            Schema::table('dg_links', function (Blueprint $table) {
                $table->string('group_key', 64)->nullable()->after('link_key');
                $table->string('row_state', 16)->nullable()->after('status');
                $table->index(['company_id', 'group_key'], 'dg_links_group_idx');
            });
        }

        if (! Schema::hasTable('dg_follows')) {
            Schema::create('dg_follows', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('company_id');
                $table->unsignedBigInteger('rule_id');
                $table->unsignedBigInteger('dst_system_id');               // 被更新的目标单据（并单出来的那一张）
                $table->unsignedBigInteger('dst_column_id');
                $table->string('dst_record_id', 24);
                $table->string('src_record_id', 24)->default('');          // 哪条来源单据变了；空串 = 这张目标单据的每一行都按来源重算一遍
                $table->string('origin', 16)->default('writeback');        // writeback 来源单据被回写了 / manual 有人点了「按来源更新」
                $table->unsignedBigInteger('requested_by')->default(0);    // 手工点的人（平台用户号）；自动的是 0
                $table->string('record_title', 60)->nullable();            // 目标单据给人认的一句话，执行时填
                $table->string('status', 16)->default('pending');          // pending 等处理 / done 更新了 / skipped 不用更新 / failed 没成
                $table->string('reason', 500)->nullable();
                $table->json('result')->nullable();                        // 更新了哪几行的哪些列、主表的哪些汇总数
                $table->unsignedInteger('tries')->default(0);
                $table->timestamp('locked_at')->nullable();
                $table->timestamps();
                $table->index(['company_id', 'rule_id', 'id'], 'dg_follows_rule_idx');
                $table->index(['company_id', 'dst_column_id', 'dst_record_id', 'status'], 'dg_follows_dst_idx');
                $table->index(['status', 'id'], 'dg_follows_claim_idx');   // worker 认领：跨企业
            });
        }

        if (! Schema::hasTable('dg_snap_syncs')) {
            Schema::create('dg_snap_syncs', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('company_id');
                $table->unsignedBigInteger('system_id');                   // 被回写的那条记录
                $table->unsignedBigInteger('column_id');
                $table->string('record_id', 24);
                $table->json('fields');                                    // 要同步过去的字段：code => 值（后写的盖先写的）
                $table->unsignedInteger('rev')->default(0);                // 每登记一次加一：同步期间又有新的回写，这一趟就不算完
                $table->string('status', 16)->default('pending');          // pending 等同步 / done 同步了 / failed 试了很多次都不成
                $table->string('reason', 300)->nullable();
                $table->unsignedInteger('tries')->default(0);
                $table->timestamp('locked_at')->nullable();
                $table->timestamps();
                $table->unique(['company_id', 'system_id', 'column_id', 'record_id'], 'dg_snap_syncs_record_unique');
                $table->index(['status', 'id'], 'dg_snap_syncs_claim_idx'); // worker 认领：跨企业
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('dg_snap_syncs');
        Schema::dropIfExists('dg_follows');
        if (Schema::hasColumn('dg_links', 'group_key')) {
            Schema::table('dg_links', function (Blueprint $table) {
                $table->dropIndex('dg_links_group_idx');
                $table->dropColumn(['group_key', 'row_state']);
            });
        }
    }
};
