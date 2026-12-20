<?php

namespace App\Http\Controllers;

use App\Sources\CircuitBreaker;
use App\Sources\SourceRegistry;
use App\Support\Api;
use App\Support\Times;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

/** 数据源状态与最近一次快照（C0 §4.2 GET /sources）。不返回地址和口令。 */
class SourceController extends Controller
{
    public function index(SourceRegistry $sources, CircuitBreaker $breaker): JsonResponse
    {
        $health = [];
        foreach ($breaker->all() as $r) {
            $health[$r['service']] = $r;
        }
        $items = [];
        foreach ($sources->names() as $s) {
            $h = $health[$s] ?? null;
            $items[] = [
                'service' => $s,
                'configured' => $sources->configured($s),
                'circuit' => $breaker->state($s),
                'last_ok_at' => Times::iso($h['last_ok_at'] ?? null),
                'last_error_at' => Times::iso($h['last_error_at'] ?? null),
                'last_error' => $h['last_error'] ?? null,
                'fail_count' => (int) ($h['fail_count'] ?? 0),
            ];
        }
        $run = DB::table('cs_snapshot_runs')->orderByDesc('id')->first();

        return Api::ok([
            'sources' => $items,
            'last_run' => $run === null ? null : [
                'trigger' => $run->trigger, 'status' => $run->status,
                'started_at' => Times::iso($run->started_at), 'finished_at' => Times::iso($run->finished_at),
                'companies' => (int) $run->companies,
                'failed_sources' => array_keys((array) json_decode((string) $run->failed_sources, true)),
                'note' => $run->note,
            ],
        ]);
    }
}
