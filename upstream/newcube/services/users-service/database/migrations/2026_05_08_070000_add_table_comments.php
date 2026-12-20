<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private array $comments = [
        'users'                   => '用户主表（含登录账号 username、邮箱、哈希密码）',
        'user_companies'          => '用户与公司多对多关联表（表示用户可进入哪些公司）',
        'personal_access_tokens'  => 'Sanctum API 访问令牌表（含 company_id 表示本次登录选择的公司）',
        'roles'                   => '角色定义表',
        'password_reset_tokens'   => '密码重置令牌表',
        'sessions'                => '用户会话表',
        'cache'                   => 'Laravel 缓存数据表',
        'cache_locks'             => 'Laravel 缓存锁表',
        'jobs'                    => '队列任务表',
        'job_batches'             => '队列批次任务表',
        'failed_jobs'             => '失败队列任务记录表',
    ];

    public function up(): void
    {
        foreach ($this->comments as $table => $comment) {
            if (Schema::hasTable($table)) {
                Schema::table($table, function (Blueprint $t) use ($comment) {
                    $t->comment($comment);
                });
            }
        }
    }

    public function down(): void
    {
        foreach (array_keys($this->comments) as $table) {
            if (Schema::hasTable($table)) {
                Schema::table($table, function (Blueprint $t) {
                    $t->comment('');
                });
            }
        }
    }
};
