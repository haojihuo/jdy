<?php

namespace App\Market\Tasks;

use App\Market\Ports\PortContext;
use App\Market\Services\Installations;
use App\Market\Services\ReviewGates;
use App\Market\Support\DefinitionColumns;
use App\Market\Support\DeptPlaceholders;
use App\Support\InstallerException;
use App\Tasks\TaskContext;
use Illuminate\Support\Facades\DB;
use Jdy2\TenantKit\Archive\Jdpkg;
use Jdy2\TenantKit\Inventory\InventoryBuilder;
use Jdy2\TenantKit\Portable\ExportScope;
use Jdy2\TenantKit\Portable\Portabilizer;

/**
 * package_export（review 通道，只读源企业）：读 → 可移植化（publish）→ 部门占位 → G1–G4 + 版本 lint + 指纹 → 打包（草稿，未签名）→ pkg_builds。
 * payload：
 *   company_id（源企业；沙箱作品 = 沙箱企业）, system_id, kind（system | template.form | template.approval | template.print | template.dataflow | ai_tool）,
 *   anchor（模板类：col:<栏目 id>）, package {id=product_code, name, version, publisher{partner_id, name}, ...manifest.package 其余字段},
 *   roles [{key, name, members:[成员 id]}], dept_names {源部门 id: {name, hint}}, requires, migrations, adapter_options,
 *   source_kind own|sandbox_work|platform, source_ref, extra_needles {numbers, strings, partner_floor}, operator_id
 * 托管安装来的系统不许导出（M3 §6.2 托管禁止导出 → 403 MANAGED_EXPORT_FORBIDDEN）。
 * 上一版：同 product_code 最近一次 OK 的构建，沿用它的业务键（keys_json），并做版本 lint。
 * 事件 build.done，data {build_id, status OK|BLOCKED, package_sha256, content_hash, kind, version, gates 摘要, departments, fingerprint, inventory, manifest}。
 */
final class PackageExportHandler extends MarketHandler
{
    public function writeCompanyId(array $payload): int
    {
        return 0;
    }

    public function validate(array $payload): array
    {
        $this->requireInt($payload, 'company_id');
        $kind = (string) ($payload['kind'] ?? 'system');
        if ($kind !== 'ai_tool') {
            $this->requireInt($payload, 'system_id');
        }
        if (in_array($kind, ['template.approval', 'template.print', 'template.dataflow'], true) && ! preg_match('/^col:\d+$/', (string) ($payload['anchor'] ?? ''))) {
            throw new InstallerException('VALIDATION_FAILED', '模板要指定锚点表单 anchor=col:<id>', 422, ['errors' => ['anchor' => ['col:<id>']]]);
        }
        // 市场那边还没有「选哪个小工具」这一步，单独上架打出来的是空包，买到的人什么都装不上
        if ($kind === 'ai_tool' && array_filter((array) ($payload['adapter_options']['ai_tools'] ?? []), static fn ($id): bool => (int) $id > 0) === []) {
            throw new InstallerException('TOOL_NOT_SELECTED', '现在还不能单独上架一个小工具，请把它挂到表单上，跟着系统一起上架', 422);
        }
        if (! preg_match('/^[A-Za-z0-9_.-]{1,128}$/', (string) ($payload['package']['id'] ?? ''))) {
            throw new InstallerException('VALIDATION_FAILED', '缺少商品编码 package.id', 422, ['errors' => ['package.id' => ['必填']]]);
        }
        $payload['kind'] = $kind;

        return $payload;
    }

    public function handle(TaskContext $ctx): array
    {
        $this->guardOrigin($ctx);
        $p = (array) $ctx->task->payload;
        $company = (int) $p['company_id'];
        $sys = (int) ($p['system_id'] ?? 0);
        $kind = (string) $p['kind'];
        $code = (string) $p['package']['id'];
        if ($sys > 0 && DB::table('ins_installations')->where('company_id', $company)->where('system_id', $sys)->where('mode', 'MANAGED')->whereIn('status', Installations::LIVE)->exists()) {
            throw new InstallerException('MANAGED_EXPORT_FORBIDDEN', '托管安装的系统不能导出上架', 403);
        }
        $gates = app(ReviewGates::class);
        $prevBuild = $gates->previousBuild($code, (int) $ctx->task->id);
        $prevKeys = $prevBuild ? (json_decode((string) $prevBuild->keys_json, true) ?: []) : [];
        $prevPkg = null;
        if ($prevBuild && $prevBuild->blob_sha256 && $this->repo->exists((string) $prevBuild->blob_sha256)) {
            try {
                $prevPkg = $this->repo->read((string) $prevBuild->blob_sha256, false)['package'];
            } catch (\Throwable) {
                $prevPkg = null;
            }
        }
        $buildId = (int) DB::table('pkg_builds')->insertGetId(['task_id' => $ctx->task->id, 'source_company_id' => $company, 'source_kind' => mb_substr((string) ($p['source_kind'] ?? 'own'), 0, 16),
            'source_ref' => isset($p['source_ref']) ? mb_substr((string) $p['source_ref'], 0, 128) : null, 'product_code' => $code, 'version' => (string) ($p['package']['version'] ?? ''),
            'kind' => $kind, 'status' => 'BUILDING', 'created_at' => now(), 'updated_at' => now()]);
        $this->setExt($ctx, ['child_key' => 'build:'.$buildId]);

        $ctx->progress(10, '读取源系统');
        $logical = $this->step($ctx, 'read', fn () => $this->reader($company)->read($sys > 0 ? [$sys] : []));
        $pc = new PortContext($company, (int) ($p['operator_id'] ?? 0), (int) $ctx->task->id);
        $opt = ['kind' => $kind, 'package' => (array) $p['package'], 'roles' => (array) ($p['roles'] ?? []), 'previous_keys' => $prevKeys,
            'requires' => (array) ($p['requires'] ?? []), 'migrations' => (array) ($p['migrations'] ?? []), 'adapter_options' => (array) ($p['adapter_options'] ?? [])]
            + (isset($p['anchor']) ? ['anchor' => (string) $p['anchor']] : [])
            // K1：适配器原始数据里的 definition_id（单据转换规则的 source/target_definition_id）要能换成所在栏目的表单引用，
            // 不传时一律报 UNRESOLVED_DEF_REF / EXTERNAL_REF，带单据转换规则的系统都打不了包
            + ['definition_column' => DefinitionColumns::resolver($this->tenants, $company)];
        $ctx->progress(30, '可移植化');
        $ex = $this->step($ctx, 'portabilize', fn () => (new Portabilizer($this->ports->assets($pc)))->export($logical, $opt + ['mode' => ExportScope::PUBLISH], $this->ports->registry($pc)->all()));
        $pkg = $ex['package'];
        /** @var \Jdy2\TenantKit\Portable\Report $report */
        $report = $ex['report'];

        // 部门占位：publish 清掉的部门，从 mirror 导出里按 (对象, 路径) 取回原 id → dept:dN
        $depts = ['departments' => [], 'slots' => [], 'source' => []];
        if ($report->ofCode('DEPARTMENT_CLEARED') !== []) {
            $mirror = $this->step($ctx, 'departments', fn () => (new Portabilizer($this->ports->assets($pc)))->export($logical, $opt + ['mode' => ExportScope::MIRROR], $this->ports->registry($pc, true)->all())['package']);
            $src = DeptPlaceholders::companyDepartments($this->tenants->db($company));
            $depts = DeptPlaceholders::extract($pkg, $mirror, $report, $src, (array) ($p['dept_names'] ?? []));
            DeptPlaceholders::stamp($pkg, $depts);
            $ctx->log('部门占位 '.count($depts['departments']).' 个（安装时由企业绑定本企业部门）', 'info', 'departments');
        }

        $ctx->progress(60, '机审 G1–G4');
        $res = $this->step($ctx, 'gates', fn () => $gates->run($pkg, $logical, $report, $company, $sys > 0 ? [$sys] : [], (array) ($p['extra_needles'] ?? []), $prevPkg));
        $blocked = ! $res['passed'] || $report->hasErrors();
        $zip = Jdpkg::write($pkg);
        $sha = $this->repo->put($zip, ['kind' => $kind, 'content_hash' => $res['content_hash'], 'product_code' => $code, 'version' => (string) ($p['package']['version'] ?? ''), 'signed' => false]);
        $status = $blocked ? 'BLOCKED' : 'OK';
        $reportArr = ['export' => $report->toArray(), 'gates' => $res['gates'], 'version_lint' => $res['version_lint'], 'inventory' => $pkg->manifest['inventory'] ?? null,
            'departments' => $depts['departments'], 'previous_build_id' => $prevBuild?->id];
        DB::table('pkg_builds')->where('id', $buildId)->update(['blob_sha256' => $sha, 'content_hash' => $res['content_hash'], 'keys_json' => json_encode($pkg->keys, JSON_UNESCAPED_UNICODE),
            'report_json' => json_encode($reportArr, JSON_UNESCAPED_UNICODE), 'fingerprint_json' => json_encode($res['fingerprint']),
            'departments_json' => json_encode($depts['source'], JSON_UNESCAPED_UNICODE), 'status' => $status, 'updated_at' => now()]);
        $data = ['build_id' => (string) $buildId, 'status' => $status, 'package_sha256' => $sha, 'content_hash' => $res['content_hash'], 'kind' => $kind, 'product_code' => $code,
            'version' => (string) ($p['package']['version'] ?? ''), 'size' => strlen($zip), 'gates' => array_map(static fn ($g) => ['status' => $g['status'], 'count' => count($g['items'])], $res['gates']),
            'fingerprint' => $res['fingerprint'], 'departments' => array_map(static fn ($d) => ['key' => $d['key'], 'name' => $d['name']], $depts['departments']),
            'roles' => array_values(array_map(static fn ($r) => ['key' => $r['key'] ?? '', 'name' => $r['name'] ?? ''], (array) ($pkg->manifest['roles'] ?? []))),
            'source_ref' => $p['source_ref'] ?? null,
            // MKI（MB 建议）：直接带清单与清单摘要，market 不用再回调 packages/{sha}/inventory；形状同该接口（不含 objects）
            'inventory' => $pkg->inventory !== [] ? $pkg->inventory : ($pkg->manifest['inventory'] ?? (new InventoryBuilder())->build($pkg)),
            'manifest' => ['kind' => $kind, 'content_hash' => $res['content_hash'], 'package' => (array) ($pkg->manifest['package'] ?? []),
                'compat' => (array) ($pkg->manifest['compat'] ?? []), 'requires' => (array) ($pkg->manifest['requires'] ?? []),
                'roles' => array_values((array) ($pkg->manifest['roles'] ?? [])), 'departments' => array_values((array) ($pkg->manifest['departments'] ?? [])),
                'children' => (array) ($pkg->manifest['children'] ?? []), 'migrations' => (array) ($pkg->manifest['migrations'] ?? [])]];
        $ctx->log('打包完成：'.$status.'（'.substr($sha, 0, 12).'）', $blocked ? 'warn' : 'info', 'done');

        return $this->done($ctx, 'SUCCEEDED', ['outcome' => 'succeeded'] + $data, 'build.done', [], $data);
    }

    public function recover(TaskContext $ctx): array
    {
        DB::table('pkg_builds')->where('task_id', $ctx->task->id)->update(['status' => 'FAILED', 'updated_at' => now()]);

        return parent::recover($ctx);
    }
}
