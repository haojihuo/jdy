<?php

namespace Tests\Support;

use App\Tasks\TaskContext;
use App\Tasks\TaskHandler;

/** 工作进程测试用：payload.mode = ok | throw | partial-then-throw */
final class FakeHandler implements TaskHandler
{
    public static array $recovered = [];

    public function validate(array $payload): array
    {
        return $payload;
    }

    public function handle(TaskContext $ctx): array
    {
        $mode = $ctx->task->payload['mode'] ?? 'ok';
        $ctx->log('step 1');
        $ctx->progress(50, 'half');
        if ($mode === 'throw') {
            $ctx->saveJournal([['op' => 'x']]);
            throw new \RuntimeException('boom');
        }

        return ['SUCCEEDED', ['done' => true]];
    }

    public function recover(TaskContext $ctx): array
    {
        self::$recovered[] = (int) $ctx->task->id;

        return ['COMPENSATED', ['error' => 'RECOVERED', 'journal' => count($ctx->task->journal())]];
    }
}
