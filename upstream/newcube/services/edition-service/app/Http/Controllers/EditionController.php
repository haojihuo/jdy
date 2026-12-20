<?php

namespace App\Http\Controllers;

use App\Domain\Edition\EditionService;
use Illuminate\Http\Request;

class EditionController extends Controller
{
    public function __construct(
        private readonly EditionService $editions
    ) {}

    public function index()
    {
        return response()->json(['data' => $this->editions->listEditions()]);
    }

    public function store(Request $request)
    {
        $payload = $request->validate([
            'key' => 'required|string',
            'name' => 'required|string',
        ]);

        return response()->json($this->editions->registerEdition($payload));
    }
}
