<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * billing-service 不可用时放行的小操作，用量先记在这里，billing:flush-pending 每分钟补交（契约 D11）。
 * 幂等键唯一：同一笔用量重复入队只记一行，补交时 billing 也按同一个键只记一次。
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('billing_pending_commits')) {
            return;
        }
        Schema::create('billing_pending_commits', function (Blueprint $table): void {
            $table->id();
            $table->string('idempotency_key', 191)->unique();
            $table->unsignedBigInteger('company_id')->index();
            $table->unsignedBigInteger('user_id')->default(0);
            $table->string('meter', 64);
            $table->text('payload');
            $table->unsignedInteger('attempts')->default(0);
            $table->string('last_error', 255)->nullable();
            $table->timestamp('next_attempt_at')->nullable()->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('billing_pending_commits');
    }
};
