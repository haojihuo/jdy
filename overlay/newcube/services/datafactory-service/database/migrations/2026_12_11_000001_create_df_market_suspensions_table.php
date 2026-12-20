<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * jdy2-market: MG —— 「被应用市场停掉定时的数据流」登记（overlay 新增文件；datafactory-service 主库，即中心库 jdy2_newcube_data_factory，
 * 只建这一张，不用给每个租户库建）。
 *
 * 为什么要登记：授权到期（READONLY / SUSPENDED）时 installer 调 suspend 停掉数据流定时，续费后调 resume 还原。
 * 「只恢复被市场停掉的」要靠这张表区分：原来就关着定时的流不会出现在这里，resume 也不会把它打开。
 * 另外 suspend 重放（installer 没收到第一次的回包又发一次）时，从这里把同一份清单原样返回，不会因为「现在已经是关的」而丢掉。
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('df_market_suspensions')) {
            return;
        }
        Schema::create('df_market_suspensions', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('app_id');
            $table->unsignedBigInteger('flow_id');
            $table->string('prev_state', 16);                 // 停之前的状态：enabled（只登记原来开着的）
            $table->unsignedBigInteger('operator_id')->default(0);
            $table->timestamps();
            $table->unique(['company_id', 'flow_id'], 'uk_df_market_susp_company_flow');
            $table->index(['company_id', 'app_id'], 'idx_df_market_susp_company_app');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('df_market_suspensions');
    }
};
