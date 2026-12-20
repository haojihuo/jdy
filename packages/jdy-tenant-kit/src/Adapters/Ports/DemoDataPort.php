<?php

namespace Jdy2\TenantKit\Adapters\Ports;

/**
 * 示例数据（二批）：读 forms 实例分页；写 forms 实例（E6 同一组内部口，MG 交付）。
 * 只允许平台或伙伴自己合成的数据，**不得来自客户**（M3 §3.5）—— 由导出向导和人审保证，kit 再扫一遍个人信息。
 */
interface DemoDataPort
{
    /** @return list<array{root_values: array<string, mixed>, subform_values?: array<string, mixed>}> */
    public function listInstances(int $systemId, int $columnId, int $limit): array;

    /** @return string mongo_instance_id */
    public function createInstance(int $systemId, int $columnId, int $definitionId, array $rootValues, array $subformValues): string;

    public function deleteInstance(int $systemId, int $columnId, string $mongoInstanceId): void;
}
