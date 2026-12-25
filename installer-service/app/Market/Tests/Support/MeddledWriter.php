<?php

namespace App\Market\Tests\Support;

use Jdy2\TenantKit\Merge\ProductionStateReader;
use Jdy2\TenantKit\Merge\ProductionWriter;
use Jdy2\TenantKit\Merge\UndoCapableWriter;
use Jdy2\TenantKit\Merge\WriteFailure;
use Jdy2\TenantKit\Tests\Support\EmulatedWriter;

/** 升级用例专用：平时原样转给模拟写口；可以让第几次存表单出错、第几个栏目建好了但回应丢了、建栏目时给回一个已有的 */
final class MeddledWriter implements ProductionWriter, UndoCapableWriter, ProductionStateReader
{
    public int $failDefinition = 0;

    public string $failWith = '注入的故障';

    /** 存这个标题的表单时出错 */
    public string $failNamed = '';

    public int $loseReply = 0;

    public ?int $handBack = null;

    public int $made = 0;

    private int $defs = 0;

    public function __construct(private readonly EmulatedWriter $w) {}

    public function createColumn(int $app, string $nodeType, string $name, ?int $parentId, string $clientNodeId): int
    {
        if ($this->handBack !== null) {
            return $this->handBack;
        }
        $id = $this->w->createColumn($app, $nodeType, $name, $parentId, $clientNodeId);
        $this->made++;
        if ($this->loseReply > 0 && $this->made === $this->loseReply) {
            throw new WriteFailure('columns', $clientNodeId, '回应丢了');
        }

        return $id;
    }

    public function createDefinition(int $app, int $column, array $schema): int
    {
        if ($this->failDefinition > 0 && ++$this->defs === $this->failDefinition) {
            throw new WriteFailure('definitions', (string) $column, $this->failWith);
        }

        if ($this->failNamed !== '' && ($schema['formSchema']['title'] ?? '') === $this->failNamed) {
            throw new WriteFailure('definitions', (string) $column, $this->failWith);
        }

        return $this->w->createDefinition($app, $column, $schema);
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

    public function latestDefinitionId(int $app, int $column): ?int
    {
        return $this->w->latestDefinitionId($app, $column);
    }

    public function publishForm(int $app, int $column, ?array $scopes): void
    {
        $this->w->publishForm($app, $column, $scopes);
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

    public function createPageDefinition(int $app, int $column, string $kind, array $schema): int
    {
        return $this->w->createPageDefinition($app, $column, $kind, $schema);
    }

    public function publishPage(int $app, int $column, int $definitionId, ?array $scopes): void
    {
        $this->w->publishPage($app, $column, $definitionId, $scopes);
    }

    public function publishedPageDefinitionId(int $app, int $column): ?int
    {
        return $this->w->publishedPageDefinitionId($app, $column);
    }

    public function currentPublishScopes(int $app, int $column): ?array
    {
        return $this->w->currentPublishScopes($app, $column);
    }
}
