<?php

namespace App\Jobs;

use App\Domain\Weixin\WeixinPushService;
use App\Domain\Weixin\WeixinOpsLogger;
use App\Services\Tenant\TenantConnectionManager;
use App\Services\Tenant\TenantMysqlMigrationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Deliver one WeChat OA push task (customer service / template) to target openids.
 */
class SendWeixinPushJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;

    public function __construct(
        public readonly int $companyId,
        public readonly int $pushId,
    ) {}

    public function handle(
        TenantConnectionManager $tenantConnections,
        TenantMysqlMigrationService $tenantMigrations,
        WeixinPushService $pushes,
    ): void {
        try {
            $tenantConnections->configureMysql($this->companyId);
            $tenantMigrations->ensureSchema($this->companyId);
            $pushes->executePush($this->companyId, $this->pushId);
        } catch (\Throwable $e) {
            WeixinOpsLogger::error('weixin.push.job_failed', $this->companyId, [
                'push_id' => $this->pushId,
                'error' => $e->getMessage(),
            ]);

            try {
                $tenantConnections->configureMysql($this->companyId);
                $pushes->markJobFailed($this->pushId, $e->getMessage());
            } catch (\Throwable) {
                // ignore secondary failure
            }

            throw $e;
        }
    }
}
