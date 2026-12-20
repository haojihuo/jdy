<?php

namespace App\Http\Controllers;

use App\Tenant\PackageStore;
use App\Tenant\TenantConnections;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Jdy2\TenantKit\Diff\DiffBuilder;
use Jdy2\TenantKit\Lint\Linter;
use Jdy2\TenantKit\Merge\ConflictDetector;
use Jdy2\TenantKit\Reader\TenantReader;
use Jdy2\TenantKit\Support\Ids;

/**
 * 发布预检里「冲突检测」这一半（P5 §3.5）：只读生产，现算生产指纹 vs 基线指纹；同步返回，不进任务队列。
 * 配额那一半由 partner-service 拿 snapshot 结果里的 quota 去问 billing /check。
 */
class PrecheckController
{
    public function __construct(private readonly TenantConnections $tenants, private readonly PackageStore $packages) {}

    public function __invoke(Request $request): JsonResponse
    {
        $v = $request->validate([
            'origin_company_id' => ['required', 'integer', 'min:1'],
            'base_package.path' => ['required', 'string'],
            'base_package.hash' => ['required', 'string'],
            'submission_package.path' => ['required', 'string'],
            'submission_package.hash' => ['required', 'string'],
            'reference_only_system_ids' => ['sometimes', 'array'],
            'reference_only_system_ids.*' => ['integer'],
        ]);
        $base = $this->packages->load($v['base_package']['path'], $v['base_package']['hash']);
        $target = $this->packages->load($v['submission_package']['path'], $v['submission_package']['hash']);
        $apps = array_values(array_filter(array_map(static fn (string $k) => Ids::of($k), array_keys($base->ofType('system')))));
        $origin = (int) $v['origin_company_id'];
        $prod = (new TenantReader($this->tenants->db($origin), $this->tenants->docs($origin), $this->tenants->names()))->read($apps);
        $diff = (new DiffBuilder())->build($base, $target);
        $lint = (new Linter())->lint($base, $target, $diff, array_map('intval', $v['reference_only_system_ids'] ?? []));

        return response()->json(['code' => 'OK', 'message' => 'ok', 'data' => [
            'conflicts' => (new ConflictDetector())->detect($base, $prod, $diff),
            'blocking_lint' => array_values(array_filter($lint, static fn ($l) => $l['level'] === 'error')),
        ]], 200, [], JSON_UNESCAPED_UNICODE);
    }
}
