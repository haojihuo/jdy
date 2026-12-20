<?php

namespace App\Domain\CubeBuild\Http;

use App\Domain\CubeBuild\TicketService;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** 只给网关用（内部口令）：放行 AI 写入之前核对凭证，写完把结果报回来（契约 37 · 6.8） */
class CubeTicketController extends Controller
{
    public function __construct(private readonly TicketService $tickets) {}

    public function consume(Request $request): JsonResponse
    {
        $data = $request->validate($this->who() + ['method' => ['required', 'in:POST,PUT'], 'path' => ['required', 'string', 'max:200'], 'body' => ['sometimes', 'array']]);

        return response()->json(['data' => $this->tickets->consume($data)]);
    }

    public function report(Request $request): JsonResponse
    {
        $data = $request->validate($this->who() + ['op' => ['required', 'integer', 'min:0', 'max:9'], 'status' => ['required', 'integer', 'min:100', 'max:599'], 'ids' => ['sometimes', 'array']]);
        $this->tickets->report($data);

        return response()->json(['data' => ['ok' => true]]);
    }

    /** @return array<string, list<string>> */
    private function who(): array
    {
        return ['ticket' => ['required', 'string', 'max:120'], 'company_id' => ['required', 'integer', 'min:1'], 'user_id' => ['required', 'integer', 'min:1'], 'request_id' => ['sometimes', 'nullable', 'string', 'max:64']];
    }
}
