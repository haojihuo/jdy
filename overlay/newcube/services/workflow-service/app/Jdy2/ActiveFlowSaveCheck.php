<?php

namespace App\Jdy2;

use Illuminate\Support\Facades\DB;

/**
 * jdy2 overlay 新增文件（S06-5）：往一个已有版本里保存流程。由 ApprovalFlowService 使用，
 * 补丁 99z-xe-approval 把原来那句 update 换成 jdy2SaveInto()。
 *
 *   - 锁住这一行再看状态：和「启用」同时点时，不会趁刚启用那一下把空流程写进去；
 *   - 版本号得真是这个栏目的：网关按 column_id 判搭建范围，不能拿自己的栏目去改别人的版本；
 *   - 版本正在启用：新提交的单据马上就用它，所以按启用那一套检查，不合格不保存。
 *     设计中、历史版本照旧随便存，启用时再查。
 */
trait ActiveFlowSaveCheck
{
    /** @param  array<string, mixed>  $payload */
    private function jdy2SaveInto(string $conn, string $table, int $systemId, int $columnId, int $id, array $payload): void
    {
        DB::connection($conn)->transaction(function () use ($conn, $table, $systemId, $columnId, $id, $payload): void {
            $row = DB::connection($conn)->table($table)->where('system_id', $systemId)->where('id', $id)->lockForUpdate()->first();
            if (! $row || (int) $row->column_id !== $columnId) {
                throw new \InvalidArgumentException('这个流程版本不存在，或者不是这张表单的，请刷新后重试');
            }
            if ((string) $row->status === self::STATUS_ACTIVE) {
                try {
                    $this->assertPublishable((object) ['flow_json' => $payload['flow_json']]);
                } catch (\InvalidArgumentException $e) {
                    throw new \InvalidArgumentException('这个版本正在启用，不能这样保存（'.preg_replace('/^无法启用：/u', '', $e->getMessage()).'）。请点「新增版本」复制一份，改好以后再启用');
                }
            }
            DB::connection($conn)->table($table)->where('id', $id)->update($payload);
        });
    }
}
