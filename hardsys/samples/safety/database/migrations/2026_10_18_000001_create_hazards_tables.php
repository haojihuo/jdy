<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hazards', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->string('no', 24)->unique();                     // 单据号 YH20261018-0001
            $t->string('title', 120);
            $t->text('description')->nullable();
            $t->string('location', 120)->nullable();
            $t->string('level', 8)->default('medium');          // low / medium / high
            $t->string('status', 16)->default('reported');      // reported / rectifying / rectified / reviewed / rejected
            $t->unsignedBigInteger('dept_id')->nullable()->index();   // 隐患所属部门（数据范围用）
            $t->unsignedBigInteger('created_by')->index();      // 上报人（数据范围用）
            $t->string('reporter_name', 64)->nullable();
            $t->unsignedBigInteger('rectifier_id')->nullable()->index();
            $t->string('rectifier_name', 64)->nullable();
            $t->date('rectify_deadline')->nullable();
            $t->text('rectify_measure')->nullable();
            $t->timestamp('rectified_at')->nullable();
            $t->unsignedBigInteger('reviewer_id')->nullable();
            $t->string('reviewer_name', 64)->nullable();
            $t->string('review_result', 8)->nullable();         // pass / reject
            $t->text('review_comment')->nullable();
            $t->timestamp('reviewed_at')->nullable();
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
            $t->index(['status', 'level']);
        });

        Schema::create('hazard_logs', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('hazard_id')->index();
            $t->string('action', 24);                            // report / assign / rectify / review_pass / review_reject
            $t->unsignedBigInteger('user_id');
            $t->string('user_name', 64)->nullable();
            $t->text('comment')->nullable();
            $t->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hazard_logs');
        Schema::dropIfExists('hazards');
    }
};
