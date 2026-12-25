<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** 到期与数据释放的双人审批单（契约 product/67 §7）：改规则、放行清除名单、恢复运行。 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cs_release_requests', function (Blueprint $t): void {
            $t->id();
            $t->string('kind', 8);                       // rule / batch / resume
            $t->unsignedInteger('base_version')->default(0);
            $t->unsignedBigInteger('batch_id')->nullable();
            $t->json('config')->nullable();              // 只存提交人改的项
            $t->json('diff');
            $t->json('preview')->nullable();
            $t->string('reason', 500);
            $t->string('status', 12)->default('pending'); // pending / executing / approved / rejected / withdrawn
            $t->unsignedBigInteger('submitted_by');
            $t->unsignedBigInteger('submitted_by_staff')->nullable();
            $t->dateTime('submitted_at');
            $t->unsignedBigInteger('reviewed_by')->nullable();
            $t->unsignedBigInteger('reviewed_by_staff')->nullable();
            $t->dateTime('reviewed_at')->nullable();
            $t->string('review_note', 500)->nullable();
            $t->string('last_error', 300)->nullable();
            $t->timestamps();
            $t->index(['status', 'kind']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cs_release_requests');
    }
};
