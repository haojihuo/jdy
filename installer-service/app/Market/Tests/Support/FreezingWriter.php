<?php

namespace App\Market\Tests\Support;

use Jdy2\TenantKit\Merge\ProductionStateReader;
use Jdy2\TenantKit\Merge\ProductionWriter;
use Jdy2\TenantKit\Merge\UndoCapableWriter;
use Jdy2\TenantKit\Merge\WriteFailure;
use Jdy2\TenantKit\Store\Db;

/**
 * 企业服务对被冻结的人的规矩（FormPublishService、SysAppAccessService → MembershipFreezeGuard::assertNoneFrozen），都在动数据之前查：
 *  - 发布范围里点了名的人，有一位被冻结就整次拒绝；「只换看板、范围不动」是先读出来再原样写回去，所以老名单里有冻结的人也会被拒；
 *  - 名单里有人还不是系统的访问成员，要先整份重写访问成员，原来的访问成员里有冻结的人同样整次拒绝（AccessMembersWriter）。
 */
final class FreezingWriter implements ProductionStateReader, ProductionWriter, UndoCapableWriter
{
    /** @param  list<int>  $frozen */
    public function __construct(private readonly ProductionWriter&UndoCapableWriter&ProductionStateReader $w, private readonly Db $db, private readonly int $company, private readonly array $frozen, private readonly bool $known = true) {}

    /** 同 AccessMembersWriter::frozenMembers；$known=false = 问不到（或者查完才被冻结） */
    public function frozenMembers(int $app): ?array
    {
        $now = array_map('intval', array_column($this->db->select('SELECT iam_user_id FROM sys_app_access_member WHERE system_app_id = ? AND status = 1', [$app]), 'iam_user_id'));

        return $this->known ? array_map(static fn (int $id): string => '员工'.$id, array_combine($x = array_values(array_intersect($now, $this->frozen)), $x)) : null;
    }

    public function publishForm(int $app, int $column, ?array $scopes): void
    {
        $this->check($app, $column, $scopes, 'publish');
        $this->w->publishForm($app, $column, $scopes);
    }

    public function publishPage(int $app, int $column, int $definitionId, ?array $scopes): void
    {
        $this->check($app, $column, $scopes ?? $this->w->currentPublishScopes($app, $column), 'pages', $scopes !== null);
        $this->w->publishPage($app, $column, $definitionId, $scopes);
    }

    private function check(int $app, int $column, ?array $scopes, string $step, bool $members = true): void
    {
        $ids = [];
        foreach ($scopes ?? [] as $s) {
            $ids = ($s['member_scope'] ?? '') === 'custom' ? array_merge($ids, array_map('intval', (array) ($s['iam_user_ids'] ?? []))) : $ids;
        }
        if ($ids === []) {
            return;
        }
        if ($members) {
            $now = array_map('intval', array_column($this->db->select('SELECT iam_user_id FROM sys_app_access_member WHERE system_app_id = ? AND status = 1', [$app]), 'iam_user_id'));
            $missing = array_values(array_unique(array_diff($ids, $now)));
            if ($missing !== []) {
                if (array_intersect([...$now, ...$missing], $this->frozen) !== []) {
                    throw new WriteFailure('access_members', (string) $app, '补系统访问成员失败：成员已冻结，不能授予权限', 422);
                }
                foreach ($missing as $id) {
                    $this->db->insert('sys_app_access_member', ['company_id' => $this->company, 'system_app_id' => $app, 'iam_user_id' => $id, 'status' => 1]);
                }
            }
        }
        if (array_intersect($ids, $this->frozen) !== []) {
            throw new WriteFailure($step, (string) $column, '成员已冻结，不能授予权限', 422);
        }
    }

    public function createApp(string $name): int
    {
        return $this->w->createApp($name);
    }

    public function renameApp(int $app, string $name): void
    {
        $this->w->renameApp($app, $name);
    }

    public function deleteApp(int $app): void
    {
        $this->w->deleteApp($app);
    }

    public function countAppData(int $app): int
    {
        return $this->w->countAppData($app);
    }

    public function createColumn(int $app, string $nodeType, string $name, ?int $parentId, string $clientNodeId): int
    {
        return $this->w->createColumn($app, $nodeType, $name, $parentId, $clientNodeId);
    }

    public function renameColumn(int $app, int $column, string $name): void
    {
        $this->w->renameColumn($app, $column, $name);
    }

    public function moveColumn(int $app, int $column, ?int $parentId): void
    {
        $this->w->moveColumn($app, $column, $parentId);
    }

    public function deleteColumn(int $app, int $column): void
    {
        $this->w->deleteColumn($app, $column);
    }

    public function restoreColumn(int $app, int $column): void
    {
        $this->w->restoreColumn($app, $column);
    }

    public function countColumnData(int $app, int $column): int
    {
        return $this->w->countColumnData($app, $column);
    }

    public function createDefinition(int $app, int $column, array $schema): int
    {
        return $this->w->createDefinition($app, $column, $schema);
    }

    public function latestDefinitionId(int $app, int $column): ?int
    {
        return $this->w->latestDefinitionId($app, $column);
    }

    public function createApprovalFlow(int $app, int $column, array $flow): int
    {
        return $this->w->createApprovalFlow($app, $column, $flow);
    }

    public function createApprovalFlowVersion(int $app, int $column): int
    {
        return $this->w->createApprovalFlowVersion($app, $column);
    }

    public function saveApprovalFlow(int $app, int $column, int $flowId, array $flow): void
    {
        $this->w->saveApprovalFlow($app, $column, $flowId, $flow);
    }

    public function enableApprovalFlow(int $app, int $flowId): void
    {
        $this->w->enableApprovalFlow($app, $flowId);
    }

    public function activeApprovalFlowId(int $app, int $column): ?int
    {
        return $this->w->activeApprovalFlowId($app, $column);
    }

    public function createPrintTemplate(int $app, int $column, string $name, array $data): int
    {
        return $this->w->createPrintTemplate($app, $column, $name, $data);
    }

    public function updatePrintTemplate(int $app, int $templateId, string $name, array $data): void
    {
        $this->w->updatePrintTemplate($app, $templateId, $name, $data);
    }

    public function deletePrintTemplate(int $app, int $templateId): void
    {
        $this->w->deletePrintTemplate($app, $templateId);
    }

    public function createPageDefinition(int $app, int $column, string $kind, array $schema): int
    {
        return $this->w->createPageDefinition($app, $column, $kind, $schema);
    }

    public function publishedPageDefinitionId(int $app, int $column): ?int
    {
        return $this->w->publishedPageDefinitionId($app, $column);
    }

    public function deleteDefinition(int $app, int $column, int $definitionId): bool
    {
        return $this->w->deleteDefinition($app, $column, $definitionId);
    }

    public function restorePrintTemplate(int $app, int $templateId): void
    {
        $this->w->restorePrintTemplate($app, $templateId);
    }

    public function unpublishForm(int $app, int $column): void
    {
        $this->w->unpublishForm($app, $column);
    }

    public function currentPublishScopes(int $app, int $column): ?array
    {
        return $this->w->currentPublishScopes($app, $column);
    }
}
