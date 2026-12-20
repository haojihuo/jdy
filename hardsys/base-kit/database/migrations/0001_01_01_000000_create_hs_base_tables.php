<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** base-kit 基础表（ai-locked）：审计、幂等键、单据号序列、文件缓存不需要表。 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hs_audit_logs', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('user_id')->nullable()->index();
            $t->string('user_name', 64)->nullable();
            $t->string('action', 64)->index();
            $t->string('resource', 128)->nullable()->index();
            $t->string('result', 16)->default('ok');
            $t->json('detail')->nullable();
            $t->string('ip', 45)->nullable();
            $t->timestamp('created_at')->useCurrent()->index();
        });

        Schema::create('hs_idempotency_keys', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('user_id');
            $t->string('key', 80);
            $t->string('request_hash', 64);
            $t->unsignedSmallInteger('response_code')->nullable();
            $t->mediumText('response_body')->nullable();
            $t->timestamp('created_at')->useCurrent();
            $t->unique(['user_id', 'key']);
            $t->index('created_at');
        });

        Schema::create('hs_sequences', function (Blueprint $t) {
            $t->string('key', 40)->primary();
            $t->unsignedBigInteger('value')->default(0);
            $t->timestamp('updated_at')->nullable();
        });

        Schema::create('cache', function (Blueprint $t) {
            $t->string('key')->primary();
            $t->mediumText('value');
            $t->integer('expiration');
        });
        Schema::create('cache_locks', function (Blueprint $t) {
            $t->string('key')->primary();
            $t->string('owner');
            $t->integer('expiration');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cache_locks');
        Schema::dropIfExists('cache');
        Schema::dropIfExists('hs_sequences');
        Schema::dropIfExists('hs_idempotency_keys');
        Schema::dropIfExists('hs_audit_logs');
    }
};
