<?php

namespace App\Services\Flow;

/**
 * Published flows with a saved draft must not materialize until the next successful publish.
 * Publish itself does not call this guard.
 */
final class UnpublishedFlowRunGuard
{
    public const CODE = 'FLOW_HAS_UNPUBLISHED_CHANGES';

    public const MESSAGE = "\u{5f53}\u{524d}\u{6d41}\u{7a0b}\u{5b58}\u{5728}\u{672a}\u{53d1}\u{5e03}\u{4fee}\u{6539}\u{ff0c}\u{8bf7}\u{5148}\u{53d1}\u{5e03}\u{6700}\u{65b0}\u{6d41}\u{7a0b}\u{540e}\u{518d}\u{66f4}\u{65b0}\u{6570}\u{636e}\u{3002}";

    public static function isBlocked(int $publishStatus, int $hasUnpublishedChanges): bool
    {
        return $publishStatus === 1 && $hasUnpublishedChanges === 1;
    }

    /**
     * Flag stored on draft save. Never-published flows stay unmarked.
     */
    public static function flagAfterDraftSave(int $publishStatus): int
    {
        return $publishStatus === 1 ? 1 : 0;
    }
}
