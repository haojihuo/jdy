<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 租户库：员工侧栏菜单授权（member_menu_grant）。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('member_menu_grant', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->comment('企业 ID');
            $table->unsignedBigInteger('iam_user_id')->comment('iam_user.id');
            $table->string('route_key', 128)->comment('平台菜单 route_key');
            $table->unsignedTinyInteger('status')->default(1)->comment('1=有效 0=无效');
            $table->unsignedBigInteger('granted_by')->nullable()->comment('授权人 iam_user.id 或 platform user_id');
            $table->timestamps();

            $table->unique(['company_id', 'iam_user_id', 'route_key'], 'uk_member_menu_grant');
            $table->index(['company_id', 'iam_user_id', 'status'], 'idx_member_menu_grant_user');
            $table->index(['company_id', 'route_key'], 'idx_member_menu_grant_route');

            $table->comment('员工侧栏菜单授权');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('member_menu_grant');
    }
};
