<?php

namespace App\Modules\Reports\Http\Controllers;

use App\Modules\Reports\Services\Reports;
use App\Support\Api;
use App\Support\Clock;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

final class ReportController extends Controller
{
    public function __construct(private readonly Reports $reports) {}

    private function range(Request $r): array
    {
        $r->validate(['from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d']);

        return [(string) ($r->query('from') ?: Clock::now()->subDays(29)->format('Y-m-d')), (string) ($r->query('to') ?: Clock::today())];
    }

    public function overview(Request $r): JsonResponse
    {
        return Api::ok($this->reports->overview(...$this->range($r)));
    }

    public function funnel(Request $r): JsonResponse
    {
        [$f, $t] = $this->range($r);

        return Api::ok(['from' => $f, 'to' => $t, 'stages' => $this->reports->funnel($f, $t, $r->filled('product_id') ? (int) $r->query('product_id') : null)]);
    }

    public function ranking(Request $r): JsonResponse
    {
        [$f, $t] = $this->range($r);

        return Api::ok(['items' => $this->reports->ranking($f, $t, (string) $r->query('dim', 'product'), (string) $r->query('metric', 'gmv'), (int) $r->query('limit', 20))]);
    }
}
