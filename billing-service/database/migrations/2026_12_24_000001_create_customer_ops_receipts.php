<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Y2 客户运维动作（契约 product/24 Y2）：custops 调 billing 运维内部接口的幂等回执。
 * 键 = Idempotency-Key（custops 用 cs-ops-<运维单号>），只记成功的结果；同键再来直接回第一次的结果（replayed=true），不重复执行。
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('customer_ops_receipts')) {
            return;
        }
        Schema::create('customer_ops_receipts', function (Blueprint $t): void {
            $t->id();
            $t->string('idempotency_key', 128)->unique();
            $t->unsignedBigInteger('company_id');
            $t->string('op', 16);
            $t->json('request');
            $t->json('response');
            $t->unsignedBigInteger('ops_request_id')->nullable();
            $t->unsignedBigInteger('operator_user_id')->default(0);
            $t->timestamps();
            $t->index(['company_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_ops_receipts');
    }
};
