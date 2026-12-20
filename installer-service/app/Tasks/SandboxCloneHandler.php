<?php

namespace App\Tasks;

use App\Support\InstallerException;
use Jdy2\TenantKit\Clone\SandboxCloner;
use Jdy2\TenantKit\Snapshot\SnapshotVerifier;

/**
 * sandbox_clone（P5 §3.3）：授权 → ID 保真克隆 → 回环校验（两边导出逐对象比哈希，不等则失败，R1）→ 存基线包。
 * payload: {origin_company_id, sandbox_company_id, system_ids[], reference_only_system_ids[]?, with_sample_data?}
 * 新建系统类委托 system_ids 为空：只做组织镜像（+ 引用到的外部系统只读克隆）。
 * W1：克隆后把打印模板引用的 oss 图片复制进沙箱企业并改写引用（OssCopier）；回环比对与基线包按映射换回生产 id 读。
 */
final class SandboxCloneHandler extends BaseHandler implements WritesCompany
{
    /** 只写沙箱库（生产只读）：企业锁锁沙箱企业 */
    public function writeCompanyId(array $payload): int
    {
        return (int) ($payload['sandbox_company_id'] ?? 0);
    }

    public function validate(array $p): array
    {
        $origin = $this->requireInt($p, 'origin_company_id');
        $sandbox = $this->requireInt($p, 'sandbox_company_id');
        if ($origin === $sandbox) {
            throw new InstallerException('VALIDATION_FAILED', '沙箱企业不能是客户企业本身', 422);
        }

        return [
            'origin_company_id' => $origin,
            'sandbox_company_id' => $sandbox,
            'system_ids' => $this->ids($p['system_ids'] ?? []),
            'reference_only_system_ids' => $this->ids($p['reference_only_system_ids'] ?? []),
            'with_sample_data' => (bool) ($p['with_sample_data'] ?? false),
            'operator_user_id' => (int) ($p['operator_user_id'] ?? 0),
        ];
    }

    public function handle(TaskContext $ctx): array
    {
        $p = $ctx->task->payload;
        $origin = (int) $p['origin_company_id'];
        $sandbox = (int) $p['sandbox_company_id'];
        $systems = $p['system_ids'];

        $ctx->progress(5, '授权沙箱租户库读写');
        $this->grant->grant($sandbox);
        $this->tenants->forget($sandbox);

        // 引用到的外部系统（select_data / 联动 / 看板指向 S 之外）自动加进只读克隆
        $ro = $p['reference_only_system_ids'];
        if ($systems !== []) {
            $probe = $this->reader($origin)->read($systems);
            foreach ($probe->objects as $o) {
                foreach ((new \Jdy2\TenantKit\Refs\RefRegistry())->refsIn($o['data']) as $ref) {
                    if (str_starts_with($ref, 'sys:') && ! in_array((int) substr($ref, 4), $systems, true)) {
                        $ro[] = (int) substr($ref, 4);
                    }
                }
            }
        }
        $ro = array_values(array_diff($this->ids($ro), $systems));
        if ($ro !== []) {
            $ctx->log('只读引用的外部系统：'.implode('、', $ro));
        }

        $ctx->progress(15, '克隆系统结构（原 id）');
        $cloner = new SandboxCloner(
            $this->tenants->db($origin), $this->tenants->db($sandbox),
            $this->tenants->docs($origin), $this->tenants->docs($sandbox),
            $sandbox, $this->tenants->names(),
            fn (string $m) => $ctx->log($m, 'info', 'clone'),
        );
        $stats = $cloner->clone($systems, $ro);
        if ($p['with_sample_data']) {
            $ctx->log('样例数据克隆一期未实现（P5 §3.3 第 9 步），已跳过；企业可在沙箱里手工试填', 'warning');
        }

        $all = array_values(array_unique(array_merge($systems, $ro)));
        $ctx->progress(60, '复制打印模板引用的图片');
        $oss = $this->ossCopier->copyForClone($origin, $sandbox, (int) ($p['operator_user_id'] ?? 0), $this->tenants->db($sandbox), $this->tenants->docs($sandbox), $this->tenants->names(), $all,
            fn (string $m, string $level = 'info') => $ctx->log($m, $level, 'oss'));
        if ($oss['refs'] > 0) {
            $ctx->log('打印模板引用图片 '.$oss['refs'].' 处，复制 '.$oss['copied'].' 个'.($oss['failed'] !== [] ? '，失败 '.count($oss['failed']).' 个' : ''));
        }

        $ctx->progress(70, '回环校验：沙箱导出与生产导出逐对象比对');
        $prod = $this->reader($origin)->read($all, ['company' => 'origin']);
        $base = $this->sandboxReader($sandbox)->read($all, ['company' => 'sandbox', 'sandbox_company_id' => $sandbox, 'origin_company_id' => $origin, 'reference_only_system_ids' => $ro]);
        $mm = (new SnapshotVerifier())->mismatches($prod, $base, [], true);
        if ($mm !== []) {
            $ctx->log('克隆后有 '.count($mm).' 个对象与生产不一致：'.implode('、', array_slice(array_column($mm, 'key'), 0, 10)), 'error');

            return ['FAILED', ['error' => 'CLONE_MISMATCH', 'mismatches' => array_slice($mm, 0, 50)]];
        }

        $ctx->progress(90, '保存基线包');
        $saved = $this->packages->save((int) $ctx->task->id, 'base', $base);
        $ctx->log('克隆完成：'.count($base->objects).' 个对象全部一致（'.substr($saved['hash'], 7, 16).'）');

        return ['SUCCEEDED', [
            'base_package' => $saved,
            // 生产指纹 = 基线包每个对象的哈希；发布前用同一读出器比对即得冲突（P5 §3.3 第 10 步）
            'base_fingerprint' => $prod->hashes(),
            'system_ids' => $systems,
            'reference_only_system_ids' => $ro,
            'stats' => ['tables' => $stats['tables'], 'documents' => $stats['documents']],
            'sample_data' => $p['with_sample_data'] ? 'NOT_SUPPORTED' : 'OFF',
            'oss' => ['refs' => $oss['refs'], 'copied' => $oss['copied'], 'failed' => array_slice($oss['failed'], 0, 20)],
        ]];
    }
}
