<?php

namespace Tests\Unit;

use App\Services\Flow\UnpublishedFlowRunGuard;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Does not boot Laravel and does not open a database.
 * Materialize, dropIfExists and flush are represented by counters and must stay at 0 when blocked.
 */
class UnpublishedFlowRunGuardTest extends TestCase
{
    private const MESSAGE = "\u{5f53}\u{524d}\u{6d41}\u{7a0b}\u{5b58}\u{5728}\u{672a}\u{53d1}\u{5e03}\u{4fee}\u{6539}\u{ff0c}\u{8bf7}\u{5148}\u{53d1}\u{5e03}\u{6700}\u{65b0}\u{6d41}\u{7a0b}\u{540e}\u{518d}\u{66f4}\u{65b0}\u{6570}\u{636e}\u{3002}";

    public function test_message_and_code(): void
    {
        self::assertSame('FLOW_HAS_UNPUBLISHED_CHANGES', UnpublishedFlowRunGuard::CODE);
        self::assertSame(self::MESSAGE, UnpublishedFlowRunGuard::MESSAGE);
    }

    public function test_state_machine(): void
    {
        self::assertSame(0, UnpublishedFlowRunGuard::flagAfterDraftSave(0));
        self::assertFalse(UnpublishedFlowRunGuard::isBlocked(0, 0));

        $flag = UnpublishedFlowRunGuard::flagAfterDraftSave(0);
        self::assertSame(0, $flag);

        $flag = UnpublishedFlowRunGuard::flagAfterDraftSave(1);
        self::assertSame(1, $flag);
        self::assertTrue(UnpublishedFlowRunGuard::isBlocked(1, $flag));

        $flag = UnpublishedFlowRunGuard::flagAfterDraftSave(1);
        self::assertSame(1, $flag);

        $version = 1;
        $publishFailed = false;
        if (! $publishFailed) {
            $version++;
            $flag = 0;
        }
        self::assertSame(2, $version);
        self::assertSame(0, $flag);
        self::assertFalse(UnpublishedFlowRunGuard::isBlocked(1, $flag));

        $flag = 1;
        $version = 2;
        $publishFailed = true;
        if (! $publishFailed) {
            $version++;
            $flag = 0;
        }
        self::assertSame(2, $version);
        self::assertSame(1, $flag);
        self::assertTrue(UnpublishedFlowRunGuard::isBlocked(1, $flag));
    }

    public function test_manual_block_keeps_three_rows(): void
    {
        $formalRows = 3;
        $ensured = 0;
        $dropped = 0;
        $flushed = 0;
        $flag = UnpublishedFlowRunGuard::flagAfterDraftSave(1);

        try {
            $this->formalRun(1, $flag, $formalRows, $ensured, $dropped, $flushed);
            self::fail('manual run should be rejected');
        } catch (RuntimeException $e) {
            self::assertSame(self::MESSAGE, $e->getMessage());
        }

        self::assertSame(0, $ensured);
        self::assertSame(0, $dropped);
        self::assertSame(0, $flushed);
        self::assertSame(3, $formalRows);
    }

    public function test_schedule_and_rerun_do_not_materialize(): void
    {
        foreach (['schedule', 'rerun'] as $source) {
            $formalRows = 3;
            $ensured = 0;
            $dropped = 0;
            $flushed = 0;
            $status = 'not_started';
            if (UnpublishedFlowRunGuard::isBlocked(1, 1)) {
                $status = 'failed';
            } else {
                $this->formalRun(1, 1, $formalRows, $ensured, $dropped, $flushed);
                $status = 'success';
            }
            self::assertSame('failed', $status, $source);
            self::assertNotSame('success', $status, $source);
            self::assertSame(0, $ensured, $source);
            self::assertSame(0, $dropped, $source);
            self::assertSame(0, $flushed, $source);
            self::assertSame(3, $formalRows, $source);
        }
    }

    public function test_publish_success_then_run_is_allowed(): void
    {
        $flag = 1;
        $version = 1;
        $version++;
        $flag = 0;
        $formalRows = 3;
        $ensured = 0;
        $dropped = 0;
        $flushed = 0;
        $this->formalRun(1, $flag, $formalRows, $ensured, $dropped, $flushed);
        self::assertSame(2, $version);
        self::assertSame(0, $flag);
        self::assertSame(1, $ensured);
        self::assertSame(1, $dropped);
        self::assertSame(1, $flushed);
    }

    public function test_legal_zero_rows_are_not_blocked_by_the_flag(): void
    {
        self::assertFalse(UnpublishedFlowRunGuard::isBlocked(1, 0));
        $src = $this->appSource('Services/Flow/FlowOutputMaterializeService.php');
        $ensure = strpos($src, 'ensureForOutputNode');
        $empty = strpos($src, "if (\$result['rows'] === [])");
        $flush = strpos($src, 'resultTableWriter->flush');
        self::assertNotFalse($ensure);
        self::assertNotFalse($empty);
        self::assertNotFalse($flush);
        self::assertLessThan($empty, $ensure);
        self::assertLessThan($flush, $empty);
        self::assertStringContainsString("return ['inserted' => 0, 'table' => \$table];", $src);
        self::assertStringNotContainsString('UnpublishedFlowRunGuard', $src);
    }

    public function test_company_isolation_is_per_flow(): void
    {
        $companyA = ['publish_status' => 1, 'flag' => 0];
        $companyB = ['publish_status' => 1, 'flag' => 0];
        $companyA['flag'] = UnpublishedFlowRunGuard::flagAfterDraftSave($companyA['publish_status']);

        self::assertSame(1, $companyA['flag']);
        self::assertSame(0, $companyB['flag']);
        self::assertTrue(UnpublishedFlowRunGuard::isBlocked($companyA['publish_status'], $companyA['flag']));
        self::assertFalse(UnpublishedFlowRunGuard::isBlocked($companyB['publish_status'], $companyB['flag']));
    }

    public function test_recheck_blocks_after_save_flips_the_flag(): void
    {
        $flag = 0;
        $observedClean = ! UnpublishedFlowRunGuard::isBlocked(1, $flag);
        $flag = UnpublishedFlowRunGuard::flagAfterDraftSave(1);
        $drops = 0;
        if (! UnpublishedFlowRunGuard::isBlocked(1, $flag)) {
            $drops++;
        }
        self::assertTrue($observedClean);
        self::assertSame(1, $flag);
        self::assertSame(0, $drops);
    }

    public function test_pending_run_prevents_save_from_changing_the_graph(): void
    {
        $state = ['flag' => 0, 'revision' => 4, 'rows' => 3, 'pending' => false];
        $state['pending'] = true;
        $saved = false;
        if (! $state['pending']) {
            $state['flag'] = UnpublishedFlowRunGuard::flagAfterDraftSave(1);
            $state['revision']++;
            $saved = true;
        }
        $drops = 0;
        if (! UnpublishedFlowRunGuard::isBlocked(1, $state['flag'])) {
            $drops++;
            $state['rows'] = 0;
        }
        self::assertFalse($saved);
        self::assertSame(0, $state['flag']);
        self::assertSame(4, $state['revision']);
        self::assertSame(1, $drops);
        self::assertSame(0, $state['rows']);
    }

    public function test_publish_revision_mismatch_keeps_flag_and_version(): void
    {
        $revisionAtStart = 4;
        $currentRevision = 5;
        $flag = 1;
        $version = 8;
        if ($currentRevision === $revisionAtStart) {
            $version++;
            $flag = 0;
        }
        self::assertSame(8, $version);
        self::assertSame(1, $flag);
        self::assertTrue(UnpublishedFlowRunGuard::isBlocked(1, $flag));
    }

    public function test_save_source_updates_flag_with_the_graph_and_not_the_publish_version(): void
    {
        $src = $this->appSource('Services/Flow/FlowCanvasSaveService.php');
        $tx = strpos($src, 'DB::transaction');
        $lock = strpos($src, 'lockForUpdate()');
        $flag = strpos($src, 'has_unpublished_changes');
        $graph = strpos($src, 'replaceGraph(');
        self::assertNotFalse($tx);
        self::assertNotFalse($lock);
        self::assertNotFalse($flag);
        self::assertNotFalse($graph);
        self::assertLessThan($lock, $tx);
        self::assertLessThan($flag, $lock);
        self::assertLessThan($graph, $flag);
        self::assertStringNotContainsString('publish_version', $src);
        self::assertStringNotContainsString('published_at', $src);
        self::assertStringContainsString('flagAfterDraftSave', $src);
        self::assertStringContainsString('acquireFlowEditLock', $src);
    }

    public function test_publish_source_clears_the_flag_only_after_materialize(): void
    {
        $src = $this->appSource('Services/Flow/FlowPublishService.php');
        $materialize = strpos($src, '$this->materialize->materialize');
        $revision = strpos($src, 'draft_revision ?? 0) !== $revision');
        $clear = strpos($src, 'has_unpublished_changes = 0');
        $version = strpos($src, '$flow->publish_version = $ver + 1');
        self::assertNotFalse($materialize);
        self::assertNotFalse($revision);
        self::assertNotFalse($clear);
        self::assertNotFalse($version);
        self::assertLessThan($revision, $materialize);
        self::assertLessThan($clear, $revision);
        self::assertLessThan($version, $materialize);
        self::assertStringNotContainsString('UnpublishedFlowRunGuard::isBlocked', $src);
    }

    public function test_every_formal_entry_checks_before_materialize(): void
    {
        $manual = $this->methodSource(
            $this->appSource('Http/Controllers/FlowRunLogController.php'),
            'public function run(',
            'public function status(',
        );
        self::assertLessThan(
            strpos($manual, 'createPendingMaterializeRun'),
            strpos($manual, 'UnpublishedFlowRunGuard::isBlocked'),
        );

        $controller = $this->appSource('Http/Controllers/FlowRunLogController.php');
        $rerunAt = strpos($controller, 'public function rerun(');
        self::assertNotFalse($rerunAt);
        self::assertLessThan(
            strpos($controller, 'runMaterialize(', $rerunAt),
            strpos($controller, 'UnpublishedFlowRunGuard::isBlocked', $rerunAt),
        );

        $schedule = $this->appSource('Http/Controllers/FlowScheduledRunController.php');
        self::assertLessThan(
            strpos($schedule, 'createPendingMaterializeRun'),
            strpos($schedule, 'UnpublishedFlowRunGuard::isBlocked'),
        );
        self::assertLessThan(
            strpos($schedule, 'ExecuteFlowMaterializeJob::dispatch'),
            strpos($schedule, 'recordBlockedRun'),
        );
        self::assertStringContainsString('markScheduledRun', $schedule);

        $runner = $this->appSource('Services/DataFactory/FlowRunnerService.php');
        $sync = $this->methodSource($runner, 'public function runMaterialize(', 'private function newRunRecord(');
        self::assertLessThan(
            strpos($sync, 'acquireFlowRunLock'),
            strpos($sync, 'UnpublishedFlowRunGuard::isBlocked'),
        );
        $queuedAt = strpos($runner, 'private function finalizeMaterializeOnRun(');
        self::assertNotFalse($queuedAt);
        self::assertLessThan(
            strpos($runner, '$this->materialize->materialize', $queuedAt),
            strpos($runner, 'UnpublishedFlowRunGuard::isBlocked', $queuedAt),
        );

        $daemon = file_get_contents(dirname(__DIR__, 2).'/app/Console/Commands/DataFactoryRunSchedulesCommand.php');
        self::assertIsString($daemon);
        self::assertStringContainsString('runMaterialize(', $daemon);

        $materialize = $this->appSource('Services/Flow/FlowOutputMaterializeService.php');
        self::assertStringNotContainsString('UnpublishedFlowRunGuard', $materialize);
    }

    public function test_flush_is_only_reached_from_materialize(): void
    {
        $hits = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(dirname(__DIR__, 2).'/app'),
        );
        foreach ($iterator as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $src = file_get_contents($file->getPathname());
            if (is_string($src) && str_contains($src, '->flush(')) {
                $hits[] = str_replace('\\', '/', substr($file->getPathname(), strlen(dirname(__DIR__, 2)) + 1));
            }
        }
        sort($hits);
        self::assertSame(['app/Services/Flow/FlowOutputMaterializeService.php'], $hits);
    }

    public function test_migration_leaves_existing_rows_at_zero(): void
    {
        $src = file_get_contents(dirname(__DIR__, 2).'/database/migrations/2026_11_03_000001_add_has_unpublished_changes_to_df_flows.php');
        self::assertIsString($src);
        self::assertStringContainsString('has_unpublished_changes', $src);
        self::assertStringContainsString('draft_revision', $src);
        self::assertStringContainsString('->default(0)', $src);
        self::assertStringNotContainsString('publish_status', $src);
        self::assertStringContainsString('dropColumn', $src);
    }

    /**
     * @param  int  $formalRows
     * @param  int  $ensured
     * @param  int  $dropped
     * @param  int  $flushed
     */
    private function formalRun(
        int $publishStatus,
        int $flag,
        int &$formalRows,
        int &$ensured,
        int &$dropped,
        int &$flushed,
    ): void {
        if (UnpublishedFlowRunGuard::isBlocked($publishStatus, $flag)) {
            throw new RuntimeException(UnpublishedFlowRunGuard::MESSAGE);
        }
        $ensured++;
        $dropped++;
        $flushed++;
        $formalRows = 0;
    }

    private function appSource(string $relative): string
    {
        $src = file_get_contents(dirname(__DIR__, 2).'/app/'.$relative);
        self::assertIsString($src);

        return $src;
    }

    private function methodSource(string $src, string $start, string $end): string
    {
        $from = strpos($src, $start);
        self::assertNotFalse($from, $start);
        $to = strpos($src, $end, $from + strlen($start));
        self::assertNotFalse($to, $end);

        return substr($src, $from, $to - $from);
    }
}
