<?php

namespace App\Http\Controllers;

use App\Domain\Industry\IndustryTreeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class IndustryController extends Controller
{
    public function __construct(private readonly IndustryTreeService $industryTree)
    {
    }

    public function cascaderOptions(): JsonResponse
    {
        return response()->json([
            'items' => $this->industryTree->cascaderOptions(),
        ]);
    }

    public function search(Request $request): JsonResponse
    {
        $data = $request->validate([
            'keyword' => 'required|string|max:64',
            'limit' => 'sometimes|integer|min:1|max:50',
        ]);

        return response()->json([
            'items' => $this->industryTree->search(
                (string) $data['keyword'],
                (int) ($data['limit'] ?? 30),
            ),
        ]);
    }
}
