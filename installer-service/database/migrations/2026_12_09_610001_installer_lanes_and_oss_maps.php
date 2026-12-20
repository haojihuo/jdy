<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 第二批 W1：
 *  - installer_tasks 加 lane（通道）、worker_slot（跑它的 worker 名额，判断被杀后能否补偿）、lock_company_id（写哪家企业，0 = 只读）；
 *    老任务一律归 sandbox 通道（第一批只有 G 的 4 种任务）。
 *  - installer_company_locks：同一企业同时只跑 1 个写任务（市场契约 3.7）。一家企业一行，任务结束删行。
 *  - installer_oss_maps：沙箱克隆时复制的 oss 文件（生产 id → 沙箱 id），读沙箱时换回生产 id、发布时据此判断哪些图片是沙箱里新传的。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('installer_tasks', function (Blueprint $t) {
            $t->string('lane', 16)->default('sandbox')->after('kind');
            $t->string('worker_slot', 40)->nullable()->after('status');
            $t->unsignedBigInteger('lock_company_id')->default(0)->after('delegation_id');
            $t->index(['lane', 'status', 'id'], 'idx_installer_tasks_lane');
        });
        // 第一批的发布 / 回滚 / 克隆补上企业锁口径（已结束的任务不受影响，只为在途任务被接手时口径一致）
        DB::table('installer_tasks')->whereIn('kind', ['delegation_publish', 'delegation_rollback'])->where('lock_company_id', 0)->update(['lock_company_id' => DB::raw('company_id')]);
        DB::table('installer_tasks')->where('kind', 'sandbox_clone')->where('lock_company_id', 0)->update(['lock_company_id' => DB::raw('sandbox_company_id')]);

        Schema::create('installer_company_locks', function (Blueprint $t) {
            $t->unsignedBigInteger('company_id')->primary();
            $t->unsignedBigInteger('task_id')->index();
            $t->timestamp('locked_at')->nullable();
        });

        Schema::create('installer_oss_maps', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sandbox_company_id');
            $t->unsignedBigInteger('origin_company_id');
            $t->unsignedBigInteger('origin_file_id');
            $t->unsignedBigInteger('sandbox_file_id');
            $t->timestamp('created_at')->nullable();
            $t->unique(['sandbox_company_id', 'origin_file_id'], 'uk_oss_map_origin');
            $t->index(['sandbox_company_id', 'sandbox_file_id'], 'idx_oss_map_sandbox');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('installer_oss_maps');
        Schema::dropIfExists('installer_company_locks');
        Schema::table('installer_tasks', function (Blueprint $t) {
            $t->dropIndex('idx_installer_tasks_lane');
            $t->dropColumn(['lane', 'worker_slot', 'lock_company_id']);
        });
    }
};
