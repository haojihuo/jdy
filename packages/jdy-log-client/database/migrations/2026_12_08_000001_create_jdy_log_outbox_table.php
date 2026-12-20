<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * jdy2/log-client 的本地 outbox（宿主服务 migrate 时一起建）。投递成功就删行；失败退避重投。
 * payload 是已脱敏的 ingest 记录（JSON），不含任何口令。
 */
return new class extends Migration
{
    public function getConnection(): ?string
    {
        return config('jdy_log.connection');
    }

    public function up(): void
    {
        $table = (string) config('jdy_log.table', 'jdy_log_outbox');
        if (Schema::connection($this->getConnection())->hasTable($table)) {
            return;
        }
        Schema::connection($this->getConnection())->create($table, function (Blueprint $t) {
            $t->id();
            $t->string('kind', 16);
            $t->string('source_id', 128)->unique();
            $t->longText('payload');
            $t->unsignedInteger('attempts')->default(0);
            $t->dateTime('next_attempt_at')->index();
            $t->string('last_error', 255)->nullable();
            $t->dateTime('created_at')->index();
        });
    }

    public function down(): void
    {
        Schema::connection($this->getConnection())->dropIfExists((string) config('jdy_log.table', 'jdy_log_outbox'));
    }
};
