<?php

namespace App\Http\Controllers;

use App\Domain\Menus\MenuTreeService;
use Illuminate\Http\JsonResponse;

class MenusController extends Controller
{
    public function __construct(private readonly MenuTreeService $menuTreeService)
    {
    }

    public function index(): JsonResponse
    {
        return response()->json([
            'menus' => $this->menuTreeService->getMenuTree(),
        ]);
    }
}
