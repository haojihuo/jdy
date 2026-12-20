<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tenant DB: WeChat OA followers (openid directory for push/receive display).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('weixin_follower')) {
            return;
        }

        Schema::create('weixin_follower', function (Blueprint $table) {
            $table->id()->comment("\u{4e3b}\u{952e}");
            $table->string('openid', 128)->comment('OpenID');
            $table->string('unionid', 128)->nullable()->comment('UnionID');
            $table->string('nickname', 64)->nullable()->comment("\u{6635}\u{79f0}");
            $table->string('avatar_url', 512)->nullable()->comment("\u{5934}\u{50cf}");
            $table->string('remark_name', 64)->nullable()->comment("\u{5907}\u{6ce8}\u{540d}");
            $table->string('subscribe_status', 16)->default('subscribed')
                ->comment('subscribed/unsubscribed/unknown');
            $table->string('source', 32)->default('inbound')
                ->comment('inbound/oauth/manual');
            $table->timestamp('last_interact_at')->nullable()->comment("\u{6700}\u{540e}\u{4e92}\u{52a8}\u{65f6}\u{95f4}");
            $table->timestamp('profile_synced_at')->nullable()->comment("\u{8d44}\u{6599}\u{540c}\u{6b65}\u{65f6}\u{95f4}");
            $table->timestamps();

            $table->unique('openid', 'uk_weixin_follower_openid');
            $table->index('last_interact_at', 'idx_weixin_follower_interact');
            $table->index('nickname', 'idx_weixin_follower_nickname');

            $table->comment("\u{5fae}\u{4fe1}\u{670d}\u{52a1}\u{53f7}\u{7c89}\u{4e1d}");
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('weixin_follower');
    }
};
