<?php

namespace App\Domain\Workflow\Runtime;

use InvalidArgumentException;

/**
 * 手写签名：节点上开没开、是否必填，以及这次操作最终落库哪张签名。
 *
 * 必填对本节点的所有操作一视同仁（同意、拒绝、退回、转交、加签）；按操作分别必填是二期。
 * 节点没开签名时即便前端传了也不收，免得配置关掉之后轨迹上还冒出签名。
 */
final class ApprovalSignaturePolicy
{
    /**
     * @param  array<string, mixed>|null  $node  快照里的审批节点
     * @return array{enabled: bool, required: bool}
     */
    public function configOf(?array $node): array
    {
        $raw = is_array($node['signature'] ?? null) ? $node['signature'] : [];
        $enabled = ($raw['enabled'] ?? false) === true;

        return [
            'enabled' => $enabled,
            'required' => $enabled && ($raw['required'] ?? false) === true,
        ];
    }

    /**
     * 这次操作要记下的签名文件 id；不需要记时返回 null。
     *
     * @param  array<string, mixed>|null  $node
     *
     * @throws InvalidArgumentException 节点要求必签而没有签名
     */
    public function resolve(?array $node, int $signatureFileId): ?int
    {
        $config = $this->configOf($node);
        if (! $config['enabled']) {
            return null;
        }
        if ($signatureFileId > 0) {
            return $signatureFileId;
        }
        if ($config['required']) {
            throw new InvalidArgumentException('请先手写签名');
        }

        return null;
    }
}
