<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * 平台后台第三波 Y5（契约 product/24 F6；07 §2.5）：日志哈希链。时间列一律 UTC。两张表都只追加（运行账号只有 SELECT / INSERT）。
 *   log_chain         每条被链住的正文行一节：hash = sha256(prev_hash + "\n" + canonical(行))；prev_hash 唯一 = 链不能分叉
 *   log_chain_checks  每次 log:chain verify 的结果（谁也不改，只看最近几条）
 * 每日锚点 / 归档是库外文件（config logcenter.chain.anchor_dir / archive_dir），由 log:chain anchor 写，backup.sh 带走。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('log_chain', function (Blueprint $t) {
            $t->unsignedBigInteger('seq', true);
            $t->string('tbl', 32);
            $t->unsignedBigInteger('row_id');
            $t->dateTime('row_at', 3)->nullable();
            $t->char('prev_hash', 64);
            $t->char('hash', 64);
            $t->dateTime('created_at');
            $t->unique('prev_hash', 'uk_log_chain_prev');
            $t->unique(['tbl', 'row_id'], 'uk_log_chain_row');
            $t->index('created_at');
        });

        Schema::create('log_chain_checks', function (Blueprint $t) {
            $t->id();
            $t->dateTime('at');
            $t->string('mode', 16);
            $t->boolean('ok');
            $t->unsignedBigInteger('from_seq')->default(0);
            $t->unsignedBigInteger('to_seq')->default(0);
            $t->unsignedBigInteger('checked')->default(0);
            $t->unsignedInteger('broken_links')->default(0);
            $t->unsignedInteger('mismatches')->default(0);
            $t->unsignedInteger('missing')->default(0);
            $t->unsignedInteger('pruned')->default(0);
            $t->unsignedInteger('unchained')->default(0);
            $t->unsignedInteger('anchors_checked')->default(0);
            $t->unsignedInteger('anchor_mismatches')->default(0);
            $t->unsignedBigInteger('first_problem_seq')->nullable();
            $t->text('problems_json')->nullable();
            $t->unsignedInteger('duration_ms')->default(0);
            $t->index('at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('log_chain_checks');
        Schema::dropIfExists('log_chain');
    }
};
