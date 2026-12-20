<?php

namespace App\Services\Cache;

use Illuminate\Support\Facades\Cache;

/**
 * Centralized Redis cache layer for Data Factory.
 *
 * All cache keys are namespaced under "df:" to avoid collisions.
 * Write operations (save/delete/publish) call the corresponding forget*
 * methods to invalidate stale entries.
 */
final class DataFactoryCacheService
{
    private const TTL_FLOW_CANVAS = 300;

    private const TTL_FLOW_GRAPH = 300;

    private const TTL_SOURCE_FIELDS = 600;

    private const TTL_SOURCE_PREVIEW = 600;

    private const TTL_SOURCE_LIST = 120;

    private const TTL_QUOTA = 60;

    private const TTL_RUN_STATUS = 3600;

    private const LOCK_TTL = 600;

    public function rememberFlowCanvas(int $flowId, callable $callback): mixed
    {
        return Cache::remember(
            "df:flow:{$flowId}:canvas",
            self::TTL_FLOW_CANVAS,
            $callback
        );
    }

    public function forgetFlowCanvas(int $flowId): void
    {
        Cache::forget("df:flow:{$flowId}:canvas");
    }

    public function rememberSourceFields(int $appId, string $sourceCode, ?int $companyId, callable $callback): mixed
    {
        $key = "df:source:{$appId}:{$sourceCode}:{$companyId}:fields";

        return Cache::remember($key, self::TTL_SOURCE_FIELDS, $callback);
    }

    public function forgetSourceFields(int $appId, string $sourceCode, ?int $companyId): void
    {
        Cache::forget("df:source:{$appId}:{$sourceCode}:{$companyId}:fields");
    }

    public function rememberSourcePreview(int $appId, string $sourceCode, ?int $companyId, callable $callback): mixed
    {
        $key = "df:source:{$appId}:{$sourceCode}:{$companyId}:preview";

        return Cache::remember($key, self::TTL_SOURCE_PREVIEW, $callback);
    }

    public function forgetSourcePreview(int $appId, string $sourceCode, ?int $companyId): void
    {
        Cache::forget("df:source:{$appId}:{$sourceCode}:{$companyId}:preview");
    }

    public function forgetSourceAll(int $appId, string $sourceCode, ?int $companyId): void
    {
        $this->forgetSourceFields($appId, $sourceCode, $companyId);
        $this->forgetSourcePreview($appId, $sourceCode, $companyId);
    }

    public function rememberSourceList(int $appId, ?int $companyId, callable $callback): mixed
    {
        return Cache::remember(
            "df:app:{$appId}:{$companyId}:sources",
            self::TTL_SOURCE_LIST,
            $callback
        );
    }

    public function forgetSourceList(int $appId, ?int $companyId): void
    {
        Cache::forget("df:app:{$appId}:{$companyId}:sources");
    }

    public function rememberQuota(int $appId, ?int $companyId, callable $callback): mixed
    {
        return Cache::remember(
            "df:app:{$appId}:{$companyId}:quota",
            self::TTL_QUOTA,
            $callback
        );
    }

    public function forgetQuota(int $appId, ?int $companyId): void
    {
        Cache::forget("df:app:{$appId}:{$companyId}:quota");
    }

    public function setRunStatus(int $runId, string $status, ?array $progress = null): void
    {
        Cache::put("df:run:{$runId}:status", $status, self::TTL_RUN_STATUS);
        if ($progress !== null) {
            Cache::put("df:run:{$runId}:progress", $progress, self::TTL_RUN_STATUS);
        }
    }

    public function getRunStatus(int $runId): ?string
    {
        $val = Cache::get("df:run:{$runId}:status");

        return is_string($val) ? $val : null;
    }

    public function getRunProgress(int $runId): ?array
    {
        $val = Cache::get("df:run:{$runId}:progress");

        return is_array($val) ? $val : null;
    }

    public function forgetRunStatus(int $runId): void
    {
        Cache::forget("df:run:{$runId}:status");
        Cache::forget("df:run:{$runId}:progress");
    }

    /**
     * Attempt to acquire a flow-level execution lock.
     * Returns true if lock acquired, false if another run holds it.
     */
    public function acquireFlowRunLock(int $flowId, int $runId): bool
    {
        return Cache::add("df:lock:flow:{$flowId}:running", $runId, self::LOCK_TTL);
    }

    public function releaseFlowRunLock(int $flowId): void
    {
        Cache::forget("df:lock:flow:{$flowId}:running");
    }

    public function getFlowRunLockHolder(int $flowId): ?int
    {
        $val = Cache::get("df:lock:flow:{$flowId}:running");

        return $val !== null ? (int) $val : null;
    }

    /**
     * Serializes draft save and publish for one flow.
     * Separate from the run lock so a save does not leave a queued run pending.
     */
    public function acquireFlowEditLock(int $flowId): bool
    {
        return Cache::add("df:lock:flow:{$flowId}:edit", 1, self::LOCK_TTL);
    }

    public function releaseFlowEditLock(int $flowId): void
    {
        Cache::forget("df:lock:flow:{$flowId}:edit");
    }

    public function isFlowEditLocked(int $flowId): bool
    {
        return Cache::get("df:lock:flow:{$flowId}:edit") !== null;
    }

    private const TTL_DRAFT = 86400;

    public function saveDraft(int $flowId, int $userId, array $canvasData): void
    {
        Cache::put("df:draft:{$flowId}:{$userId}", $canvasData, self::TTL_DRAFT);
    }

    public function getDraft(int $flowId, int $userId): ?array
    {
        $val = Cache::get("df:draft:{$flowId}:{$userId}");

        return is_array($val) ? $val : null;
    }

    public function forgetDraft(int $flowId, int $userId): void
    {
        Cache::forget("df:draft:{$flowId}:{$userId}");
    }
}
