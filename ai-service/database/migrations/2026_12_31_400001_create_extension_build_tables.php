<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** 扩展中心第一期（契约 product/76 第 2 节）：只加表，不动 ai_tools* */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('ext_build_sessions')) {
            Schema::create('ext_build_sessions', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('company_id');
                $table->unsignedBigInteger('user_id');
                $table->string('origin', 16)->default('center');              // center / studio
                $table->unsignedBigInteger('studio_session_id')->nullable();
                $table->unsignedBigInteger('tool_id')->nullable()->index();    // 出说明卡时才建的草稿
                $table->string('status', 16)->default('active');               // active / published / closed
                $table->string('stage', 16)->default('ask');                   // ask / card / tested / published
                $table->string('title', 64)->default('');
                $table->json('meta')->nullable();
                $table->json('target')->nullable();                            // 填到哪张表：只有项的编号、名称、类型
                $table->json('pending_asks')->nullable();
                $table->unsignedTinyInteger('asks_used')->default(0);
                $table->unsignedInteger('rev')->default(1);
                $table->dateTime('busy_until')->nullable();
                $table->unsignedBigInteger('last_run_id')->nullable();
                $table->decimal('points', 12, 4)->default(0);
                $table->timestamps();
                $table->index(['company_id', 'user_id', 'status', 'id'], 'ext_build_sessions_owner');
            });
        }
        if (! Schema::hasTable('ext_build_turns')) {
            Schema::create('ext_build_turns', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('session_id');
                $table->unsignedInteger('seq');
                $table->string('role', 16);
                $table->string('kind', 16)->default('text');
                $table->text('text')->nullable();
                $table->json('payload')->nullable();
                $table->decimal('points', 12, 4)->default(0);
                $table->string('client_token', 64)->nullable();
                $table->timestamps();
                $table->unique(['session_id', 'seq']);
                $table->unique(['session_id', 'client_token']);
            });
        }
        if (! Schema::hasTable('ext_tool_trials')) {
            Schema::create('ext_tool_trials', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('company_id');
                $table->unsignedBigInteger('tool_id');
                $table->unsignedBigInteger('run_id')->unique();
                $table->char('fingerprint', 64);
                $table->unsignedBigInteger('confirmed_by');
                $table->timestamp('revoked_at')->nullable(); // 点过「都对」又说「有不对的」：凭据作废，记录留着
                $table->timestamps();
                $table->index(['tool_id', 'fingerprint']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('ext_tool_trials');
        Schema::dropIfExists('ext_build_turns');
        Schema::dropIfExists('ext_build_sessions');
    }
};
