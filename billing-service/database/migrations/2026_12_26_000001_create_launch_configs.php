<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Jdy2\OpsClient\LaunchConfigStore;

/** 上线准备（product/32 C1）：收款配置存放；在线支付要用到的几列 */
return new class extends Migration
{
    public function up(): void
    {
        LaunchConfigStore::createTables();
        if (! Schema::hasColumn('payments', 'channel_rev')) {
            Schema::table('payments', function (Blueprint $t): void {
                // 下单时用的是哪一版收款配置：换商户号以后，老单子的查单、退款、回调还按原来那版
                $t->unsignedBigInteger('channel_rev')->nullable();
                $t->timestamp('synced_at')->nullable();
            });
        }
        if (! Schema::hasColumn('refunds', 'channel_status')) {
            Schema::table('refunds', function (Blueprint $t): void {
                // 在线原路退款：status=PROCESSING 期间渠道那边的进度
                $t->string('channel_status', 24)->nullable();
                $t->string('channel_error', 255)->nullable();
                $t->unsignedInteger('channel_tries')->default(0);
            });
        }
    }

    public function down(): void
    {
        Schema::table('refunds', fn (Blueprint $t) => $t->dropColumn(['channel_status', 'channel_error', 'channel_tries']));
        Schema::table('payments', fn (Blueprint $t) => $t->dropColumn(['channel_rev', 'synced_at']));
        LaunchConfigStore::dropTables();
    }
};
