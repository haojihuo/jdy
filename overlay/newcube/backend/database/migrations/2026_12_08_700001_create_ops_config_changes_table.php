<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 平台后台第三波 Y5（overlay 新增文件）：配置变更单 ops_config_changes（A4 §2.4 B 类、C9；契约 product/24 Y5）。
 * 放网关主库 jdy2_newcube（契约口径：不放 log-service / ops-service）。
 *
 * 流程：pending（提交，0~1 位复核）→ approved（两位不同员工复核，「待执行」）→ running（root 执行器认领）→ succeeded / failed；
 *       另有 rejected（复核人拒绝）、withdrawn（提交人撤回）、expired（批准后超过时限未执行，执行器关单）。
 * open_key：未结单（pending / approved / running）时 = config_key，结单时置 NULL；唯一索引保证同一键同时只有一张未结单。
 *
 * 写入方：网关（提交 / 复核 / 拒绝 / 撤回）；root 执行器（server/37-config-executor.sh，本机 MySQL root，同 backup.sh）
 * 只读本表、只改 status、open_key、exec_*、updated_at（按 id + 旧状态条件更新，ROW_COUNT 认领）。
 * 新值只可能是登记表（config-registry.json 的 change.values）里的枚举字面值；执行器把库里的一切当不可信输入再校验一遍。
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('ops_config_changes')) {
            return;
        }
        Schema::create('ops_config_changes', function (Blueprint $t) {
            $t->id();
            $t->string('config_key', 64)->comment('jdy2.conf 键名（登记表白名单）');
            $t->string('module_id', 48)->nullable();
            $t->string('label', 64)->nullable();
            $t->string('new_value', 32)->comment('枚举字面值');
            $t->string('old_state', 8)->default('UNKNOWN')->comment('提交时快照：SET / EMPTY / MISSING / UNKNOWN');
            $t->string('old_value', 32)->nullable()->comment('提交时快照里的值（非密钥）');
            $t->string('script', 48)->nullable()->comment('登记表里对应的脚本（仅展示；执行器按登记表重新取）');
            $t->string('level', 4)->default('L3');
            $t->string('reason', 500);
            $t->string('status', 16)->default('pending');
            $t->string('open_key', 64)->nullable();

            $t->unsignedBigInteger('requested_by')->comment('员工 id（ops-service 上线前 = 用户 id）');
            $t->unsignedBigInteger('requested_user')->default(0);
            $t->string('requested_name', 64)->nullable();
            $t->dateTime('requested_at');

            $t->unsignedBigInteger('review1_by')->nullable();
            $t->unsignedBigInteger('review1_user')->nullable();
            $t->string('review1_name', 64)->nullable();
            $t->dateTime('review1_at')->nullable();
            $t->string('review1_note', 500)->nullable();
            $t->unsignedBigInteger('review2_by')->nullable();
            $t->unsignedBigInteger('review2_user')->nullable();
            $t->string('review2_name', 64)->nullable();
            $t->dateTime('review2_at')->nullable();
            $t->string('review2_note', 500)->nullable();
            $t->dateTime('approved_at')->nullable();

            $t->unsignedBigInteger('closed_by')->nullable();
            $t->string('closed_name', 64)->nullable();
            $t->dateTime('closed_at')->nullable();
            $t->string('close_reason', 500)->nullable();

            $t->dateTime('exec_claimed_at')->nullable();
            $t->dateTime('exec_finished_at')->nullable();
            $t->string('exec_result', 48)->nullable()->comment('执行器固定结果码');
            $t->integer('exec_rc')->nullable();
            $t->string('exec_detail', 255)->nullable()->comment('执行器固定文字，不含脚本输出');
            $t->string('exec_backup', 128)->nullable()->comment('备份文件名（不含目录）');

            $t->unsignedInteger('version')->default(1);
            $t->timestamps();

            $t->unique('open_key', 'uk_ops_config_changes_open_key');
            $t->index(['status', 'id'], 'idx_ops_config_changes_status');
            $t->index(['config_key', 'id'], 'idx_ops_config_changes_key');
            $t->comment('平台配置变更单（Y5）');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ops_config_changes');
    }
};
