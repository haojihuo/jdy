<?php

namespace App\Modules\Govern\Http\Controllers;

use App\Modules\Govern\Services\Appeals;
use App\Support\Api;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/** 伙伴申诉（契约 61 §4.8）。不挂 feature:partner_listing：上架开关关了、伙伴被冻结，也要能申诉 */
final class PartnerAppealController extends Controller
{
    public function __construct(private readonly Appeals $appeals) {}

    public function store(Request $r, int $holdId): JsonResponse
    {
        return Api::ok($this->appeals->submit($r, $holdId, $r->validate(['kind' => 'required|in:APPEAL,RECTIFY', 'content' => 'required|string|min:10|max:2000', 'evidence' => 'nullable|array|max:9'])));
    }

    public function withdraw(Request $r, int $id): JsonResponse
    {
        return Api::ok($this->appeals->withdraw($r, $id));
    }
}
