<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * P0：企业主数据扩展（创建人、企业状态、套餐预留等）。
     *
     * plan_id 指向 newcube_rules.plans.id，跨库逻辑关联，不设外键。
     */
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->unsignedBigInteger('plan_id')
                ->nullable()
                ->after('address')
                ->comment('套餐ID（指向 newcube_rules.plans，跨库逻辑关联）');
            $table->string('identity_type', 32)
                ->nullable()
                ->after('plan_id')
                ->comment('企业身份类型（如 personal=个人 enterprise=企业）');
            $table->string('status', 16)
                ->default('active')
                ->after('identity_type')
                ->comment('企业状态：active=正常');
            $table->unsignedBigInteger('creator_user_id')
                ->nullable()
                ->after('status')
                ->comment('创建企业的平台用户ID');
            $table->timestamp('registered_at')
                ->nullable()
                ->after('creator_user_id')
                ->comment('企业注册/创建完成时间');

            $table->index('status');
            $table->index('plan_id');
            $table->index('creator_user_id');
        });
    }

    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->dropIndex(['status']);
            $table->dropIndex(['plan_id']);
            $table->dropIndex(['creator_user_id']);
            $table->dropColumn([
                'plan_id',
                'identity_type',
                'status',
                'creator_user_id',
                'registered_at',
            ]);
        });
    }
};
