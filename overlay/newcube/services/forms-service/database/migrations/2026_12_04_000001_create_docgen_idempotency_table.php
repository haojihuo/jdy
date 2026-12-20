<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * jdy2 overlay 新增文件：单据生成内部建单入口的防重复占位表（forms-service 主库）。
 * 一个防重复键只会建出一条记录：先占位（state=pending），建成后记下记录号（state=done）。
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('docgen_idempotency')) {
            return;
        }
        Schema::create('docgen_idempotency', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('company_id');
            $table->string('idem_key', 120);
            $table->string('state', 16)->default('pending');           // pending / done
            $table->unsignedBigInteger('system_id')->default(0);
            $table->unsignedBigInteger('definition_id')->default(0);
            $table->string('mongo_instance_id', 24)->nullable();
            $table->json('result')->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'idem_key'], 'docgen_idem_company_key_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('docgen_idempotency');
    }
};
