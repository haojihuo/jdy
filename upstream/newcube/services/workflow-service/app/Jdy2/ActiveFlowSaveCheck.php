<?php

namespace App\Jdy2;

use Illuminate\Support\Facades\DB;

/**
 * jdy2 overlay 新增文件（S06-5）：往一个已有版本里保存流程。由 ApprovalFlowService 使用，
 * 补丁 99z-zzzzzzzzzzzzzz-xe-flow-save 把原来那句 update 换成 jdy2SaveInto()。
 *
 *   - 锁住这一行再看状态：和「启用」同时点时，不会趁刚启用那一下把空流程写进去；
 *   - 版本号得真是这个栏目的：网关按 column_id 判搭建范围，不能拿自己的栏目去改别人的版本；
 *   - 版本正在启用：新提交的单据马上就用它，所以按启用那一套检查，不合格不保存。
 *     设计中、历史版本照旧随便存，启用时再查。
 *   - 启用时多查一样（补丁 99z-zzzzzzzzzzzzzz-xe-flow-save 接在 assertPublishable 里）：节点必须是列表、类型只能是审批或条件分支。
 *     运行时按 0、1、2 取节点，不认识的直接跳过，整条流程就会没人批而自动通过。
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
                    throw new \InvalidArgumentException('这个版本正在启用，不能这样保存（'.preg_replace('/^无法启用：/u', '', $e->getMessage()).'）。也可以点「新增版本」复制一份，改好以后再启用');
                }
            }
            DB::connection($conn)->table($table)->where('id', $id)->update($payload);
        });
    }

    /** @param  array<int|string, mixed>  $nodes */
    private function jdy2AssertFlowShape(array $nodes): void
    {
        $bad = self::jdy2UnknownNodes($nodes, '主流程');
        if ($bad !== []) {
            // 设计器一打开就会自动去掉画不出来的节点，所以让他重新打开，再把缺的审批补上
            throw new \InvalidArgumentException('无法启用：'.implode('；', array_slice($bad, 0, 5)).(count($bad) > 5 ? '；等共 '.count($bad).' 处' : '')
                .'。系统会跳过这样的节点，单据可能没人审批就通过。改法：重新打开流转设置（页面会自动去掉它），在原来的位置点「+」加一个审批节点并选好审批人，再保存、启用');
        }
    }

    /**
     * @param  array<int|string, mixed>  $nodes
     * @return list<string> 每个认不出的节点一句：在哪、第几个、叫什么
     */
    private static function jdy2UnknownNodes(array $nodes, string $where): array
    {
        $out = [];
        if (! array_is_list($nodes)) {
            $out[] = $where.'的节点次序是乱的';
        }
        $n = 0;
        foreach ($nodes as $node) {
            $n++;
            $type = is_array($node) ? ($node['type'] ?? null) : null;
            if (! in_array($type, ['approval', 'condition'], true)) {
                $name = is_array($node) && is_string($node['name'] ?? null) ? mb_substr(trim($node['name']), 0, 30) : '';
                $out[] = $where.'第 '.$n.' 个节点'.($name !== '' ? '「'.$name.'」' : '（没有名字）').'系统不认识';
            }
            $b = 0;
            foreach ($type === 'condition' && is_array($node['branches'] ?? null) ? $node['branches'] : [] as $branch) {
                $b++;
                if (is_array($branch) && is_array($branch['children'] ?? null)) {
                    $name = is_string($branch['name'] ?? null) ? mb_substr(trim($branch['name']), 0, 30) : '';
                    array_push($out, ...self::jdy2UnknownNodes($branch['children'], '条件分支'.($name !== '' ? '「'.$name.'」' : '第 '.$b.' 条').'里'));
                }
            }
        }

        return $out;
    }
}
