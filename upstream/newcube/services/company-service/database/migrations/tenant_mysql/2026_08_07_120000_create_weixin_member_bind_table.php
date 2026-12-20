<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tenant DB: company OA openid ? platform member bind (not users.wechat_*).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('weixin_member_bind')) {
            return;
        }

        Schema::create('weixin_member_bind', function (Blueprint $table) {
            $table->id()->comment("\u{4e3b}\u{952e}");
            $table->unsignedBigInteger('user_id')->comment("\u{5e73}\u{53f0}\u{7528}\u{6237} ID");
            $table->unsignedBigInteger('iam_user_id')->nullable()->comment('iam_user.id');
            $table->string('openid', 128)->comment("\u{4f01}\u{4e1a}\u{670d}\u{52a1}\u{53f7} OpenID");
            $table->string('unionid', 128)->nullable()->comment('UnionID');
            $table->string('nickname', 64)->nullable()->comment("\u{5fae}\u{4fe1}\u{6635}\u{79f0}");
            $table->string('avatar_url', 512)->nullable()->comment("\u{5934}\u{50cf}");
            $table->string('member_name', 64)->nullable()->comment("\u{4f01}\u{4e1a}\u{6210}\u{5458}\u{59d3}\u{540d}");
            $table->string('bind_source', 16)->default('self')->comment('self/admin');
            $table->unsignedBigInteger('bound_by_user_id')->nullable()->comment("\u{64cd}\u{4f5c}\u{4eba}");
            $table->timestamp('bound_at')->nullable()->comment("\u{7ed1}\u{5b9a}\u{65f6}\u{95f4}");
            $table->timestamps();

            $table->unique('user_id', 'uk_weixin_member_bind_user');
            $table->unique('openid', 'uk_weixin_member_bind_openid');
            $table->index('iam_user_id', 'idx_weixin_member_bind_iam');
            $table->index('member_name', 'idx_weixin_member_bind_name');

            $table->comment("\u{4f01}\u{4e1a}\u{670d}\u{52a1}\u{53f7}\u{6210}\u{5458}\u{7ed1}\u{5b9a}");
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('weixin_member_bind');
    }
};
