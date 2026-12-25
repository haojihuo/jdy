<?php

namespace App\Market\Tasks;

use App\Market\Ports\PortFactory;
use App\Market\Services\Installations;
use App\Market\Services\InstallService;
use App\Market\Support\MarketClient;
use App\Market\Support\PackageRepository;
use App\Market\Support\PlainError;
use App\Support\InstallerException;
use App\Support\SafeLog;
use App\Tasks\TaskContext;
use App\Tasks\TaskHandler;
use App\Tasks\WritesCompany;
use App\Tenant\TenantConnections;
use App\Tenant\WriterFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Jdy2\TenantKit\Reader\TenantReader;

/**
 * 市场任务处理器的公共底座（W1 的 TaskHandler + WritesCompany）。
 *  - 企业锁：写哪家企业由 payload.company_id 决定（MarketTasks 建任务时统一写入；沙箱安装 = 沙箱企业）；只读任务覆盖为 0。
 *  - 步骤表 ins_task_steps（树形进度）、事件外发（MarketClient::emit，任务结束时冲刷一次）。
 *  - 结果里 outcome = succeeded / partial / failed，任务状态：succeeded / partial → SUCCEEDED（partial 可「重试」= repair）；failed → FAILED。
 */
abstract class MarketHandler implements TaskHandler, WritesCompany
{
    public function __construct(
        protected readonly TenantConnections $tenants,
        protected readonly WriterFactory $writers,
        protected readonly PackageRepository $repo,
        protected readonly PortFactory $ports,
        protected readonly MarketClient $market,
        protected readonly Installations $installations,
        protected readonly InstallService $installer,
    ) {}

    public function writeCompanyId(array $payload): int
    {
        return max(0, (int) ($payload['company_id'] ?? 0));
    }

    public function validate(array $payload): array
    {
        return $payload;
    }

    /**
     * 处理器抛异常（W1 TaskRunner 转来 recover）或 worker 中途退出：任务记失败，并按任务类型给 market 回一个失败事件
     * （否则 market 那边会一直停在「安装中 / 打包中」）。需要补偿的处理器（install、upgrade…）覆盖本方法先回滚再调这里。
     */
    public function recover(TaskContext $ctx): array
    {
        $p = (array) $ctx->task->payload;
        $msg = (string) (DB::table('installer_task_logs')->where('task_id', $ctx->task->id)->where('step', 'exception')->orderByDesc('seq')->value('msg') ?? '');
        $msg = $msg !== '' ? preg_replace('/^执行异常：/u', '', $msg) : 'worker 中途退出';
        $code = 'TASK_FAILED';
        $ctx->log('任务失败：'.$msg, 'error', 'recover');
        $event = self::FAIL_EVENTS[$ctx->task->kind] ?? null;
        $fields = ['license_id' => $p['license_id'] ?? null] + (! empty($p['installation_id']) ? ['installation_id' => (string) $p['installation_id']] : []);
        $data = ['error' => mb_substr($msg, 0, 300), 'code' => $code, 'passed' => false, 'status' => 'FAILED'];

        return $this->done($ctx, 'FAILED', ['error' => $code, 'message' => mb_substr($msg, 0, 300), 'outcome' => 'failed'], $event, $fields, $data);
    }

    /** 失败时给 market 的事件类型 */
    protected const FAIL_EVENTS = [
        'install' => 'installation.failed', 'bundle_install' => 'installation.failed', 'upgrade' => 'installation.failed', 'upgrade_rollback' => 'installation.failed',
        'repair' => 'installation.failed', 'uninstall' => 'installation.failed', 'license_enforce' => 'enforce.done', 'data_export' => null,
        'package_export' => 'build.done', 'package_verify' => 'verify.done', 'smoke_install' => 'smoke.done', 'upgrade_drill' => 'drill.done', 'package_sign' => 'sign.done',
    ];

    protected function step(TaskContext $ctx, string $key, callable $fn): mixed
    {
        DB::table('ins_task_steps')->updateOrInsert(['task_id' => $ctx->task->id, 'step_key' => mb_substr($key, 0, 64)], ['status' => 'RUNNING', 'started_at' => now(), 'finished_at' => null]);
        try {
            $out = $fn();
            DB::table('ins_task_steps')->where('task_id', $ctx->task->id)->where('step_key', mb_substr($key, 0, 64))
                ->update(['status' => 'DONE', 'finished_at' => now(), 'detail_json' => is_array($out) ? mb_substr(json_encode(PlainError::deep(self::summary($out)), JSON_UNESCAPED_UNICODE), 0, 60000) : null]);

            return $out;
        } catch (\Throwable $e) {
            DB::table('ins_task_steps')->where('task_id', $ctx->task->id)->where('step_key', mb_substr($key, 0, 64))
                ->update(['status' => 'FAILED', 'finished_at' => now(), 'detail_json' => json_encode(['error' => mb_substr(PlainError::say($e->getMessage()), 0, 500)], JSON_UNESCAPED_UNICODE)]);
            // 有的处理器会把异常接住再报失败，出错的位置只有这里还知道
            Log::warning('installer.step_failed', ['task_id' => $ctx->task->id, 'kind' => $ctx->task->kind, 'step' => mb_substr($key, 0, 64), 'exception' => $e]);
            throw $e;
        }
    }

    protected static function summary(array $a): array
    {
        return array_map(static fn ($v) => is_object($v) ? get_class($v) : $v, array_diff_key($a, array_flip(['journal', 'package', 'installed_keys'])));
    }

    /**
     * 市场任务只能经市场口（MarketTasks：核令牌、查归属）创建。W1 的 /api/v1/internal/installer/tasks 也能按 kind 建任务（TaskRegistry::kinds() 含市场类型），
     * 那条路没有 ins_task_ext 行 → 这里拒绝执行（fail-closed）。
     */
    protected function guardOrigin(TaskContext $ctx): void
    {
        if ($this->ext($ctx) === null) {
            throw new InstallerException('STAFF_FORBIDDEN', '市场任务只能经市场口创建', 403);
        }
    }

    protected function setExt(TaskContext $ctx, array $cols): void
    {
        DB::table('ins_task_ext')->where('task_id', $ctx->task->id)->update($cols + ['updated_at' => now()]);
    }

    protected function ext(TaskContext $ctx): ?object
    {
        return DB::table('ins_task_ext')->where('task_id', $ctx->task->id)->first();
    }

    /** 任务结束：投事件并冲刷外发箱（market 不可用时留在外发箱，installer:market-events 兜底重投） */
    protected function done(TaskContext $ctx, string $status, array $result, ?string $event = null, array $fields = [], array $data = []): array
    {
        // 给客户和市场看的不带程序原文和内部地址。服务日志里只留错误编码、任务号、出错的步骤：结果里可能有姓名、手机号
        $raw = [$result, $data];
        if ($status !== 'SUCCEEDED' || ($result['outcome'] ?? '') !== 'succeeded' || ($result['passed'] ?? true) !== true) {
            [$result, $data] = PlainError::deep($raw);
        }
        if ([$result, $data] !== $raw) {
            $code = (string) (is_scalar($result['error'] ?? null) ? $result['error'] : '');
            Log::warning('installer.task_raw_error', ['task_id' => $ctx->task->id, 'kind' => $ctx->task->kind, 'code' => preg_match('/^[A-Z][A-Z0-9_]{1,63}$/', $code) ? $code : 'OTHER',
                'step' => rescue(fn () => DB::table('ins_task_steps')->where('task_id', $ctx->task->id)->where('status', 'FAILED')->orderByDesc('finished_at')->value('step_key'), null, false),
                'codes' => SafeLog::codes((string) json_encode($raw, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES))]);
        }
        if ($event !== null) {
            $this->market->emit($event, (int) $ctx->task->id, (int) ($ctx->task->payload['company_id'] ?? 0), $fields, $data);
        }
        try {
            $this->market->flush(20, (int) $ctx->task->id);
        } catch (\Throwable) {
            // 外发失败不影响任务结果
        }

        return [$status, $result];
    }

    protected function reader(int $company): TenantReader
    {
        return new TenantReader($this->tenants->db($company), $this->tenants->docs($company), $this->tenants->names());
    }

    protected function requireInt(array $p, string $k): int
    {
        $v = (int) ($p[$k] ?? 0);
        if ($v <= 0) {
            throw new InstallerException('VALIDATION_FAILED', '缺少 '.$k, 422, ['errors' => [$k => ['必填']]]);
        }

        return $v;
    }

    protected function requireSha(array $p, string $k = 'package_sha256'): string
    {
        $v = (string) ($p[$k] ?? '');
        if (! preg_match('/^[0-9a-f]{64}$/', $v)) {
            throw new InstallerException('VALIDATION_FAILED', '缺少 '.$k, 422, ['errors' => [$k => ['64 位小写十六进制']]]);
        }

        return $v;
    }
}
