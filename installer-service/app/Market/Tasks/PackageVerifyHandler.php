<?php

namespace App\Market\Tasks;

use App\Market\Services\ReviewGates;
use App\Support\InstallerException;
use App\Tasks\TaskContext;
use Illuminate\Support\Facades\DB;

/**
 * package_verify（review 通道，只读）：校验和与结构（Jdpkg::read：zip 炸弹、路径穿越、checksums、对象哈希）→ G1–G4 + 版本 lint + G8 指纹。
 * payload {package_sha256, build_id?, previous_sha256?, extra_needles?}；
 * 源企业：有 build_id（或按 sha 找到构建记录）就用构建的源企业 / 源系统取泄漏扫描词；伙伴上传的包没有构建记录时只用 extra_needles。
 * 事件 verify.done，data {passed, package_sha256, build_id, content_hash, gates{G1..G4: {status, count}}, fingerprint}；明细在任务 result 与 builds/{id}/report。
 */
final class PackageVerifyHandler extends MarketHandler
{
    public function writeCompanyId(array $payload): int
    {
        return 0;
    }

    public function validate(array $payload): array
    {
        $this->requireSha($payload);

        return $payload;
    }

    public function handle(TaskContext $ctx): array
    {
        $this->guardOrigin($ctx);
        $p = (array) $ctx->task->payload;
        $sha = (string) $p['package_sha256'];
        $build = ! empty($p['build_id']) ? DB::table('pkg_builds')->where('id', (int) $p['build_id'])->first() : DB::table('pkg_builds')->where('blob_sha256', $sha)->orderByDesc('id')->first();
        try {
            $read = $this->step($ctx, 'structure', fn () => $this->repo->inspect($sha));
        } catch (InstallerException $e) {
            $data = ['passed' => false, 'package_sha256' => $sha, 'build_id' => $build ? (string) $build->id : null, 'gates' => ['G0' => ['status' => 'fail', 'count' => 1]], 'error' => $e->getMessage()];

            return $this->done($ctx, 'SUCCEEDED', ['outcome' => 'succeeded'] + $data + ['detail' => ['G0' => ['status' => 'fail', 'items' => [['level' => 'error', 'code' => $e->errorCode, 'msg' => $e->getMessage()]]]]], 'verify.done', [], $data);
        }
        $pkg = $read['package'];
        $prev = null;
        if (! empty($p['previous_sha256']) && $this->repo->exists((string) $p['previous_sha256'])) {
            $prev = $this->repo->read((string) $p['previous_sha256'], false)['package'];
        }
        $srcCompany = $build ? (int) $build->source_company_id : 0;
        $keys = $build ? (json_decode((string) $build->keys_json, true) ?: []) : [];
        $sys = isset($keys['sys']) ? [(int) substr((string) $keys['sys'], 4)] : [];
        $res = $this->step($ctx, 'gates', fn () => app(ReviewGates::class)->run($pkg, null, null, $srcCompany, $sys, (array) ($p['extra_needles'] ?? []), $prev));
        if ($build !== null) {
            $rep = json_decode((string) $build->report_json, true) ?: [];
            $rep['verify'] = ['task_id' => (string) $ctx->task->id, 'gates' => $res['gates'], 'version_lint' => $res['version_lint'], 'at' => now()->toIso8601String()];
            DB::table('pkg_builds')->where('id', $build->id)->update(['report_json' => json_encode($rep, JSON_UNESCAPED_UNICODE), 'updated_at' => now()]);
        }
        $data = ['passed' => $res['passed'], 'package_sha256' => $sha, 'build_id' => $build ? (string) $build->id : null, 'content_hash' => $res['content_hash'],
            'kind' => $pkg->kind(), 'version' => (string) ($pkg->manifest['package']['version'] ?? ''), 'signed' => (bool) $read['signed'],
            'gates' => array_map(static fn ($g) => ['status' => $g['status'], 'count' => count($g['items'])], $res['gates']), 'fingerprint' => $res['fingerprint'],
            'departments' => array_map(static fn ($d) => ['key' => $d['key'], 'name' => $d['name']], (array) ($pkg->manifest['departments'] ?? []))];
        $ctx->log('机审'.($res['passed'] ? '通过' : '不通过').'：'.implode('，', array_map(static fn ($k, $g) => $k.'='.$g['status'], array_keys($res['gates']), $res['gates'])), $res['passed'] ? 'info' : 'warn', 'done');

        return $this->done($ctx, 'SUCCEEDED', ['outcome' => 'succeeded'] + $data + ['detail' => $res['gates'], 'version_lint' => $res['version_lint']], 'verify.done', [], $data);
    }
}
