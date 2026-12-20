<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tenant DB: WeChat Official Account inbound messages.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('weixin_inbound_message', function (Blueprint $table) {
            $table->id()->comment("\u{4e3b}\u{952e}");
            $table->string('openid', 128)->comment("\u{6765}\u{6e90}\u{7528}\u{6237} openid");
            $table->string('nickname', 64)->nullable()->comment("\u{7528}\u{6237}\u{6635}\u{79f0}");
            $table->string('avatar_url', 512)->nullable()->comment("\u{7528}\u{6237}\u{5934}\u{50cf} URL");
            $table->string('msg_type', 32)->comment("\u{6d88}\u{606f}\u{7c7b}\u{578b}\u{ff08}text/image/event \u{7b49}\u{ff09}");
            $table->text('content')->nullable()->comment("\u{6d88}\u{606f}\u{5185}\u{5bb9}");
            $table->string('event_key', 128)->nullable()->comment("\u{4e8b}\u{4ef6} KEY");
            $table->string('wechat_msg_id', 64)->nullable()->comment("\u{5fae}\u{4fe1}\u{6d88}\u{606f} ID\u{ff08}\u{53bb}\u{91cd}\u{ff09}");
            $table->mediumText('raw_payload')->nullable()->comment("\u{539f}\u{59cb}\u{56de}\u{8c03}\u{62a5}\u{6587}");
            $table->boolean('replied')->default(false)->comment("\u{662f}\u{5426}\u{5df2}\u{81ea}\u{52a8}\u{56de}\u{590d}");
            $table->dateTime('received_at')->comment("\u{63a5}\u{6536}\u{65f6}\u{95f4}");
            $table->timestamps();

            $table->index(['openid', 'received_at'], 'idx_weixin_inbound_openid_received');
            $table->unique('wechat_msg_id', 'uk_weixin_inbound_msg_id');

            $table->comment("\u{5fae}\u{4fe1}\u{670d}\u{52a1}\u{53f7}\u{5165}\u{7ad9}\u{6d88}\u{606f}");
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('weixin_inbound_message');
    }
};
