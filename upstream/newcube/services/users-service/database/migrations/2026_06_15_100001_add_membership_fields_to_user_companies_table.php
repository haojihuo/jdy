<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * P0：用户-企业成员关系扩展（按企业冻结、创建人标记等）。
     *
     * member_status : active | invited | frozen | disabled
     */
    public function up(): void
    {
        Schema::table('user_companies', function (Blueprint $table) {
            $table->string('member_status', 16)
                ->default('active')
                ->after('company_id')
                ->comment('成员状态：active=正常 invited=已邀请 frozen=已冻结 disabled=已禁用');
            $table->boolean('is_owner')
                ->default(false)
                ->after('member_status')
                ->comment('是否企业创建人/拥有者');
            $table->timestamp('joined_at')
                ->nullable()
                ->after('is_owner')
                ->comment('加入企业时间');
            $table->timestamp('last_entered_at')
                ->nullable()
                ->after('joined_at')
                ->comment('最近一次进入该企业时间');
            $table->timestamp('frozen_at')
                ->nullable()
                ->after('last_entered_at')
                ->comment('在该企业被冻结时间');
            $table->string('frozen_reason', 255)
                ->nullable()
                ->after('frozen_at')
                ->comment('冻结原因说明');
            $table->unsignedBigInteger('frozen_by_user_id')
                ->nullable()
                ->after('frozen_reason')
                ->comment('执行冻结操作的平台用户ID');

            $table->index(['user_id', 'member_status']);
            $table->index('member_status');
        });
    }

    public function down(): void
    {
        Schema::table('user_companies', function (Blueprint $table) {
            $table->dropIndex(['user_id', 'member_status']);
            $table->dropIndex(['member_status']);
            $table->dropColumn([
                'member_status',
                'is_owner',
                'joined_at',
                'last_entered_at',
                'frozen_at',
                'frozen_reason',
                'frozen_by_user_id',
            ]);
        });
    }
};
