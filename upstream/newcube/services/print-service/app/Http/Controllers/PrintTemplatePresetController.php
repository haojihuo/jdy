<?php

namespace App\Http\Controllers;

use App\Domain\PrintTemplate\PrintTemplatePresetService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 平台预置模板只读接口；不要求 X-System-Id。
 */
class PrintTemplatePresetController extends Controller
{
    public function __construct(
        private readonly PrintTemplatePresetService $presets,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'category' => ['nullable', 'string', 'max:32'],
        ]);

        return response()->json([
            'data' => $this->presets->list($validated['category'] ?? null),
        ]);
    }

    public function show(int $id): JsonResponse
    {
        return response()->json($this->presets->show($id));
    }
}
