<?php

namespace App\Http\Controllers;

use App\Log\LogChain;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * GET /api/v1/log/admin/chain（Y5 / F6）：日志哈希链状态 —— 链头、条数、最近 10 次校验、锚点个数与最近一个。
 * 只读，不在请求里跑校验（全量校验由 log:chain verify 定时跑）。同 AdminQueryController：网关口令 + 平台管理员，每次查询记 log_access_audit。
 */
class ChainQueryController extends Controller
{
    public function show(Request $r): JsonResponse
    {
        $tz = (string) config('logcenter.display_timezone', 'Asia/Shanghai');
        $fmt = static fn (?string $v): ?string => $v === null ? null : CarbonImmutable::parse($v, 'UTC')->setTimezone($tz)->toIso8601String();
        $head = LogChain::head();
        $checks = DB::table('log_chain_checks')->orderByDesc('id')->limit(10)->get()->map(fn ($c) => [
            'at' => $fmt($c->at), 'mode' => $c->mode, 'ok' => (bool) $c->ok, 'from_seq' => (int) $c->from_seq, 'to_seq' => (int) $c->to_seq,
            'checked' => (int) $c->checked, 'broken_links' => (int) $c->broken_links, 'mismatches' => (int) $c->mismatches,
            'missing' => (int) $c->missing, 'pruned' => (int) $c->pruned, 'unchained' => (int) $c->unchained,
            'anchors_checked' => (int) $c->anchors_checked, 'anchor_mismatches' => (int) $c->anchor_mismatches,
            'first_problem_seq' => $c->first_problem_seq !== null ? (int) $c->first_problem_seq : null,
            'problems' => is_string($c->problems_json) ? json_decode($c->problems_json, true) : [],
            'duration_ms' => (int) $c->duration_ms,
        ])->all();
        $files = LogChain::anchorFiles(LogChain::anchorDir());
        $lastAnchor = null;
        if ($files !== []) {
            $a = json_decode((string) @file_get_contents((string) end($files)), true);
            if (is_array($a)) {
                $lastAnchor = ['day' => $a['day'] ?? null, 'last_seq' => (int) ($a['last_seq'] ?? 0), 'last_hash' => $a['last_hash'] ?? null,
                    'entries_day' => (int) ($a['entries_day'] ?? 0)];
            }
        }
        $data = [
            'enabled' => LogChain::enabled(),
            'tables' => LogChain::tables(),
            'head' => $head === null ? null : ['seq' => $head['seq'], 'hash' => $head['hash'], 'at' => $fmt($head['created_at']), 'entries' => $head['entries']],
            'checks' => $checks,
            'anchors' => ['count' => count($files), 'dir_ok' => is_dir(LogChain::anchorDir()) && is_writable(LogChain::anchorDir()),
                'archive_dir_ok' => is_dir(LogChain::archiveDir()) && is_writable(LogChain::archiveDir()), 'last' => $lastAnchor],
        ];
        DB::table('log_access_audit')->insert([
            'at' => CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.v'),
            'user_id' => (int) $r->attributes->get('user_id'),
            'company_id' => ((int) $r->attributes->get('company_id', 0)) ?: null,
            'endpoint' => 'chain',
            'filters_json' => null,
            'rows' => count($checks),
            'total' => null,
            'ip' => filter_var((string) $r->headers->get('X-Real-Ip', ''), FILTER_VALIDATE_IP) !== false ? (string) $r->headers->get('X-Real-Ip') : null,
            'request_id' => preg_match('/^[A-Za-z0-9._:-]{1,64}$/', (string) $r->headers->get('X-Request-Id', '')) ? (string) $r->headers->get('X-Request-Id') : null,
        ]);

        return response()->json(['code' => 'OK', 'message' => 'ok', 'data' => $data], 200, [], JSON_UNESCAPED_UNICODE);
    }
}
