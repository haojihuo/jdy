<?php

namespace App\Modules\Flow\Support;

use Illuminate\Support\Facades\DB;

/**
 * 「伙伴自查确认」节点里的协议有没有内容（正文或链接，有一个就算）。
 * 种子流程只有协议名称没有正文：没有内容时不能让申请人勾选同意，平台「上线准备」把它列为待办。
 */
final class AgreementText
{
    public static function ready(mixed $agreement): bool
    {
        if (! is_array($agreement)) {
            return false;
        }
        $text = html_entity_decode(strip_tags((string) ($agreement['content'] ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if (preg_replace('/[\s\x{00A0}\x{200B}-\x{200D}\x{3000}\x{FEFF}]+/u', '', $text) !== '') {
            return true;
        }

        return preg_match('#^https?://[^\s/]+#i', trim((string) ($agreement['url'] ?? ''))) === 1;
    }

    /**
     * 这个申请要看的协议。实例锁定的旧版本没有正文时，用同一流程、同一节点当前生效版本的正文：
     * 平台补好协议后，已经在办的申请刷新就能继续，不用撤回重来。旧版本自己有正文的，永远以旧版本为准。
     *
     * @param  array<string, mixed>  $node
     * @return array<string, mixed>|null
     */
    public static function forInstance(object $inst, array $node): ?array
    {
        $own = $node['config']['agreement'] ?? null;
        if (empty($own) || ! is_array($own)) {
            return null;
        }
        if (self::ready($own)) {
            return $own;
        }
        $live = DB::table('pf_flow_versions')->where('flow_code', $inst->flow_code)->where('status', 'published')->where('stop_new', false)->orderByDesc('version')->first(['version', 'compiled_json']);
        $now = $live === null ? null : (J::dec($live->compiled_json)['nodes'][$node['id'] ?? '']['config']['agreement'] ?? null);

        return self::ready($now) ? $now + ['flow_version' => (int) $live->version] : $own;
    }

    /**
     * 各流程当前生效版本里，协议没有内容的节点。
     *
     * @return array{total: int, missing: list<array{flow_code: string, flow_name: string, title: string}>}
     */
    public static function audit(): array
    {
        $names = DB::table('pf_flows')->pluck('name', 'flow_code')->all();
        $total = 0;
        $missing = [];
        $seen = [];
        foreach (DB::table('pf_flow_versions')->where('status', 'published')->where('stop_new', false)->orderBy('flow_code')->orderByDesc('version')->get(['flow_code', 'compiled_json']) as $v) {
            if (isset($seen[$v->flow_code])) {
                continue;
            }
            $seen[$v->flow_code] = true;
            foreach ((array) (J::dec($v->compiled_json)['nodes'] ?? []) as $n) {
                $a = ($n['type'] ?? '') === 'self_check' ? ($n['config']['agreement'] ?? null) : null;
                if (empty($a)) {
                    continue;
                }
                $total++;
                if (! self::ready($a)) {
                    $missing[] = ['flow_code' => (string) $v->flow_code, 'flow_name' => (string) ($names[$v->flow_code] ?? $v->flow_code), 'title' => (string) ($a['title'] ?? '合作协议')];
                }
            }
        }

        return ['total' => $total, 'missing' => $missing];
    }
}
